<?php

namespace Tests\Feature\Ordenes;

use App\Actions\Operaciones\DecidirRecepcion;
use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Enums\EstadoActividad;
use App\Enums\EstadoAutorizacion;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoReserva;
use App\Enums\EstadoTarea;
use App\Models\Actividad;
use App\Models\Evidencia;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\RecepcionOrden;
use App\Models\Reserva;
use App\Models\Tarea;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use App\Queries\Operaciones\RequisitosOrden;
use App\Support\Operaciones\RequisitoCierre;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\TestCase;

/**
 * M5.4: ejecución, recepción técnica (conformidad) y cierre técnico de órdenes por HTTP. Ejecución autorizada,
 * requisitos de ejecución, decisiones conforme/devuelta/rechazada, corrección con reautorización, separación de
 * funciones, manipulación, cancelación, bloqueo de M7/M10 y punto de integración del cierre.
 */
class RecepcionOrdenesTest extends TestCase
{
    use ContextoActividades, ContextoCatalogo, RefreshDatabase;

    private Proceso $procesoOrden;

    /** Supervisora del área, aprobadora técnica designada y ajena a la orden: revisora elegible. */
    private User $sofia;

    private Actividad $act;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Evidencia::DISCO);
        $this->prepararContexto(EstadoOperacion::Planificada);
        $this->procesoOrden = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $this->sofia = User::factory()->rol('supervisor')->create(['name' => 'Sofía Herrera']);
        $this->area->supervisores()->attach($this->sofia->id);
        // B-01 (D-02): el Auditor consulta la orden por su asignación explícita al proceso.
        foreach ([$this->laura, $this->pedro, $this->sofia, $this->auditor] as $usuario) {
            $this->procesoOrden->usuarios()->attach($usuario, ['activo' => true]);
        }
        $this->operacion->forceFill(['proceso_id' => $this->procesoOrden->id])->save();
        $this->act = $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $this->sofia->id])->assertSessionHasNoErrors();
        $this->autorizar();
        $this->estado('en_ejecucion')->assertSessionHasNoErrors();
    }

    /** Flujo real de M5.3: Laura solicita y Sofía aprueba la versión vigente del alcance. */
    private function autorizar(): void
    {
        $this->actingAs($this->laura)->post(route('operaciones.autorizaciones.store', $this->operacion), ['tipo' => 'tecnica'])->assertSessionHasNoErrors();
        $solicitud = $this->operacion->solicitudesAutorizacion()->orderByDesc('numero')->first();
        $this->actingAs($this->sofia)->patch(route('operaciones.autorizaciones.decidir', [$this->operacion, $solicitud]), ['decision' => 'aprobada'])
            ->assertSessionHasNoErrors();
    }

    private function estado(string $estado, ?string $motivo = null, ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.show', $this->operacion))
            ->patch(route('operaciones.estado', $this->operacion), array_filter(['estado' => $estado, 'motivo' => $motivo]));
    }

    /** Pedro, responsable, ejecuta la actividad por HTTP: iniciar, avance 100 % y completar. */
    private function ejecutar(?Actividad $actividad = null): void
    {
        $actividad ??= $this->act;
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $actividad), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.avance', $actividad), ['avance' => 100])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $actividad), ['estado' => 'completada'])->assertSessionHasNoErrors();
    }

    private function solicitar(?User $actor = null, array $datos = []): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.show', $this->operacion))
            ->post(route('operaciones.recepciones.store', $this->operacion), $datos);
    }

    private function decidir(User $actor, RecepcionOrden $recepcion, string $decision, ?string $motivo = null, array $extra = []): TestResponse
    {
        return $this->actingAs($actor)->from(route('operaciones.show', $this->operacion))
            ->patch(route('operaciones.recepciones.decidir', [$this->operacion, $recepcion]),
                array_filter(['decision' => $decision, 'motivo' => $motivo]) + $extra
                    + ($decision === 'conforme' ? ['declara_sin_incidencias' => '1'] : []));
    }

    private function ultima(): RecepcionOrden
    {
        return $this->operacion->recepciones()->orderByDesc('numero')->firstOrFail();
    }

    private function error(string $campo): string
    {
        return (string) session('errors')?->first($campo);
    }

    public function test_la_conformidad_exige_declaracion_explicita_y_la_conserva_en_la_recepcion(): void
    {
        $this->ejecutar();
        $this->solicitar()->assertSessionHasNoErrors();
        $recepcion = $this->ultima();
        $this->actingAs($this->sofia)->patch(route('operaciones.recepciones.decidir', [$this->operacion, $recepcion]), [
            'decision' => 'conforme',
        ])->assertSessionHasErrors('declara_sin_incidencias');
        $this->assertSame(EstadoRecepcion::Pendiente, $recepcion->fresh()->estado);
        $this->decidir($this->sofia, $recepcion, 'conforme')->assertSessionHasNoErrors();
        $this->assertSame(DecidirRecepcion::DECLARACION, $recepcion->fresh()->motivo_decision);
    }

    private function pdf(): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-m54-');
        file_put_contents($ruta, "%PDF-1.4\n".str_repeat('0', 2048)."\n%%EOF");

        return new UploadedFile($ruta, 'Acta de prueba.pdf', null, null, true);
    }

    public function test_evidencia_complementaria_en_correccion_conserva_alcance_archivos_y_conformidad(): void
    {
        $ruta = route('actividades.evidencias.store', $this->act);
        $this->actingAs($this->pedro)->post($ruta, ['archivo' => $this->pdf()])->assertSessionHasNoErrors();
        $original = $this->act->evidencias()->sole();
        $contenido = Storage::disk(Evidencia::DISCO)->get($original->ruta);
        $this->ejecutar();
        $antes = $this->act->fresh()->getAttributes();
        $huella = app(AutorizacionOrden::class)->huellaActual($this->operacion);
        $this->actingAs($this->pedro)->post($ruta, ['archivo' => $this->pdf()])->assertForbidden();
        $this->solicitar()->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->post($ruta, ['archivo' => $this->pdf()])->assertForbidden();
        $this->decidir($this->sofia, $this->ultima(), 'devuelta', 'Adjuntar una fotografía complementaria del resultado.')->assertSessionHasNoErrors();
        foreach ([$this->otroOperador, $this->auditor, $this->otroSupervisor] as $actor) {
            $this->actingAs($actor)->post($ruta, ['archivo' => $this->pdf()])->assertForbidden();
        }
        $this->actingAs($this->pedro)->post($ruta, ['archivo' => UploadedFile::fake()->create('mal.exe', 10)])
            ->assertSessionHasErrors('archivo', null, 'evidencia');
        $this->actingAs($this->pedro)->post($ruta, ['archivo' => $this->pdf()])->assertSessionHasNoErrors();
        $nueva = $this->act->evidencias()->latest('id')->first();
        $this->assertNotSame($original->ruta, $nueva->ruta);
        $this->assertSame($this->pedro->id, $nueva->user_id);
        $this->assertNotNull($nueva->created_at);
        $this->assertSame($contenido, Storage::disk(Evidencia::DISCO)->get($original->ruta));
        $this->assertSame($antes, $this->act->fresh()->getAttributes());
        $this->assertSame($huella, app(AutorizacionOrden::class)->huellaActual($this->operacion->fresh()));
        $this->assertSame(EstadoAutorizacion::Aprobada, app(AutorizacionOrden::class)->estado($this->operacion->fresh()));
        $this->solicitar()->assertSessionHasNoErrors();
        $this->assertSame(2, $this->ultima()->resumen['evidencias']);
        $this->decidir($this->sofia, $this->ultima(), 'conforme')->assertSessionHasNoErrors();
        $this->estado('finalizada')->assertSessionHasErrors('estado');
        $this->assertSame(EstadoOperacion::EnRevision, $this->operacion->fresh()->estado);
    }

    public function test_complemento_requiere_autorizacion_vigente_y_transicion_de_correccion(): void
    {
        $this->ejecutar();
        $this->solicitar()->assertSessionHasNoErrors();
        $this->estado('en_ejecucion', 'Se necesita una evidencia complementaria.')->assertSessionHasNoErrors();
        $ruta = route('actividades.evidencias.store', $this->act);
        $this->operacion->forceFill(['fecha_limite' => '2027-02-01'])->save();
        $this->actingAs($this->pedro)->post($ruta, ['archivo' => $this->pdf()])->assertForbidden();
        $this->autorizar();
        $this->actingAs($this->pedro)->post($ruta, ['archivo' => $this->pdf()])->assertSessionHasNoErrors();
        foreach ([EstadoOperacion::Planificada, EstadoOperacion::Cancelada, EstadoOperacion::Finalizada, EstadoOperacion::EnRevision] as $estado) {
            $this->operacion->refresh()->forceFill(['estado' => $estado])->save();
            $this->actingAs($this->pedro)->post($ruta, ['archivo' => $this->pdf()])->assertForbidden();
        }
        $this->assertSame(1, $this->act->evidencias()->count());
    }

    public function test_recorrido_completo_hasta_recepcion_conforme_sin_habilitar_finalizar(): void
    {
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee(['Ejecución, recepción y cierre', 'Requisitos para solicitar la recepción técnica', '0 de 1 completadas'])
            ->assertDontSee('Solicitar recepción técnica</button>', false);

        $this->ejecutar();
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))
            ->assertSee(['1 de 1 completadas', 'Solicitar recepción técnica</button>'], false);

        $this->solicitar(datos: ['observaciones' => 'Trabajo terminado; revisar tablero 3.'])->assertSessionHasNoErrors()
            ->assertRedirect(route('operaciones.show', $this->operacion).'#recepcion');
        $recepcion = $this->ultima();
        $this->assertSame([1, EstadoRecepcion::Pendiente, $this->laura->id], [$recepcion->numero, $recepcion->estado, (int) $recepcion->solicitada_por_id]);
        $this->assertSame(EstadoOperacion::EnRevision, $this->operacion->fresh()->estado);
        $this->assertSame(1, $recepcion->resumen['actividades']['completadas']);
        $this->assertNotNull($recepcion->solicitud_autorizacion_id);

        // Sofía inspecciona el trabajo y decide; nadie más ve el formulario.
        $this->actingAs($this->sofia)->get(route('operaciones.show', $this->operacion))
            ->assertSee(['Recepción n.º 1 pendiente de revisión', 'Decisión de recepción', 'Trabajo terminado; revisar tablero 3.']);
        foreach ([$this->laura, $this->admin, $this->auditor, $this->pedro] as $actor) {
            $this->actingAs($actor)->get(route('operaciones.show', $this->operacion))->assertOk()->assertDontSee('Decisión de recepción');
        }

        $this->decidir($this->sofia, $recepcion, 'conforme')->assertSessionHasNoErrors();
        $recepcion->refresh();
        $this->assertSame([EstadoRecepcion::Conforme, $this->sofia->id], [$recepcion->estado, (int) $recepcion->decidida_por_id]);
        $this->assertNotNull($recepcion->huella_decision);
        $this->assertSame(EstadoOperacion::EnRevision, $this->operacion->fresh()->estado);

        // Todos los requisitos técnicos cumplidos. B-13: en esta orden general la consulta de asociaciones B-13 es
        // completa y sin tickets, así que M7 se cumple; el bloqueo restante es el cierre financiero (M10), aparte.
        $requisitos = collect(app(RequisitosOrden::class)->cierreTecnico($this->operacion->fresh()))->keyBy('clave');
        foreach (['actividades', 'tareas', 'evidencias', 'autorizacion', 'recepcion', 'recursos', 'incidencias'] as $clave) {
            $this->assertSame(EstadoRequisito::Cumplido, $requisitos[$clave]->estado, $clave);
        }
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))
            ->assertSee(['Recepción técnica conforme', 'Incidencias resueltas (M7)', 'Validación financiera (M10)',
                'falta el cierre financiero confirmado', 'Aún no puede finalizarse'])
            ->assertDontSee('value="finalizada"', false);

        $this->estado('finalizada')->assertSessionHasErrors('estado');
        $this->assertStringContainsString('(M10)', $this->error('estado'));
        $this->assertStringNotContainsString('recepción', $this->error('estado'));
        $this->assertSame(EstadoOperacion::EnRevision, $this->operacion->fresh()->estado);

        $eventos = DB::table('eventos_auditoria')->whereIn('accion', ['operacion.recepcion_solicitada', 'operacion.recepcion_decidida'])->orderBy('id')->get();
        $this->assertSame([$this->laura->id, $this->sofia->id], $eventos->pluck('actor_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(['antes' => 'pendiente', 'despues' => 'conforme'], json_decode($eventos[1]->valores, true)['recepcion_estado']);
        // Observaciones y motivos quedan en la recepción, no en la bitácora.
        $this->assertStringNotContainsString('tablero 3', DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE));
    }

    public function test_m7_cumplido_no_finaliza_mientras_m10_no_acredite_el_cierre_financiero(): void
    {
        // Punto de integración: aunque M7 acredite sus incidencias, la finalización exige además el control M10.
        $this->app->bind(ControlIncidenciasOrden::class, fn () => new class implements ControlIncidenciasOrden
        {
            public function requisito(Operacion $operacion): RequisitoCierre
            {
                return new RequisitoCierre('incidencias', 'Incidencias resueltas (M7)', EstadoRequisito::Cumplido, 'Sin incidencias abiertas.');
            }
        });
        $this->ejecutar();
        $this->solicitar()->assertSessionHasNoErrors();
        $this->estado('finalizada')->assertSessionHasErrors('estado');
        $this->assertStringContainsString('recepción', $this->error('estado'));

        $this->decidir($this->sofia, $this->ultima(), 'conforme')->assertSessionHasNoErrors();
        $this->estado('finalizada')->assertSessionHasErrors('estado');
        $this->assertStringContainsString('(M10)', $this->error('estado'));
        $this->assertStringNotContainsString('(M7)', $this->error('estado'));
        $this->assertSame(EstadoOperacion::EnRevision, $this->operacion->fresh()->estado);

        // Solo cuando M10 también acredite su control (aquí, una implementación de prueba) se finaliza.
        $this->app->bind(ControlFinancieroOrden::class, fn () => new class implements ControlFinancieroOrden
        {
            public function requisito(Operacion $operacion): RequisitoCierre
            {
                return new RequisitoCierre('finanzas', 'Validación financiera (M10)', EstadoRequisito::Cumplido, 'Cierre financiero acreditado.');
            }
        });
        $this->estado('finalizada')->assertSessionHasNoErrors();
        $operacion = $this->operacion->fresh();
        $this->assertSame(EstadoOperacion::Finalizada, $operacion->estado);
        $this->assertNotNull($operacion->fecha_cierre);
    }

    public function test_trabajo_incompleto_no_permite_solicitar_la_recepcion(): void
    {
        $this->solicitar()->assertSessionHasErrors('recepcion');
        $this->assertStringContainsString('1 actividad sigue pendiente o en ejecución', $this->error('recepcion'));

        // Por la transición genérica tampoco: «enviar a revisión» es la misma solicitud.
        $this->estado('en_revision')->assertSessionHasErrors('estado');
        $this->assertStringContainsString('No se puede solicitar la recepción técnica', $this->error('estado'));

        $tarea = Tarea::factory()->for($this->act)->create(['estado' => EstadoTarea::Pendiente]);
        $this->act->forceFill(['estado' => EstadoActividad::Completada])->save();
        $this->solicitar()->assertSessionHasErrors('recepcion');
        $this->assertStringContainsString('1 tarea sigue pendiente', $this->error('recepcion'));

        $tarea->forceFill(['estado' => EstadoTarea::Completada])->save();
        $this->solicitar()->assertSessionHasNoErrors();
        $this->assertSame(0, Tarea::query()->where('estado', EstadoTarea::Pendiente->value)->count());
        $this->assertSame(1, RecepcionOrden::query()->count());
    }

    public function test_la_evidencia_exigida_por_el_catalogo_se_registra_antes_de_completar(): void
    {
        $plantilla = $this->plantilla('TERMO', ['evidencia_requerida' => true, 'evidencia_detalle' => 'Termograma del tablero']);
        $this->act->forceFill(['estado' => EstadoActividad::Cancelada])->save();
        $this->act = Actividad::factory()->en($this->operacion, $this->pedro)->create(['catalogo_actividad_id' => $plantilla->id,
            'version_catalogo_actividad_id' => $plantilla->versionActual()->value('id'), 'fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);
        $this->autorizar();

        $this->actingAs($this->pedro)->patch(route('actividades.estado', $this->act), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.avance', $this->act), ['avance' => 100])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $this->act), ['estado' => 'completada'])->assertSessionHasErrors('estado');
        $this->assertStringContainsString('el catálogo exige registrar evidencia (Termograma del tablero)', $this->error('estado'));

        // Requisito visible también en la orden.
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertSee('Falta evidencia exigida en: '.$this->act->codigo);

        $this->actingAs($this->pedro)->post(route('actividades.evidencias.store', $this->act), ['archivo' => $this->pdf()])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $this->act), ['estado' => 'completada'])->assertSessionHasNoErrors();
        $this->solicitar()->assertSessionHasNoErrors();
        $this->assertSame(1, $this->ultima()->resumen['evidencias']);

        // La evidencia sigue siendo privada: se descarga con autorización por objeto.
        $evidencia = Evidencia::query()->sole();
        $this->actingAs($this->sofia)->get(route('actividades.evidencias.show', [$this->act, $evidencia]))->assertOk();
        $this->actingAs($this->otroOperador)->get(route('actividades.evidencias.show', [$this->act, $evidencia]))->assertForbidden();
    }

    public function test_evidencia_exigida_faltante_en_actividad_completada_bloquea_la_recepcion(): void
    {
        // Caso histórico: actividad completada antes de M5.4 sin la evidencia exigida.
        $plantilla = $this->plantilla('TERMO', ['evidencia_requerida' => true]);
        $this->act->forceFill(['estado' => EstadoActividad::Cancelada])->save();
        $this->act = Actividad::factory()->en($this->operacion, $this->pedro)->create(['catalogo_actividad_id' => $plantilla->id,
            'version_catalogo_actividad_id' => $plantilla->versionActual()->value('id'), 'estado' => EstadoActividad::Completada]);
        $this->autorizar();
        $this->solicitar()->assertSessionHasErrors('recepcion');
        $this->assertStringContainsString('Requiere registrar la evidencia que exige el catálogo en la actividad '.$this->act->codigo, $this->error('recepcion'));
    }

    public function test_devolucion_correccion_con_reautorizacion_y_nueva_recepcion(): void
    {
        $this->ejecutar();
        $this->solicitar()->assertSessionHasNoErrors();
        $primera = $this->ultima();

        $this->decidir($this->sofia, $primera, 'devuelta')->assertSessionHasErrors('motivo');
        $this->assertSame(EstadoRecepcion::Pendiente, $primera->fresh()->estado);
        $this->decidir($this->sofia, $primera, 'devuelta', 'Falta reapretar las borneras del tablero 3.')->assertSessionHasNoErrors();

        $primera->refresh();
        $this->assertSame([EstadoRecepcion::Devuelta, 'Falta reapretar las borneras del tablero 3.'], [$primera->estado, $primera->motivo_decision]);
        $operacion = $this->operacion->fresh();
        $this->assertSame(EstadoOperacion::EnEjecucion, $operacion->estado);
        $transicion = $operacion->transiciones()->latest('id')->first();
        $this->assertSame([EstadoOperacion::EnRevision, EstadoOperacion::EnEjecucion, $this->sofia->id],
            [$transicion->estado_anterior, $transicion->estado_nuevo, (int) $transicion->user_id]);
        $this->assertStringContainsString('Falta reapretar las borneras', $transicion->motivo);

        // Corrección: una actividad nueva cambia el alcance autorizado; sin reautorizar no se ejecuta ni se reenvía.
        $correccion = Actividad::factory()->en($operacion, $this->pedro)->create(['nombre' => 'Reapriete de borneras', 'estado' => EstadoActividad::Pendiente,
            'fecha_inicio' => '2026-12-11', 'fecha_limite' => '2026-12-12']);
        $this->assertSame(EstadoAutorizacion::Desactualizada, app(AutorizacionOrden::class)->estado($operacion->fresh()));
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $correccion), ['estado' => 'en_ejecucion'])->assertSessionHasErrors('estado');

        $this->autorizar();
        $this->ejecutar($correccion);
        $this->solicitar(datos: ['observaciones' => 'Corregido.'])->assertSessionHasNoErrors();
        $segunda = $this->ultima();
        $this->assertSame([2, $primera->id, EstadoRecepcion::Pendiente], [$segunda->numero, (int) $segunda->reenvio_de_id, $segunda->estado]);
        // El historial de la recepción anterior no cambia.
        $this->assertSame([EstadoRecepcion::Devuelta, $this->sofia->id], [$primera->fresh()->estado, (int) $primera->fresh()->decidida_por_id]);

        $this->decidir($this->sofia, $segunda, 'conforme')->assertSessionHasNoErrors();
        $this->actingAs($this->auditor)->get(route('operaciones.show', $this->operacion))
            ->assertSeeInOrder(['Recepción n.º 2', 'Conforme', 'Recepción n.º 1', 'Devuelta para corrección', 'Falta reapretar las borneras']);
    }

    public function test_rechazo_deja_la_orden_en_revision_sin_invalidar_la_autorizacion(): void
    {
        $this->ejecutar();
        $this->solicitar()->assertSessionHasNoErrors();
        $this->decidir($this->sofia, $this->ultima(), 'rechazada')->assertSessionHasErrors('motivo');
        $this->decidir($this->sofia, $this->ultima(), 'rechazada', 'El trabajo no corresponde a la especificación.')->assertSessionHasNoErrors();

        $operacion = $this->operacion->fresh();
        $this->assertSame(EstadoOperacion::EnRevision, $operacion->estado);
        $this->assertSame(EstadoAutorizacion::Aprobada, app(AutorizacionOrden::class)->estado($operacion));
        $this->estado('finalizada')->assertSessionHasErrors('estado');
        $this->assertStringContainsString('fue rechazada', $this->error('estado'));

        // El supervisor no puede convertir el rechazo en conformidad: ni decide ni existe esa vía.
        $this->decidir($this->laura, $this->ultima(), 'conforme')->assertForbidden();
        $this->decidir($this->sofia, $this->ultima(), 'conforme')->assertSessionHasErrors('decision');
        $this->assertSame(EstadoRecepcion::Rechazada, $this->ultima()->estado);

        // Decide expresamente devolverla a ejecución, con motivo, y vuelve a solicitarla como registro nuevo.
        $this->estado('en_ejecucion')->assertSessionHasErrors('motivo');
        $this->estado('en_ejecucion', 'Se rehará la medición con el equipo calibrado.')->assertSessionHasNoErrors();
        $this->solicitar()->assertSessionHasNoErrors();
        $this->assertSame([2, EstadoRecepcion::Pendiente], [$this->ultima()->numero, $this->ultima()->estado]);
        $this->assertSame(EstadoRecepcion::Rechazada, RecepcionOrden::query()->where('numero', 1)->sole()->estado);
    }

    public function test_separacion_de_funciones_y_revisores_sin_permiso(): void
    {
        $this->ejecutar();
        $this->solicitar()->assertSessionHasNoErrors();
        $recepcion = $this->ultima();

        // Supervisor a cargo, responsable de la actividad, Administrador, Auditor y supervisor sin designación.
        foreach ([$this->laura, $this->pedro, $this->admin, $this->auditor, $this->otroSupervisor] as $actor) {
            $this->decidir($actor, $recepcion, 'conforme')->assertForbidden();
        }
        // Una aprobadora que pasa a ser responsable de una actividad de la orden ya no certifica ese trabajo.
        $propia = Actividad::factory()->en($this->operacion, $this->sofia)->create(['estado' => EstadoActividad::Cancelada]);
        $this->decidir($this->sofia, $recepcion, 'conforme')->assertForbidden();
        $propia->delete();
        // Designación revocada: sin facultad, y la ficha avisa de que no hay revisor elegible.
        $this->actingAs($this->admin)->patch(route('areas.aprobadores.revocar', [$this->area, $this->sofia]))->assertSessionHasNoErrors();
        $this->decidir($this->sofia, $recepcion, 'conforme')->assertForbidden();
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertSee('No hay ningún revisor elegible');
        // Cuenta inactiva: denegada aunque conserve la designación.
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $this->sofia->id])->assertSessionHasNoErrors();
        $this->sofia->forceFill(['activo' => false])->save();
        $this->assertTrue(Gate::forUser($this->sofia->fresh())->denies('decidirRecepcion', $this->operacion->fresh()));
        $this->assertSame(EstadoRecepcion::Pendiente, $recepcion->fresh()->estado);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'operacion.recepcion_decidida')->count());
    }

    public function test_quien_solicita_la_recepcion_no_puede_decidirla(): void
    {
        // Diego supervisa el área, es aprobador designado y gestiona la orden: solicita, pero no decide su solicitud.
        $this->area->supervisores()->attach($this->otroSupervisor->id);
        $this->procesoOrden->usuarios()->attach($this->otroSupervisor, ['activo' => true]);
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $this->otroSupervisor->id])->assertSessionHasNoErrors();
        $this->ejecutar();
        $this->solicitar($this->otroSupervisor)->assertSessionHasNoErrors();

        $this->actingAs($this->otroSupervisor)->get(route('operaciones.show', $this->operacion))
            ->assertSee('Solicitaste esta recepción: debe decidirla otro revisor autorizado.')->assertDontSee('Decisión de recepción');
        $this->decidir($this->otroSupervisor, $this->ultima(), 'conforme')->assertSessionHasErrors('decision');
        $this->assertStringContainsString('que solicitaste tú', $this->error('decision'));
        $this->assertSame(EstadoRecepcion::Pendiente, $this->ultima()->estado);
        $this->decidir($this->sofia, $this->ultima(), 'conforme')->assertSessionHasNoErrors();
    }

    public function test_solicitudes_manipuladas_doble_envio_y_trabajo_modificado(): void
    {
        $this->ejecutar();
        foreach (['solicitada_por_id' => $this->pedro->id, 'estado' => 'conforme', 'huella' => str_repeat('a', 64), 'numero' => 9] as $campo => $valor) {
            $this->solicitar(datos: [$campo => $valor])->assertSessionHasErrors($campo);
        }
        $this->assertSame(0, RecepcionOrden::query()->count());

        $this->solicitar()->assertSessionHasNoErrors();
        // Doble envío: la orden ya está en revisión y no se duplica la solicitud.
        $this->solicitar()->assertStatus(302)->assertSessionHasErrors('recepcion');
        $this->assertStringContainsString('ya está en revisión', $this->error('recepcion'));
        $this->assertSame(1, RecepcionOrden::query()->count());
        $recepcion = $this->ultima();

        $this->decidir($this->sofia, $recepcion, 'aprobada')->assertSessionHasErrors('decision');
        $this->decidir($this->sofia, $recepcion, 'conforme', null, ['decidida_por_id' => $this->laura->id])->assertSessionHasErrors('decidida_por_id');

        // Una recepción de otra orden bajo esta URL responde 404.
        $otra = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnRevision)->create(['proceso_id' => $this->procesoOrden->id]);
        $ajena = $otra->recepciones()->forceCreate(['numero' => 1, 'estado' => EstadoRecepcion::Pendiente, 'huella' => str_repeat('b', 64),
            'resumen' => [], 'solicitada_por_id' => $this->laura->id]);
        $this->decidir($this->sofia, $ajena, 'conforme')->assertNotFound();
        $this->assertSame(EstadoRecepcion::Pendiente, $ajena->fresh()->estado);

        // El trabajo cambia después de solicitar (p. ej. una evidencia nueva): no puede decidirse sobre el estado anterior.
        $this->act->evidencias()->forceCreate(['user_id' => $this->pedro->id, 'nombre_original' => 'x.pdf', 'ruta' => 'evidencias/x.pdf', 'mime' => 'application/pdf', 'tamano' => 10]);
        $this->decidir($this->sofia, $recepcion, 'conforme')->assertSessionHasErrors('decision');
        $this->assertStringContainsString('El trabajo cambió', $this->error('decision'));
        $this->assertSame(EstadoRecepcion::Pendiente, $recepcion->fresh()->estado);
    }

    public function test_una_recepcion_se_decide_una_sola_vez(): void
    {
        $this->ejecutar();
        $this->solicitar()->assertSessionHasNoErrors();
        $recepcion = $this->ultima();
        $this->decidir($this->sofia, $recepcion, 'conforme')->assertSessionHasNoErrors();
        // Un segundo envío del mismo formulario (otra pestaña) no cambia la decisión.
        $this->decidir($this->sofia, $recepcion, 'rechazada', 'Cambio de opinión tardío.')->assertSessionHasErrors('decision');
        $this->assertStringContainsString('ya no está pendiente', $this->error('decision'));
        $this->assertSame(EstadoRecepcion::Conforme, $recepcion->fresh()->estado);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'operacion.recepcion_decidida')->count());

        // Carrera simulada: la recepción se resolvió entre la lectura y la escritura condicional.
        $this->estado('en_ejecucion', 'Se amplía la inspección.')->assertSessionHasNoErrors();
        $this->solicitar()->assertSessionHasNoErrors();
        $segunda = $this->ultima();
        DB::listen(function ($consulta) use ($segunda) {
            if (str_starts_with($consulta->sql, 'select') && str_contains($consulta->sql, '"recepciones_orden"') && str_contains($consulta->sql, 'max(')) {
                DB::table('recepciones_orden')->where('id', $segunda->id)->where('estado', 'pendiente')
                    ->update(['estado' => 'conforme', 'decidida_por_id' => $this->admin->id, 'decidida_at' => now()]);
            }
        });
        $this->decidir($this->sofia, $segunda, 'devuelta', 'Intento perdedor de la carrera.')->assertSessionHasErrors('decision');
        $this->assertSame(EstadoOperacion::EnRevision, $this->operacion->fresh()->estado);
    }

    public function test_cancelar_o_devolver_con_recepcion_pendiente_la_anula_sin_decision(): void
    {
        $this->ejecutar();
        $this->solicitar()->assertSessionHasNoErrors();
        $this->estado('en_ejecucion', 'El cliente pidió ampliar la revisión.')->assertSessionHasNoErrors();
        $primera = $this->ultima();
        $this->assertSame([EstadoRecepcion::Anulada, null, 'El cliente pidió ampliar la revisión.'], [$primera->estado, $primera->decidida_por_id, $primera->motivo_decision]);

        $this->solicitar()->assertSessionHasNoErrors();
        $this->estado('cancelada', 'Se suspende el contrato del servicio.')->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::Cancelada, $this->operacion->fresh()->estado);
        $segunda = $this->ultima();
        $this->assertSame(EstadoRecepcion::Anulada, $segunda->estado);
        $this->assertSame(2, DB::table('eventos_auditoria')->where('accion', 'operacion.recepcion_anulada')->count());

        // Orden terminal: nadie decide ni solicita; las actividades no se ejecutan.
        $this->decidir($this->sofia, $segunda, 'conforme')->assertForbidden();
        $this->solicitar()->assertForbidden();
        $this->actingAs($this->pedro)->patch(route('actividades.avance', $this->act), ['avance' => 50])->assertForbidden();
    }

    public function test_operador_y_auditor_consultan_sin_modificar(): void
    {
        $this->ejecutar();
        $this->solicitar($this->pedro)->assertForbidden();
        $this->solicitar($this->auditor)->assertForbidden();
        $this->solicitar($this->otroSupervisor)->assertForbidden();
        $this->assertSame(0, RecepcionOrden::query()->count());

        $this->solicitar()->assertSessionHasNoErrors();
        foreach ([$this->pedro, $this->auditor] as $actor) {
            $this->actingAs($actor)->get(route('operaciones.show', $this->operacion))->assertOk()
                ->assertSee('Historial de recepciones y decisiones')->assertSee('Recepción n.º 1')
                ->assertDontSee('Decisión de recepción')->assertDontSee('Solicitar recepción técnica</button>', false);
        }
        // Quien no ve la orden no la alcanza por URL.
        $this->actingAs($this->otroOperador)->get(route('operaciones.show', $this->operacion))->assertForbidden();
    }

    public function test_reservas_pendientes_y_recursos_en_uso_bloquean_el_cierre(): void
    {
        $this->ejecutar();
        $reserva = Reserva::factory()->create(['operacion_id' => $this->operacion->id]);
        // La recepción no exige liberar recursos; el cierre técnico sí.
        $this->solicitar()->assertSessionHasNoErrors();
        $this->decidir($this->sofia, $this->ultima(), 'conforme')->assertSessionHasNoErrors();
        $this->estado('finalizada')->assertSessionHasErrors('estado');
        $this->assertStringContainsString('1 reserva sigue pendiente', $this->error('estado'));

        $reserva->forceFill(['estado' => EstadoReserva::EnUso, 'activada_at' => now()])->save();
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertSee('1 recurso sigue entregado con unidades pendientes de devolución (registra su devolución)');
    }

    public function test_cambio_de_alcance_tras_la_ejecucion_bloquea_la_recepcion(): void
    {
        $this->ejecutar();
        $this->operacion->forceFill(['fecha_limite' => '2027-01-31'])->save();
        $this->solicitar()->assertSessionHasErrors('recepcion');
        $this->assertStringContainsString('el alcance cambió después de la autorización', $this->error('recepcion'));

        $this->autorizar();
        $this->solicitar()->assertSessionHasNoErrors();
        // Un cambio de alcance después de la conformidad también deja sin efecto el cierre.
        $this->decidir($this->sofia, $this->ultima(), 'conforme')->assertSessionHasNoErrors();
        $this->operacion->forceFill(['fecha_limite' => '2027-02-15'])->save();
        $this->estado('finalizada')->assertSessionHasErrors('estado');
        $this->assertStringContainsString('el alcance cambió', $this->error('estado'));
    }

    public function test_ordenes_iniciadas_antes_de_m53_pueden_solicitar_la_recepcion(): void
    {
        $previa = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnEjecucion)->create();
        Actividad::factory()->en($previa, $this->pedro)->create(['estado' => EstadoActividad::Completada]);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $previa))->assertSessionHasNoErrors();
        $recepcion = $previa->recepciones()->sole();
        $this->assertNull($recepcion->solicitud_autorizacion_id);
        $this->assertSame(EstadoOperacion::EnRevision, $previa->fresh()->estado);
    }
}
