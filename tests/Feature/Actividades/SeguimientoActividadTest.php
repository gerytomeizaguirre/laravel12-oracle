<?php

namespace Tests\Feature\Actividades;

use App\Enums\EstadoActividad;
use App\Models\Actividad;
use App\Models\Evidencia;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SeguimientoActividadTest extends TestCase
{
    use ContextoActividades, RefreshDatabase;

    private Actividad $act;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Evidencia::DISCO);
        $this->prepararContexto();
        $this->act = $this->actividad(EstadoActividad::EnEjecucion);
    }

    private function pdf(string $nombre = 'Informe de lectura.pdf', int $kb = 20): UploadedFile
    {
        return $this->archivo($nombre, "%PDF-1.4\n".str_repeat('0', $kb * 1024)."\n%%EOF");
    }

    /**
     * Archivo real en disco: su tipo se detecta por el contenido (finfo), como en una carga verdadera.
     * Los archivos falsos de Laravel deducen el tipo por la extensión y no sirven para estos casos.
     */
    private function archivo(string $nombre, string $contenido): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-prueba-');
        file_put_contents($ruta, $contenido);
        $this->beforeApplicationDestroyed(fn () => @unlink($ruta));

        return new UploadedFile($ruta, $nombre, null, null, true);
    }

    public function test_responsable_y_supervisor_registran_notas_sin_copiar_el_texto_a_la_bitacora(): void
    {
        $this->actingAs($this->pedro)->post(route('actividades.notas.store', $this->act), ['contenido' => 'Lectura estable en 1.200 PSI'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('actividades.notas.store', $this->act), ['contenido' => 'Revisar empaques <script>x</script>'])->assertSessionHasNoErrors();
        $this->post(route('actividades.notas.store', $this->act), ['contenido' => 'a'])->assertSessionHasErrorsIn('nota', 'contenido');

        $this->assertSame(2, $this->act->notas()->count());
        $this->assertSame(2, DB::table('eventos_auditoria')->where('accion', 'actividad.nota_agregada')->count());
        $this->assertStringNotContainsString('PSI', DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE));
        $this->get(route('actividades.show', $this->act))->assertSee('Lectura estable en 1.200 PSI')
            ->assertSee('Revisar empaques &lt;script&gt;x&lt;/script&gt;', false)->assertDontSee('<script>x</script>', false);
    }

    public function test_otros_operadores_y_supervisores_ajenos_no_registran_seguimiento(): void
    {
        $companero = User::factory()->create(['area_id' => $this->area->id]);
        foreach ([$companero, $this->otroOperador, $this->otroSupervisor] as $actor) {
            $this->actingAs($actor)->post(route('actividades.notas.store', $this->act), ['contenido' => 'Nota ajena'])->assertForbidden();
            $this->post(route('actividades.evidencias.store', $this->act), ['archivo' => $this->pdf()])->assertForbidden();
        }
        $this->assertSame([0, 0], [$this->act->notas()->count(), $this->act->evidencias()->count()]);
        $this->assertSame([], Storage::disk(Evidencia::DISCO)->allFiles());
    }

    public function test_el_responsable_adjunta_evidencia_privada_con_nombre_generado(): void
    {
        $this->actingAs($this->pedro)->post(route('actividades.evidencias.store', $this->act), ['archivo' => $this->pdf('../../Lectura "final".pdf')])
            ->assertRedirect(route('actividades.show', $this->act).'#evidencias')->assertSessionHasNoErrors();

        $evidencia = $this->act->evidencias()->sole();
        $this->assertSame(['application/pdf', 'Lectura final.pdf', $this->pedro->id], [$evidencia->mime, $evidencia->nombre_original, $evidencia->user_id]);
        $this->assertMatchesRegularExpression('#^evidencias/actividades/'.$this->act->id.'/[0-9a-f-]{36}\.pdf$#', $evidencia->ruta);
        Storage::disk(Evidencia::DISCO)->assertExists($evidencia->ruta);

        $evento = DB::table('eventos_auditoria')->where('accion', 'actividad.evidencia_agregada')->sole();
        $this->assertSame(['evidencia_id' => ['antes' => null, 'despues' => $evidencia->id]], json_decode($evento->valores, true));
        $this->assertStringNotContainsString('Lectura', DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE));

        // La ruta interna nunca se muestra; solo el enlace de descarga autorizada.
        $this->get(route('actividades.show', $this->act))->assertSee('Lectura final.pdf')
            ->assertSee(route('actividades.evidencias.show', [$this->act, $evidencia]))->assertDontSee($evidencia->ruta);
    }

    public function test_tipos_y_tamanos_no_permitidos_se_rechazan(): void
    {
        $this->actingAs($this->pedro);
        $casos = [
            $this->archivo('script.php', '<?php echo 1;'),
            // Extensión permitida con contenido ejecutable o HTML: se rechaza por el tipo real.
            $this->archivo('falso.pdf', '<?php echo 1;'),
            $this->archivo('pagina.png', '<html><body>x</body></html>'),
            // PDF real con extensión no permitida: también se exige la extensión enviada.
            $this->archivo('documento.exe', "%PDF-1.4\n%%EOF"),
            $this->pdf('grande.pdf', 10241),
        ];
        foreach ($casos as $archivo) {
            $this->post(route('actividades.evidencias.store', $this->act), ['archivo' => $archivo])->assertSessionHasErrorsIn('evidencia', 'archivo');
        }
        $this->post(route('actividades.evidencias.store', $this->act), [])->assertSessionHasErrorsIn('evidencia', 'archivo');
        $this->assertSame(0, $this->act->evidencias()->count());
        $this->assertSame([], Storage::disk(Evidencia::DISCO)->allFiles());
    }

    public function test_acepta_imagenes_png_y_jpg(): void
    {
        $this->actingAs($this->laura);
        $this->post(route('actividades.evidencias.store', $this->act), ['archivo' => UploadedFile::fake()->image('foto.png')])->assertSessionHasNoErrors();
        $this->post(route('actividades.evidencias.store', $this->act), ['archivo' => UploadedFile::fake()->image('foto.jpg')])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['image/png', 'image/jpeg'], $this->act->evidencias()->pluck('mime')->all());
    }

    public function test_la_descarga_exige_poder_consultar_la_actividad(): void
    {
        $this->actingAs($this->pedro)->post(route('actividades.evidencias.store', $this->act), ['archivo' => $this->pdf()]);
        $evidencia = $this->act->evidencias()->sole();
        $url = route('actividades.evidencias.show', [$this->act, $evidencia]);

        foreach ([$this->pedro, $this->laura, $this->admin] as $actor) {
            $respuesta = $this->actingAs($actor)->get($url)->assertOk()->assertDownload('Informe de lectura.pdf');
            $this->assertSame('nosniff', $respuesta->headers->get('X-Content-Type-Options'));
        }
        foreach ([User::factory()->create(['area_id' => $this->area->id]), $this->otroOperador, $this->otroSupervisor] as $actor) {
            $this->actingAs($actor)->get($url)->assertForbidden();
        }

        // B-01 (D-02): el Auditor descarga solo con asignación vigente al proceso de la orden.
        $this->actingAs($this->auditor)->get($url)->assertForbidden();
        $proceso = new Proceso;
        $proceso->forceFill(['codigo' => 'SEG-EVI', 'nombre' => 'Proceso de evidencias', 'area_id' => $this->area->id, 'activo' => true])->save();
        $this->operacion->forceFill(['proceso_id' => $proceso->id])->save();
        $proceso->usuarios()->attach($this->auditor, ['activo' => true]);
        $this->actingAs($this->auditor)->get($url)->assertOk()->assertDownload('Informe de lectura.pdf');

        // Evidencia de otra actividad bajo esta URL: 404 aunque se conozca su ID.
        $otra = Actividad::factory()->en($this->operacion, $this->pedro)->create();
        $this->get(route('actividades.evidencias.show', [$otra, $evidencia]))->assertNotFound();
    }

    public function test_actividades_terminales_no_admiten_notas_ni_evidencias(): void
    {
        $this->act->forceFill(['estado' => EstadoActividad::Completada])->save();
        $this->actingAs($this->pedro)->post(route('actividades.notas.store', $this->act), ['contenido' => 'Nota tardía'])->assertForbidden();
        $this->post(route('actividades.evidencias.store', $this->act), ['archivo' => $this->pdf()])->assertForbidden();
        $this->get(route('actividades.show', $this->act))->assertDontSee('Subir evidencia')->assertDontSee('Registrar nota');
    }
}
