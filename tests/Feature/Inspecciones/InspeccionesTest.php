<?php

namespace Tests\Feature\Inspecciones;

use App\Actions\Inspecciones\GestionPlantillasInspeccion;
use App\Actions\Inspecciones\RegistrarInspeccion;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\FotoInspeccion;
use App\Models\Inspeccion;
use App\Models\Operacion;
use App\Models\PlantillaInspeccion;
use App\Models\Proceso;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Fase 5 (mejora 2): plantillas versionadas, registro confirmado e inmutable, alcance por proceso y ausencia de
 * efectos automáticos (órdenes, tickets, estados técnicos). SQLite :memory: y almacenamiento simulado.
 */
class InspeccionesTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $auditor;

    private Proceso $proceso;

    private Proceso $otroProceso;

    private TipoActivo $tipo;

    private Activo $equipo;

    private PlantillaInspeccion $plantilla;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('privado');
        $this->admin = User::factory()->administrador()->create();
        $this->proceso = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Eléctrico']);
        $this->otroProceso = $this->proceso(['codigo' => 'HID', 'nombre' => 'Hidráulico']);
        $this->tipo = $this->tipo([$this->proceso, $this->otroProceso], ['codigo' => 'GEN']);
        $this->equipo = $this->activo($this->proceso, $this->tipo, ['codigo' => 'GEN-001', 'nombre' => 'Generador principal']);
        $this->supervisor = $this->lectorCon('supervisor', $this->proceso);
        $this->operador = $this->lectorCon('operador', $this->proceso);
        $this->auditor = $this->lectorCon('auditor', $this->proceso);
        $this->plantilla = app(GestionPlantillasInspeccion::class)->crear($this->admin, [
            'codigo' => 'INS-GEN', 'tipo_activo_id' => null, 'nombre' => 'Inspección de generador', 'instrucciones' => null,
            'preguntas' => [
                ['enunciado' => '¿Nivel de aceite correcto?', 'tipo' => 'si_no', 'valor_esperado' => 'si', 'obligatoria' => true, 'requiere_foto' => false],
                ['enunciado' => 'Voltaje de salida', 'tipo' => 'medicion', 'unidad' => 'V', 'minimo' => '210', 'maximo' => '230', 'obligatoria' => true, 'requiere_foto' => true],
                ['enunciado' => 'Observación del tablero', 'tipo' => 'texto', 'obligatoria' => false, 'requiere_foto' => false],
            ],
        ]);
    }

    /** @return array<int, int> ids de pregunta por orden (1..n) de la versión vigente */
    private function preguntas(): array
    {
        return $this->plantilla->fresh()->versionVigente()->preguntas->pluck('id', 'orden')->all();
    }

    private function envio(array $cambios = []): array
    {
        $p = $this->preguntas();

        return array_replace_recursive([
            'token_envio' => (string) Str::uuid(),
            'version_plantilla_id' => $this->plantilla->fresh()->versionVigente()->id,
            'proceso_id' => $this->proceso->id, 'activo_id' => $this->equipo->id,
            'respuestas' => [$p[1] => ['valor' => 'si'], $p[2] => ['valor' => '220'], $p[3] => ['valor' => 'Tablero limpio, sin alarmas.']],
            'fotos' => [$p[2] => [UploadedFile::fake()->image('voltimetro.jpg', 40, 40)]],
            'confirmo' => '1',
        ], $cambios);
    }

    public function test_el_administrador_crea_y_versiona_plantillas_y_los_demas_no(): void
    {
        $this->actingAs($this->admin)->post(route('plantillas-inspeccion.store'), [
            'codigo' => 'ins-bomba', 'nombre' => 'Bomba', 'preguntas' => [
                ['enunciado' => '¿Fugas visibles?', 'tipo' => 'si_no', 'valor_esperado' => 'no', 'obligatoria' => '1'],
                ['enunciado' => '', 'tipo' => 'si_no'], // fila vacía del formulario: se ignora
            ],
        ])->assertSessionHasNoErrors();
        $bomba = PlantillaInspeccion::query()->where('codigo', 'INS-BOMBA')->sole();
        $this->assertSame(1, $bomba->versionVigente()->preguntas()->count());

        $this->actingAs($this->admin)->put(route('plantillas-inspeccion.update', $bomba), ['version_base' => 1, 'nombre' => 'Bomba (rev.)',
            'preguntas' => [['enunciado' => '¿Fugas visibles?', 'tipo' => 'si_no', 'valor_esperado' => 'no'], ['enunciado' => 'Presión', 'tipo' => 'medicion', 'unidad' => 'bar']]])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('plantillas-inspeccion.update', $bomba), ['version_base' => 1, 'nombre' => 'Edición vieja',
            'preguntas' => [['enunciado' => 'X', 'tipo' => 'texto']]])->assertSessionHasErrors('version_base');
        $this->actingAs($this->admin)->put(route('plantillas-inspeccion.update', $bomba), ['version_base' => 2, 'codigo' => 'OTRO', 'nombre' => 'Bomba',
            'preguntas' => [['enunciado' => 'X', 'tipo' => 'texto']]])->assertSessionHasErrors('codigo');
        $this->actingAs($this->admin)->post(route('plantillas-inspeccion.store'), ['codigo' => 'MED', 'nombre' => 'Medición',
            'preguntas' => [['enunciado' => 'Temperatura', 'tipo' => 'medicion', 'minimo' => '50', 'maximo' => '10']]])
            ->assertSessionHasErrors(['preguntas.0.unidad', 'preguntas.0.maximo']);

        $bomba->refresh();
        $this->assertSame(2, $bomba->version_actual);
        $this->assertSame(['Bomba', 'Bomba (rev.)'], $bomba->versiones()->get()->sortBy('numero')->pluck('nombre')->all());
        $this->assertSame(2, DB::table('eventos_auditoria')->where('entidad_tipo', 'plantilla_inspeccion')->where('entidad_id', $bomba->id)->count());
        $this->assertStringNotContainsString('Fugas', (string) DB::table('eventos_auditoria')->pluck('valores')->implode(' '));

        foreach ([$this->supervisor, $this->operador, $this->auditor] as $usuario) {
            $this->actingAs($usuario)->post(route('plantillas-inspeccion.store'), ['codigo' => 'X1', 'nombre' => 'X', 'preguntas' => [['enunciado' => 'X', 'tipo' => 'texto']]])->assertForbidden();
            $this->actingAs($usuario)->get(route('plantillas-inspeccion.edit', $bomba))->assertForbidden();
        }
        $this->actingAs($this->auditor)->get(route('plantillas-inspeccion.index'))->assertForbidden();
        $this->actingAs($this->operador)->get(route('plantillas-inspeccion.show', $bomba))->assertOk()->assertSee('Presión');
        $this->expectException(LogicException::class);
        $bomba->versiones()->first()->forceFill(['nombre' => 'Alterado'])->save();
    }

    public function test_registrar_una_inspeccion_conserva_version_contexto_y_confirmacion_sin_efectos_automaticos(): void
    {
        $p = $this->preguntas();
        $antes = ['operaciones' => Operacion::query()->count(), 'tickets' => DB::table('tickets')->count(), 'estado' => $this->equipo->estado_tecnico];

        $respuesta = $this->actingAs($this->supervisor)->post(route('inspecciones.store'), $this->envio([
            'respuestas' => [$p[1] => ['valor' => 'no', 'comentario' => 'Bajo nivel'], $p[2] => ['valor' => '235,5']],
            'hallazgos' => [['descripcion' => 'Fuga de aceite en el cárter.', 'prioridad' => 'alta', 'pregunta_id' => $p[1]], ['descripcion' => '', 'prioridad' => '']],
        ]));
        $inspeccion = Inspeccion::query()->sole();
        $respuesta->assertRedirect(route('inspecciones.show', $inspeccion));

        $this->assertSame('no_conforme', $inspeccion->resultado->value);
        $this->assertSame($this->plantilla->fresh()->versionVigente()->id, $inspeccion->version_plantilla_inspeccion_id);
        $this->assertSame([$this->proceso->id, $this->equipo->id, $this->supervisor->id], [$inspeccion->proceso_id, $inspeccion->activo_id, $inspeccion->creado_por_id]);
        $this->assertSame([false, false], $inspeccion->respuestas()->orderBy('pregunta_inspeccion_id')->limit(2)->pluck('conforme')->all());
        $this->assertSame(1, $inspeccion->hallazgos()->count());
        $foto = FotoInspeccion::query()->sole();
        Storage::disk('privado')->assertExists($foto->ruta);
        $this->assertStringStartsWith('inspecciones/', $foto->ruta);
        $this->assertNotSame('voltimetro.jpg', basename($foto->ruta));
        $this->assertTrue(hash_equals($inspeccion->firma_hash, RegistrarInspeccion::huellaPersistida($inspeccion)));

        // Sin órdenes, tickets ni cambios de estado técnico automáticos.
        $this->assertSame($antes, ['operaciones' => Operacion::query()->count(), 'tickets' => DB::table('tickets')->count(), 'estado' => $this->equipo->fresh()->estado_tecnico]);
        $evento = DB::table('eventos_auditoria')->where('accion', 'inspeccion.registrada')->sole();
        $valores = json_decode($evento->valores, true);
        $this->assertSame(['no_conforme', 2, 1, 1, $inspeccion->firma_hash], [$valores['resultado'], $valores['no_conformes'], $valores['hallazgos'], $valores['fotos'], $valores['firma_hash']]);
        $this->assertStringNotContainsString('cárter', $evento->valores);
        $this->assertStringNotContainsString('Bajo nivel', $evento->valores);

        $this->actingAs($this->supervisor)->get(route('inspecciones.show', $inspeccion))->assertOk()
            ->assertSee('No conforme')->assertSee('Fuga de aceite en el cárter.')->assertSee('235,5 V')
            ->assertSee('data-integridad="coincide"', false)->assertSee($inspeccion->firma_hash);
    }

    public function test_inspeccion_conforme_y_reenvio_idempotente(): void
    {
        $datos = $this->envio();
        $this->actingAs($this->operador)->post(route('inspecciones.store'), $datos)->assertSessionHasNoErrors();
        $datos['fotos'] = $this->envio()['fotos'];
        $this->actingAs($this->operador)->post(route('inspecciones.store'), $datos)->assertSessionHas('status', fn ($m) => str_contains($m, 'ya estaba registrada'));

        $this->assertSame(1, Inspeccion::query()->count());
        $this->assertSame('conforme', Inspeccion::query()->sole()->resultado->value);
        $this->assertCount(1, Storage::disk('privado')->allFiles());
        $this->actingAs($this->supervisor)->post(route('inspecciones.store'), $datos)->assertSessionHasErrors('acceso');
    }

    public function test_validaciones_de_respuestas_fotos_y_confirmacion(): void
    {
        $p = $this->preguntas();
        $casos = [
            'respuestas.'.$p[1].'.valor' => ['respuestas' => [$p[1] => ['valor' => '']]],
            'fotos.'.$p[2] => ['fotos' => [$p[2] => []]],
            'confirmo' => ['confirmo' => null],
            'respuestas.'.$p[2].'.valor' => ['respuestas' => [$p[2] => ['valor' => 'doce']]],
            'fotos.'.$p[2].'.0' => ['fotos' => [$p[2] => [UploadedFile::fake()->create('informe.pdf', 10, 'application/pdf')]]],
            'respuestas' => ['respuestas' => [999999 => ['valor' => 'si']]],
        ];
        foreach ($casos as $campo => $cambio) {
            $datos = $this->envio();
            foreach ($cambio as $clave => $valor) {
                $datos[$clave] = $valor === null ? null : (is_array($valor) && isset($datos[$clave]) && is_array($datos[$clave]) ? array_replace($datos[$clave], $valor) : $valor);
            }
            $this->actingAs($this->supervisor)->post(route('inspecciones.store'), $datos)->assertSessionHasErrors($campo);
        }
        $this->assertSame(0, Inspeccion::query()->count());
        $this->assertSame([], Storage::disk('privado')->allFiles());
    }

    public function test_contexto_fuera_de_alcance_o_incoherente_se_rechaza(): void
    {
        $ajeno = $this->activo($this->otroProceso, $this->tipo, ['codigo' => 'BOM-001']);
        $ordenAjena = Operacion::factory()->create(['proceso_id' => $this->otroProceso->id]);
        $orden = Operacion::factory()->create(['proceso_id' => $this->proceso->id]);
        $deOtro = Actividad::factory()->en($orden, User::factory()->rol('operador')->create(['area_id' => $orden->area_id]))->create();
        $propia = Actividad::factory()->en($orden, $this->operador)->create();

        $this->actingAs($this->supervisor)->post(route('inspecciones.store'), $this->envio(['proceso_id' => $this->otroProceso->id]))->assertSessionHasErrors('proceso_id');
        $this->actingAs($this->supervisor)->post(route('inspecciones.store'), $this->envio(['activo_id' => $ajeno->id]))->assertSessionHasErrors('activo_id');
        $this->actingAs($this->operador)->post(route('inspecciones.store'), $this->envio(['actividad_id' => $deOtro->id]))->assertSessionHasErrors('actividad_id');
        $this->actingAs($this->admin)->post(route('inspecciones.store'), $this->envio(['operacion_id' => $ordenAjena->id]))->assertForbidden();
        $this->actingAs($this->supervisor)->post(route('inspecciones.store'), $this->envio(['operacion_id' => $ordenAjena->id]))->assertSessionHasErrors('operacion_id');
        $this->assertSame(0, Inspeccion::query()->count());

        $this->actingAs($this->operador)->post(route('inspecciones.store'), $this->envio(['actividad_id' => $propia->id]))->assertSessionHasNoErrors();
        $inspeccion = Inspeccion::query()->sole();
        $this->assertSame([$orden->id, $propia->id], [$inspeccion->operacion_id, $inspeccion->actividad_id]);
    }

    public function test_solo_supervisor_y_operador_registran_y_la_version_desactualizada_se_rechaza(): void
    {
        $this->get(route('inspecciones.create'))->assertRedirect(route('login'));
        foreach ([$this->admin, $this->auditor] as $usuario) {
            $this->actingAs($usuario)->get(route('inspecciones.create'))->assertForbidden();
            $this->actingAs($usuario)->post(route('inspecciones.store'), $this->envio())->assertForbidden();
        }
        $this->actingAs($this->supervisor)->get(route('inspecciones.create', ['activo' => $this->equipo->id, 'plantilla' => $this->plantilla->id]))
            ->assertOk()->assertSee('Voltaje de salida')->assertSee('al menos una al responder')->assertSee('GEN-001');

        $viejo = $this->envio();
        app(GestionPlantillasInspeccion::class)->publicarVersion($this->admin, $this->plantilla, ['version_base' => 1, 'nombre' => 'v2',
            'preguntas' => [['enunciado' => 'Nueva', 'tipo' => 'texto']]]);
        $this->actingAs($this->supervisor)->post(route('inspecciones.store'), $viejo)->assertSessionHasErrors('version_plantilla_id');

        $v2 = $this->plantilla->fresh()->versionVigente();
        $vigente = ['token_envio' => (string) Str::uuid(), 'version_plantilla_id' => $v2->id, 'proceso_id' => $this->proceso->id,
            'respuestas' => [$v2->preguntas()->value('id') => ['valor' => 'Sin novedad']], 'confirmo' => '1'];
        app(GestionPlantillasInspeccion::class)->cambiarEstado($this->admin, $this->plantilla, false);
        $this->actingAs($this->supervisor)->post(route('inspecciones.store'), $vigente)->assertSessionHasErrors('version_plantilla_id');
        $this->assertSame(0, Inspeccion::query()->count());
    }

    public function test_plantilla_restringida_a_un_tipo_exige_un_activo_de_ese_tipo(): void
    {
        $otroTipo = $this->tipo([$this->proceso], ['codigo' => 'TRF']);
        $transformador = $this->activo($this->proceso, $otroTipo, ['codigo' => 'TRF-001']);
        $restringida = app(GestionPlantillasInspeccion::class)->crear($this->admin, ['codigo' => 'SOLO-GEN', 'tipo_activo_id' => $this->tipo->id,
            'nombre' => 'Solo generadores', 'preguntas' => [['enunciado' => '¿Arranca?', 'tipo' => 'si_no', 'obligatoria' => true]]]);
        $version = $restringida->versionVigente();
        $pregunta = $version->preguntas()->value('id');
        $base = ['token_envio' => (string) Str::uuid(), 'version_plantilla_id' => $version->id, 'proceso_id' => $this->proceso->id,
            'respuestas' => [$pregunta => ['valor' => 'si']], 'confirmo' => '1'];

        $this->actingAs($this->supervisor)->post(route('inspecciones.store'), $base)->assertSessionHasErrors('activo_id');
        $this->actingAs($this->supervisor)->post(route('inspecciones.store'), $base + ['activo_id' => $transformador->id])->assertSessionHasErrors('activo_id');
        $this->actingAs($this->supervisor)->post(route('inspecciones.store'), $base + ['activo_id' => $this->equipo->id])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->get(route('inspecciones.create', ['activo' => $transformador->id]))->assertDontSee('SOLO-GEN');
    }

    public function test_consulta_y_fotos_respetan_el_alcance(): void
    {
        $this->actingAs($this->operador)->post(route('inspecciones.store'), $this->envio())->assertSessionHasNoErrors();
        $propia = Inspeccion::query()->sole();
        $this->actingAs($this->supervisor)->post(route('inspecciones.store'), $this->envio())->assertSessionHasNoErrors();
        $deSupervisor = Inspeccion::query()->whereKeyNot($propia->id)->sole();
        $foto = $propia->fotos()->sole();
        $sinAcceso = $this->lectorCon('auditor', $this->otroProceso);

        $this->flushSession(); // Sin el aviso flash del registro anterior, que contiene su código.
        $this->actingAs($this->operador)->get(route('inspecciones.index'))->assertOk()->assertSee($propia->codigo)->assertDontSee($deSupervisor->codigo);
        $this->actingAs($this->operador)->get(route('inspecciones.show', $deSupervisor))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('inspecciones.index'))->assertSee($propia->codigo)->assertSee($deSupervisor->codigo);
        $this->actingAs($this->admin)->get(route('inspecciones.show', $propia))->assertOk();
        $this->actingAs($sinAcceso)->get(route('inspecciones.index'))->assertOk()->assertSee('data-inspecciones-vacio', false);
        $this->actingAs($sinAcceso)->get(route('inspecciones.show', $propia))->assertForbidden();

        $descarga = $this->actingAs($this->auditor)->get(route('inspecciones.foto', [$propia, $foto]))->assertOk();
        $this->assertSame('nosniff', $descarga->headers->get('X-Content-Type-Options'));
        $this->actingAs($sinAcceso)->get(route('inspecciones.foto', [$propia, $foto]))->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('inspecciones.foto', [$deSupervisor, $foto]))->assertNotFound();
        $this->actingAs($this->auditor)->get(route('activos.show', $this->equipo))->assertSee(route('inspecciones.index', ['activo' => $this->equipo->id]));
    }

    public function test_las_inspecciones_registradas_son_inmutables_en_modelo_y_base(): void
    {
        $this->actingAs($this->supervisor)->post(route('inspecciones.store'), $this->envio())->assertSessionHasNoErrors();
        $inspeccion = Inspeccion::query()->sole();

        foreach (['inspecciones', 'respuestas_inspeccion', 'fotos_inspeccion', 'preguntas_inspeccion', 'versiones_plantilla_inspeccion'] as $tabla) {
            try {
                DB::table($tabla)->limit(1)->update(['updated_at' => now()]);
                $this->fail("Se esperaba que {$tabla} rechazara la modificación.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            DB::table('inspecciones')->delete();
            $this->fail('Se esperaba que la base rechazara el borrado.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(LogicException::class);
        $inspeccion->forceFill(['resultado' => 'no_conforme'])->save();
    }

    /**
     * Fase 6, integración de B-01 (D-02): el Auditor consulta inspecciones y descarga sus fotos privadas solo con
     * asignación vigente al proceso. La inactivación conserva el acceso histórico; la revocación lo retira de inmediato.
     */
    public function test_b01_auditor_consulta_inspecciones_y_fotos_solo_con_asignacion_vigente(): void
    {
        $this->actingAs($this->supervisor)->post(route('inspecciones.store'), $this->envio())->assertSessionHasNoErrors();
        $inspeccion = Inspeccion::query()->sole();
        $foto = FotoInspeccion::query()->sole();
        $ficha = route('inspecciones.show', $inspeccion);
        $descarga = route('inspecciones.foto', [$inspeccion, $foto]);

        $ajeno = $this->lectorCon('auditor', $this->otroProceso);
        $sinAsignacion = User::factory()->rol('auditor')->create();
        foreach ([$ajeno, $sinAsignacion] as $usuario) {
            $this->actingAs($usuario)->get($ficha)->assertForbidden();
            $this->actingAs($usuario)->get($descarga)->assertForbidden();
            $this->actingAs($usuario)->get(route('inspecciones.index'))->assertOk()->assertDontSee($ficha);
        }

        $this->actingAs($this->auditor)->get(route('inspecciones.index'))->assertOk()->assertSee($ficha);
        $this->actingAs($this->auditor)->get($ficha)->assertOk()->assertSee('GEN-001');
        $this->actingAs($this->auditor)->get($descarga)->assertOk()->assertDownload('voltimetro.jpg');
        $this->actingAs($this->auditor)->get(route('inspecciones.create'))->assertForbidden();

        $this->proceso->forceFill(['activo' => false])->save();
        $this->actingAs($this->auditor)->get($ficha)->assertOk();
        $this->actingAs($this->auditor)->get($descarga)->assertOk();

        DB::table('proceso_usuario')->where('proceso_id', $this->proceso->id)->where('user_id', $this->auditor->id)->update(['activo' => false]);
        $this->actingAs($this->auditor)->get($ficha)->assertForbidden();
        $this->actingAs($this->auditor)->get($descarga)->assertForbidden();
        $this->actingAs($this->auditor)->get(route('inspecciones.index'))->assertOk()->assertDontSee($ficha);
    }
}
