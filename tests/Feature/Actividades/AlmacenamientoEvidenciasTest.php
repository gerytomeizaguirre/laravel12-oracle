<?php

namespace Tests\Feature\Actividades;

use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Models\Actividad;
use App\Models\Evidencia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Disco privado configurable de evidencias e integridad entre registro y archivo. */
class AlmacenamientoEvidenciasTest extends TestCase
{
    use ContextoActividades, RefreshDatabase;

    private string $raiz;

    private Actividad $act;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararContexto();
        $this->act = $this->actividad(EstadoActividad::EnEjecucion);

        // Raíz temporal fuera del proyecto, como un directorio compartido entre releases.
        $this->raiz = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sigo-privado-'.bin2hex(random_bytes(6));
        config(['filesystems.disks.privado.root' => $this->raiz]);
        Storage::forgetDisk(Evidencia::DISCO);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->raiz);
        parent::tearDown();
    }

    private function pdf(): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-prueba-');
        file_put_contents($ruta, "%PDF-1.4\n".str_repeat('0', 2048)."\n%%EOF");
        $this->beforeApplicationDestroyed(fn () => @unlink($ruta));

        return new UploadedFile($ruta, 'Acta.pdf', null, null, true);
    }

    public function test_el_disco_de_evidencias_es_privado_y_por_defecto_usa_storage_app_private(): void
    {
        $this->assertSame('privado', Evidencia::DISCO);
        $disco = require config_path('filesystems.php');
        $privado = $disco['disks']['privado'];
        $this->assertSame(['local', 'private', false], [$privado['driver'], $privado['visibility'], $privado['serve']]);
        // Sin SIGO_ARCHIVOS_PRIVADOS_RUTA, la raíz es la de siempre y nunca queda bajo public/.
        $this->assertSame(storage_path('app/private'), $privado['root']);
        $this->assertStringStartsNotWith(public_path(), $privado['root']);
        $this->assertArrayNotHasKey('url', $privado);
    }

    public function test_las_evidencias_se_guardan_en_la_raiz_configurada_y_se_descargan_desde_alli(): void
    {
        $this->actingAs($this->pedro)->post(route('actividades.evidencias.store', $this->act), ['archivo' => $this->pdf()])->assertSessionHasNoErrors();
        $evidencia = $this->act->evidencias()->sole();

        $this->assertFileExists($this->raiz.'/'.$evidencia->ruta);
        $this->assertFileDoesNotExist(storage_path('app/private/'.$evidencia->ruta));
        $this->assertSame((int) filesize($this->raiz.'/'.$evidencia->ruta), $evidencia->tamano);

        $respuesta = $this->get(route('actividades.evidencias.show', [$this->act, $evidencia]))->assertOk()->assertDownload('Acta.pdf');
        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));
        $this->assertSame('application/pdf', $respuesta->headers->get('Content-Type'));
    }

    public function test_un_archivo_ausente_responde_404_sin_exponer_la_ruta(): void
    {
        $this->actingAs($this->pedro)->post(route('actividades.evidencias.store', $this->act), ['archivo' => $this->pdf()]);
        $evidencia = $this->act->evidencias()->sole();
        File::delete($this->raiz.'/'.$evidencia->ruta);

        $respuesta = $this->get(route('actividades.evidencias.show', [$this->act, $evidencia]))->assertNotFound();
        $this->assertStringNotContainsString($evidencia->ruta, (string) $respuesta->getContent());
    }

    public function test_si_falla_el_registro_no_queda_archivo_huerfano(): void
    {
        // El archivo ya está escrito cuando falla la transacción: la acción debe eliminarlo.
        $actividad = $this->act;
        $this->app['events']->listen('eloquent.creating: '.Evidencia::class, function () use ($actividad) {
            throw new \RuntimeException('Fallo simulado al registrar '.$actividad->codigo);
        });

        try {
            $this->withoutExceptionHandling()->actingAs($this->pedro)->post(route('actividades.evidencias.store', $actividad), ['archivo' => $this->pdf()]);
            $this->fail('Debía fallar el registro.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('Fallo simulado', $error->getMessage());
        }

        $this->assertSame(0, Evidencia::count());
        $this->assertSame([], Storage::disk(Evidencia::DISCO)->allFiles());
    }

    public function test_la_historia_de_evidencias_sigue_disponible_tras_cerrar_la_actividad_o_cancelar_la_operacion(): void
    {
        $this->actingAs($this->pedro)->post(route('actividades.evidencias.store', $this->act), ['archivo' => $this->pdf()]);
        $evidencia = $this->act->evidencias()->sole();

        $this->act->forceFill(['estado' => EstadoActividad::Completada])->save();
        $this->operacion->forceFill(['estado' => EstadoOperacion::Cancelada])->save();

        foreach ([$this->pedro, $this->laura] as $actor) {
            $this->actingAs($actor)->get(route('actividades.evidencias.show', [$this->act, $evidencia]))->assertOk();
        }
        $this->actingAs($this->auditor)
            ->get(route('actividades.evidencias.show', [$this->act, $evidencia]))
            ->assertForbidden();

        $this->actingAs($this->otroSupervisor)->get(route('actividades.evidencias.show', [$this->act, $evidencia]))->assertForbidden();
        $this->actingAs($this->pedro)->post(route('actividades.evidencias.store', $this->act), ['archivo' => $this->pdf()])->assertForbidden();
        $this->assertSame(1, Evidencia::count());
    }

    public function test_auditor_descarga_solo_con_asignacion_y_revocacion_bloquea(): void
    {
        $this->actingAs($this->pedro)
            ->post(route('actividades.evidencias.store', $this->act), [
                'archivo' => $this->pdf(),
            ])
            ->assertSessionHasNoErrors();

        $evidencia = $this->act->evidencias()->sole();
        $ruta = route('actividades.evidencias.show', [$this->act, $evidencia]);

        $this->actingAs($this->auditor)
            ->get($ruta)
            ->assertForbidden();

        $proceso = DB::table('procesos')->insertGetId([
            'codigo' => 'B01-EVI-001',
            'nombre' => 'B01 Proceso de evidencias',
            'area_id' => $this->area->id,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->operacion->forceFill([
            'proceso_id' => $proceso,
        ])->save();

        DB::table('proceso_usuario')->insert([
            'proceso_id' => $proceso,
            'user_id' => $this->auditor->id,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->get($ruta)
            ->assertOk()
            ->assertDownload('Acta.pdf');

        DB::table('procesos')
            ->where('id', $proceso)
            ->update([
                'activo' => false,
                'updated_at' => now(),
            ]);

        $this->get($ruta)->assertOk();

        DB::table('proceso_usuario')
            ->where('proceso_id', $proceso)
            ->where('user_id', $this->auditor->id)
            ->update([
                'activo' => false,
                'updated_at' => now(),
            ]);

        $this->get($ruta)->assertForbidden();
    }

    public function test_evidencia_de_otra_actividad_responde_404_para_auditor(): void
    {
        $otra = Actividad::factory()
            ->en($this->operacion, $this->pedro)
            ->estado(EstadoActividad::EnEjecucion)
            ->create([
                'nombre' => 'B01 Actividad adicional',
            ]);

        $this->actingAs($this->pedro)
            ->post(route('actividades.evidencias.store', $otra), [
                'archivo' => $this->pdf(),
            ])
            ->assertSessionHasNoErrors();

        $evidencia = $otra->evidencias()->sole();

        $this->get(route('actividades.evidencias.show', [
            $this->act,
            $evidencia,
        ]))->assertNotFound();

        $proceso = DB::table('procesos')->insertGetId([
            'codigo' => 'B01-EVI-002',
            'nombre' => 'B01 Proceso compartido',
            'area_id' => $this->area->id,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->operacion->forceFill([
            'proceso_id' => $proceso,
        ])->save();

        DB::table('proceso_usuario')->insert([
            'proceso_id' => $proceso,
            'user_id' => $this->auditor->id,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->auditor)
            ->get(route('actividades.evidencias.show', [
                $otra,
                $evidencia,
            ]))
            ->assertOk()
            ->assertDownload('Acta.pdf');

        $this->get(route('actividades.evidencias.show', [
            $this->act,
            $evidencia,
        ]))->assertNotFound();
    }
}
