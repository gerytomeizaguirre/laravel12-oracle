<?php

namespace Tests\Feature\Infraestructura;

use App\Enums\EstadoActividad;
use App\Enums\EstadoAutorizacion;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoTareaTrabajo;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Models\SolicitudAutorizacion;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Etapa 3 de docs/RELACION_PROYECTOS_ORDENES_TAREAS.md (R1, R2, R4, R6, R9): una tarea de proyecto solo registra
 * ejecución con la orden central en ejecución y autorización técnica Aprobada sobre el alcance vigente, vinculada a una
 * actividad de esa orden en ejecución y dentro de su período. Las solicitudes y decisiones usan las rutas M5 reales.
 * Las tareas de mantenimiento no cambian (R15). SQLite :memory:.
 */
class TareasProyectoAutorizacionEtapa3Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $aprobadora;

    private User $operador;

    private User $auditor;

    private User $operadorAjeno;

    private Area $area;

    private Proceso $elec;

    private Activo $activo;

    private Proyecto $proyecto;

    private Operacion $orden;

    private Actividad $actividad;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        config(['revision.administrador_gestiona_tareas' => false]);
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create(['nombre' => 'Área A']);
        $otra = Area::factory()->create(['nombre' => 'Área B']);
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $otra->id]);
        $tipo = $this->tipo([$this->elec, $hidro]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['name' => 'Laura Supervisora', 'area_id' => $this->area->id]);
        $this->aprobadora = User::factory()->rol('supervisor')->create(['name' => 'Sofía Aprobadora', 'area_id' => $this->area->id]);
        $this->operador = User::factory()->rol('operador')->create(['name' => 'Pedro Operador', 'area_id' => $this->area->id]);
        $this->auditor = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->supervisor, $this->aprobadora] as $s) {
            $this->area->supervisores()->attach($s->id);
        }
        foreach ([$this->supervisor, $this->aprobadora, $this->operador, $this->auditor] as $u) {
            $this->elec->usuarios()->attach($u, ['activo' => true]);
        }
        $this->operadorAjeno = User::factory()->rol('operador')->create(['name' => 'Marta Ajena', 'area_id' => $otra->id]);
        $hidro->usuarios()->attach($this->operadorAjeno, ['activo' => true]);
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $this->aprobadora->id])->assertSessionHasNoErrors();
        $infra = new InfraestructuraCritica;
        $infra->forceFill(['codigo' => 'INF-A', 'nombre' => 'Planta A', 'area_id' => $this->area->id, 'criticidad' => 'alta', 'estado' => 'operativa',
            'creado_por_id' => $this->admin->id])->save();
        $this->activo = $this->activo($this->elec, $tipo, ['codigo' => 'PLT-1', 'infraestructura_id' => $infra->id]);

        $this->proyecto = $this->nuevoProyecto('Ampliación de red');
        $this->orden = $this->proyecto->operacion;
        $this->actividad = $this->actividadEn($this->orden, EstadoActividad::EnEjecucion, ['nombre' => 'Tendido de cableado']);
    }

    private function nuevoProyecto(string $nombre): Proyecto
    {
        $this->actingAs($this->supervisor)->post(route('proyectos.store'), [
            'nombre' => $nombre, 'objetivo' => 'Objetivo de '.$nombre.'.', 'alcance' => 'Tendido y pruebas.',
            'modalidad' => 'interna', 'proceso_id' => $this->elec->id, 'subarea_id' => '', 'activo_id' => '', 'supervisor_id' => $this->supervisor->id,
            'coordinador_id' => '', 'prioridad' => 'media', 'fecha_inicio' => '2026-03-01', 'fecha_limite' => '2026-05-30', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        return Proyecto::query()->latest('id')->firstOrFail();
    }

    private function actividadEn(Operacion $orden, EstadoActividad $estado, array $datos = []): Actividad
    {
        return Actividad::factory()->en($orden, $this->operador)->estado($estado)
            ->create($datos + ['fecha_inicio' => '2026-03-01', 'fecha_limite' => '2026-04-30']);
    }

    private function tarea(?Actividad $actividad = null, array $datos = []): TareaTrabajo
    {
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), $datos + [
            'pertenece_a' => 'proyecto', 'proyecto_id' => $this->proyecto->id, 'descripcion' => 'Tender cable del tablero',
            'responsable_id' => $this->operador->id, 'fecha_prevista' => '2026-03-15', 'actividad_id' => $actividad?->id ?? '',
        ])->assertSessionHasNoErrors();

        return TareaTrabajo::query()->latest('id')->firstOrFail();
    }

    private function enEjecucion(?Operacion $orden = null): void
    {
        ($orden ?? $this->orden)->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
    }

    /** Camino M5: planificada → autorización aprobada → en ejecución (con solicitud, ya no es SinControl). */
    private function iniciarAutorizada(): void
    {
        $this->orden->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        $this->autorizar();
        $this->enEjecucion();
        $this->assertSame(EstadoAutorizacion::Aprobada, $this->estadoAutorizacion());
    }

    private function solicitar(): void
    {
        $this->actingAs($this->supervisor)->from(route('operaciones.show', $this->orden))
            ->post(route('operaciones.autorizaciones.store', $this->orden), ['tipo' => 'tecnica'])->assertSessionHasNoErrors();
    }

    private function decidir(string $decision, ?string $motivo = null): void
    {
        $ultima = $this->orden->solicitudesAutorizacion()->orderByDesc('numero')->firstOrFail();
        $this->actingAs($this->aprobadora)->from(route('operaciones.show', $this->orden))
            ->patch(route('operaciones.autorizaciones.decidir', [$this->orden, $ultima]), array_filter(['decision' => $decision, 'motivo' => $motivo]))
            ->assertSessionHasNoErrors();
    }

    private function autorizar(): void
    {
        $this->solicitar();
        $this->decidir('aprobada');
        $this->assertSame(EstadoAutorizacion::Aprobada, $this->estadoAutorizacion());
    }

    private function estadoAutorizacion(): EstadoAutorizacion
    {
        return app(AutorizacionOrden::class)->estado($this->orden->fresh());
    }

    private function avanzar(TareaTrabajo $tarea, EstadoTareaTrabajo $estado, ?User $actor = null, array $extra = []): TestResponse
    {
        return $this->actingAs($actor ?? $this->operador)->from(route('tareas-trabajo.index'))
            ->patch(route('tareas-trabajo.avance', $tarea), $extra + ['estado' => $estado->value, 'comentario' => 'Avance de campo.']);
    }

    private function eventosDeAvance(): int
    {
        return DB::table('eventos_mantenimiento')->whereIn('accion', ['tarea.pendiente', 'tarea.en_progreso', 'tarea.completada'])->count();
    }

    /** R6: un rechazo no cambia la tarea, no deja archivos y no registra eventos de ejecución. */
    private function assertBloqueada(TareaTrabajo $tarea, string $motivo, EstadoTareaTrabajo $intento = EstadoTareaTrabajo::EnProgreso): void
    {
        $antes = $tarea->fresh()->getAttributes();
        $eventos = $this->eventosDeAvance();
        $this->avanzar($tarea, $intento, null, ['evidencia' => UploadedFile::fake()->image('foto.jpg')])
            ->assertRedirect()->assertSessionHasErrorsIn('avance'.$tarea->id, 'estado');
        $this->assertStringContainsString($motivo, (string) session('errors')->getBag('avance'.$tarea->id)->first('estado'));
        $this->assertSame($antes, $tarea->fresh()->getAttributes());
        $this->assertSame($eventos, $this->eventosDeAvance());
        $this->assertSame([], Storage::disk('privado')->allFiles());
    }

    public function test_orden_en_borrador_o_planificada_no_permite_ejecutar(): void
    {
        $tarea = $this->tarea($this->actividad);
        $this->assertSame(EstadoOperacion::Borrador, $this->orden->fresh()->estado);
        $this->assertBloqueada($tarea, 'todavía no está en ejecución');
        $this->orden->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        $this->assertBloqueada($tarea, 'todavía no está en ejecución');
        $this->autorizar();
        // Aprobada pero sin iniciar: sigue sin poder ejecutarse.
        $this->assertBloqueada($tarea, 'todavía no está en ejecución');
    }

    public function test_pendiente_aprobada_desactualizada_y_reautorizada(): void
    {
        $tarea = $this->tarea($this->actividad);
        $this->orden->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        $this->solicitar();
        $this->enEjecucion();
        $this->assertSame(EstadoAutorizacion::Pendiente, $this->estadoAutorizacion());
        $this->assertBloqueada($tarea, 'pendiente de decisión');

        $this->decidir('aprobada');
        $this->avanzar($tarea, EstadoTareaTrabajo::EnProgreso)->assertSessionHasNoErrors();
        $this->assertSame([EstadoTareaTrabajo::EnProgreso, 'Avance de campo.'], [$tarea->fresh()->estado, $tarea->fresh()->comentario]);
        $this->assertSame(1, DB::table('eventos_mantenimiento')->where('accion', 'tarea.en_progreso')->count());

        // Un cambio del alcance (M5) deja la autorización desactualizada: se conserva lo registrado y se bloquea lo nuevo.
        $this->actividad->forceFill(['nombre' => 'Tendido de cableado y canalización'])->save();
        $this->assertSame(EstadoAutorizacion::Desactualizada, $this->estadoAutorizacion());
        $this->assertBloqueada($tarea, 'perdió vigencia', EstadoTareaTrabajo::Completada);
        $this->assertSame([EstadoTareaTrabajo::EnProgreso, 'Avance de campo.'], [$tarea->fresh()->estado, $tarea->fresh()->comentario]);

        $this->autorizar();
        $this->avanzar($tarea, EstadoTareaTrabajo::Completada)->assertSessionHasNoErrors();
        $this->assertSame(EstadoTareaTrabajo::Completada, $tarea->fresh()->estado);
    }

    public function test_autorizacion_devuelta_o_rechazada_bloquea(): void
    {
        $tarea = $this->tarea($this->actividad);
        $this->orden->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        $this->solicitar();
        $this->decidir('devuelta', 'Falta detallar las pruebas.');
        $this->enEjecucion();
        $this->assertSame(EstadoAutorizacion::Devuelta, $this->estadoAutorizacion());
        $this->assertBloqueada($tarea, 'fue devuelta');

        $this->solicitar();
        $this->decidir('rechazada', 'El alcance no se justifica.');
        $this->assertSame(EstadoAutorizacion::Rechazada, $this->estadoAutorizacion());
        $this->assertBloqueada($tarea, 'fue rechazada');
    }

    public function test_orden_iniciada_sin_solicitudes_sin_control_no_exime(): void
    {
        $tarea = $this->tarea($this->actividad);
        $this->enEjecucion();
        $this->assertSame(EstadoAutorizacion::SinControl, $this->estadoAutorizacion());
        $this->assertBloqueada($tarea, 'no tiene una autorización técnica registrada');
        // AutorizacionOrden conserva su comportamiento: M5 sigue admitiendo continuar esa orden.
        $this->assertNull(app(AutorizacionOrden::class)->impedimentoParaContinuar($this->orden->fresh()));
    }

    public function test_tarea_sin_actividad_o_vinculada_a_otra_orden_no_ejecuta(): void
    {
        $this->iniciarAutorizada();
        $tarea = $this->tarea();
        $this->assertBloqueada($tarea, 'necesita vincularse a una actividad');

        // El vínculo con otra orden se rechaza al guardar (etapa 2) y, si existiera, tampoco habilita la ejecución.
        $otro = $this->nuevoProyecto('Iluminación exterior');
        $ajena = $this->actividadEn($otro->operacion, EstadoActividad::EnEjecucion);
        $this->actingAs($this->supervisor)->put(route('tareas-trabajo.update', $tarea), ['descripcion' => $tarea->descripcion,
            'fecha_prevista' => '2026-03-15', 'actividad_id' => $ajena->id])->assertSessionHasErrors('actividad_id');
        $tarea->forceFill(['actividad_id' => $ajena->id])->save();
        $this->assertBloqueada($tarea, 'necesita vincularse a una actividad');
    }

    public function test_estado_de_la_actividad_vinculada(): void
    {
        $pendiente = $this->actividadEn($this->orden, EstadoActividad::Pendiente);
        $this->iniciarAutorizada();
        $tarea = $this->tarea($pendiente);
        $this->assertBloqueada($tarea, 'todavía no está en ejecución. Debe iniciarse');

        $enCurso = $this->tarea($this->actividad, ['descripcion' => 'Pruebas de continuidad']);
        $this->avanzar($enCurso, EstadoTareaTrabajo::EnProgreso)->assertSessionHasNoErrors();

        // M5 concluye o cancela la actividad después de vincular: el vínculo y el historial se conservan, la ejecución no.
        foreach ([[EstadoActividad::Completada, 'completada'], [EstadoActividad::Cancelada, 'cancelada']] as [$estado, $texto]) {
            $this->actividad->forceFill(['estado' => $estado])->save();
            $this->autorizarSiCambio();
            $this->assertBloqueada($enCurso, 'ya no permite registrar avances ('.$texto.')');
            $this->assertSame([$this->actividad->id, EstadoTareaTrabajo::EnProgreso], [(int) $enCurso->fresh()->actividad_id, $enCurso->fresh()->estado]);
        }
    }

    private function autorizarSiCambio(): void
    {
        if ($this->estadoAutorizacion() !== EstadoAutorizacion::Aprobada) {
            $this->autorizar();
        }
    }

    public function test_orden_y_proyecto_terminales_o_en_revision_bloquean(): void
    {
        $this->iniciarAutorizada();
        $tarea = $this->tarea($this->actividad);
        $this->orden->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        $this->assertBloqueada($tarea, 'está en revisión');
        // El estado del proyecto es el de su orden central: finalizar o cancelar el proyecto es finalizar o cancelar la orden.
        foreach ([[EstadoOperacion::Finalizada, 'finalizado'], [EstadoOperacion::Cancelada, 'cancelado']] as [$estado, $texto]) {
            $this->orden->forceFill(['estado' => $estado])->save();
            // La policy ya niega la acción en órdenes terminales (etapa 1): 403, sin cambios.
            $this->avanzar($tarea, EstadoTareaTrabajo::EnProgreso)->assertForbidden();
            $this->actingAs($this->supervisor)->get(route('tareas-trabajo.show', $tarea))->assertOk()
                ->assertSee('El proyecto está '.$texto)->assertDontSee('data-abrir-modal="avance-'.$tarea->id.'"', false);
            $this->assertSame(EstadoTareaTrabajo::Pendiente, $tarea->fresh()->estado);
        }
    }

    public function test_tarea_completada_no_se_reabre(): void
    {
        $this->iniciarAutorizada();
        $tarea = $this->tarea($this->actividad);
        $this->avanzar($tarea, EstadoTareaTrabajo::Completada)->assertSessionHasNoErrors();
        $this->avanzar($tarea, EstadoTareaTrabajo::EnProgreso)->assertForbidden();
        $this->assertSame(EstadoTareaTrabajo::Completada, $tarea->fresh()->estado);
    }

    public function test_permisos_otra_area_auditor_y_administrador(): void
    {
        $this->iniciarAutorizada();
        $tarea = $this->tarea($this->actividad);
        foreach ([$this->operadorAjeno, $this->auditor, $this->admin] as $actor) {
            $this->avanzar($tarea, EstadoTareaTrabajo::EnProgreso, $actor)->assertForbidden();
        }
        $this->actingAs($this->operadorAjeno)->get(route('tareas-trabajo.show', $tarea))->assertForbidden();
        // El Auditor consulta sin acciones de ejecución ni motivos de autorización.
        $this->actingAs($this->auditor)->get(route('tareas-trabajo.show', $tarea))->assertOk()
            ->assertDontSee('data-abrir-modal="avance-'.$tarea->id.'"', false)->assertDontSee('data-ejecucion-bloqueada', false);
        $this->assertSame(EstadoTareaTrabajo::Pendiente, $tarea->fresh()->estado);
        $this->avanzar($tarea, EstadoTareaTrabajo::EnProgreso, $this->supervisor)->assertSessionHasNoErrors();
    }

    public function test_cambio_concurrente_dentro_de_la_transaccion_no_registra_ejecucion(): void
    {
        $this->iniciarAutorizada();
        $tarea = $this->tarea($this->actividad);
        // Tras la comprobación previa y el guardado del archivo, otra sesión cancela la actividad justo cuando el avance
        // bloquea la orden: la comprobación sobre las filas bloqueadas debe rechazarlo y eliminar el archivo nuevo.
        $hecho = false;
        DB::listen(function (QueryExecuted $consulta) use (&$hecho): void {
            if (! $hecho && DB::transactionLevel() > 1 && str_contains($consulta->sql, 'from "operaciones"')) {
                $hecho = true;
                DB::table('actividades')->where('id', $this->actividad->id)->update(['estado' => EstadoActividad::Cancelada->value]);
            }
        });
        // Cancelar la actividad la saca del alcance autorizado: la comprobación sobre las filas bloqueadas ve la autorización
        // desactualizada (y, con ella vigente, la actividad cancelada); en ningún caso registra el avance.
        $this->assertBloqueada($tarea, 'perdió vigencia');
        // (La cancelación simulada corre dentro de la misma transacción de prueba y se revierte con ella.)
        $this->assertTrue($hecho);
    }

    public function test_tarea_historica_sin_vinculo_conserva_su_historial_y_no_continua(): void
    {
        $this->iniciarAutorizada();
        $tarea = $this->tarea();
        Storage::disk('privado')->put('tareas-trabajo/anterior.pdf', 'PDF');
        $tarea->forceFill(['estado' => EstadoTareaTrabajo::EnProgreso, 'comentario' => 'Avance anterior a la etapa 3.',
            'evidencia_ruta' => 'tareas-trabajo/anterior.pdf', 'evidencia_nombre' => 'anterior.pdf'])->save();
        $antes = $tarea->fresh()->getAttributes();

        $this->avanzar($tarea, EstadoTareaTrabajo::Completada)->assertSessionHasErrorsIn('avance'.$tarea->id, 'estado');
        $this->assertSame($antes, $tarea->fresh()->getAttributes());
        $this->assertSame(['tareas-trabajo/anterior.pdf'], Storage::disk('privado')->allFiles());
        $this->actingAs($this->supervisor)->get(route('obra-proyecto.show', $this->proyecto))->assertOk()
            ->assertSee('Avance anterior a la etapa 3.')->assertSee('Requiere vinculación a una actividad')
            ->assertSee('Esta tarea necesita vincularse a una actividad')->assertDontSee('data-abrir-modal="avance-'.$tarea->id.'"', false);
        // Una tarea en progreso no se desvincula; sí se vincula a una actividad vigente y entonces continúa.
        $this->actingAs($this->supervisor)->put(route('tareas-trabajo.update', $tarea), ['descripcion' => $tarea->descripcion,
            'fecha_prevista' => '2026-03-15', 'actividad_id' => $this->actividad->id])->assertSessionHasNoErrors();
        $this->assertSame(EstadoAutorizacion::Aprobada, $this->estadoAutorizacion());
        $this->actingAs($this->supervisor)->put(route('tareas-trabajo.update', $tarea), ['descripcion' => $tarea->descripcion,
            'fecha_prevista' => '2026-03-15', 'actividad_id' => ''])->assertSessionHasErrors('actividad_id');
        $this->assertSame($this->actividad->id, (int) $tarea->fresh()->actividad_id);
        $this->avanzar($tarea, EstadoTareaTrabajo::Completada)->assertSessionHasNoErrors();
        $this->assertSame('tareas-trabajo/anterior.pdf', $tarea->fresh()->evidencia_ruta);
    }

    public function test_tareas_de_mantenimiento_conservan_su_funcionamiento(): void
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $this->activo->id, 'tipo' => 'preventivo',
            'nombre' => 'Preventivo PLT-1', 'periodicidad' => 'mensual', 'fecha_programada' => '2026-03-02'])->assertSessionHasNoErrors();
        $mantenimiento = Mantenimiento::query()->latest('id')->firstOrFail();
        $this->actingAs($this->supervisor)->patch(route('mantenimientos.estado', $mantenimiento), ['estado' => 'aprobado'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $mantenimiento->id,
            'descripcion' => 'Revisar tablero', 'responsable_id' => $this->operador->id, 'fecha_prevista' => '2026-03-05'])->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->latest('id')->firstOrFail();

        $this->avanzar($tarea, EstadoTareaTrabajo::Completada, null, ['evidencia' => UploadedFile::fake()->image('a.jpg')])->assertSessionHasNoErrors();
        $primera = $tarea->fresh()->evidencia_ruta;
        // Reapertura y reemplazo de evidencia: comportamiento anterior de mantenimientos (R15).
        $this->avanzar($tarea, EstadoTareaTrabajo::EnProgreso, null, ['evidencia' => UploadedFile::fake()->image('b.jpg')])->assertSessionHasNoErrors();
        $this->assertSame(EstadoTareaTrabajo::EnProgreso, $tarea->fresh()->estado);
        $this->assertNotSame($primera, $tarea->fresh()->evidencia_ruta);
        $this->actingAs($this->operador)->get(route('tareas-trabajo.index'))->assertOk()
            ->assertSee('data-abrir-modal="avance-'.$tarea->id.'"', false)->assertDontSee('data-ejecucion-bloqueada', false);
    }

    public function test_cambio_de_fechas_de_la_actividad_bloquea_hasta_corregir_la_planificacion(): void
    {
        $this->iniciarAutorizada();
        $tarea = $this->tarea($this->actividad);
        // M5 reprograma la actividad: la tarea queda fuera del nuevo período; se reautoriza el alcance nuevo.
        $this->actividad->forceFill(['fecha_inicio' => '2026-04-01', 'fecha_limite' => '2026-04-30'])->save();
        $this->autorizar();
        $this->assertBloqueada($tarea, 'quedó fuera del período de la actividad vinculada');
        $this->assertSame($this->actividad->id, (int) $tarea->fresh()->actividad_id);
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.show', $tarea))->assertOk()->assertSee('Corrige la planificación');

        $this->actingAs($this->supervisor)->put(route('tareas-trabajo.update', $tarea), ['descripcion' => $tarea->descripcion,
            'fecha_prevista' => '2026-04-10'])->assertSessionHasNoErrors();
        $this->avanzar($tarea, EstadoTareaTrabajo::EnProgreso)->assertSessionHasNoErrors();
    }

    public function test_la_interfaz_muestra_el_motivo_y_la_ruta_directa_tambien_rechaza(): void
    {
        $tarea = $this->tarea($this->actividad);
        $this->orden->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        $this->solicitar();
        $this->enEjecucion();
        foreach ([route('tareas-trabajo.index'), route('tareas-trabajo.show', $tarea)] as $url) {
            $pagina = $this->actingAs($this->operador)->get($url.(str_contains($url, '?') ? '&' : '?').'avance='.$tarea->id)->assertOk();
            $pagina->assertSee('data-ejecucion-bloqueada', false)->assertSee('pendiente de decisión')
                ->assertDontSee('data-abrir-modal="avance-'.$tarea->id.'"', false)->assertDontSee('id="avance-'.$tarea->id.'"', false)
                ->assertDontSee('huella')->assertDontSee('App\\', false);
        }
        // Sin interfaz, la ruta directa sigue rechazando, también para el supervisor que gestiona el proyecto.
        $this->actingAs($this->supervisor)->from(route('obra-proyecto.show', $this->proyecto))
            ->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'completada'])->assertSessionHasErrorsIn('avance'.$tarea->id, 'estado');
        $this->assertSame(EstadoTareaTrabajo::Pendiente, $tarea->fresh()->estado);

        $this->decidir('aprobada');
        $this->actingAs($this->operador)->get(route('tareas-trabajo.index'))->assertOk()
            ->assertSee('data-abrir-modal="avance-'.$tarea->id.'"', false)->assertDontSee('data-ejecucion-bloqueada', false);
    }

    public function test_consultar_y_vincular_no_invalidan_la_autorizacion_vigente(): void
    {
        $this->iniciarAutorizada();
        $otraActividad = $this->actividadEn($this->orden, EstadoActividad::EnEjecucion, ['nombre' => 'Pruebas de aislamiento']);
        $this->autorizar();
        $servicio = app(AutorizacionOrden::class);
        $huella = $servicio->huellaActual($this->orden->fresh());
        $solicitudes = SolicitudAutorizacion::query()->count();

        $tarea = $this->tarea($this->actividad);
        $sinVinculo = $this->tarea(null, ['descripcion' => 'Señalizar zona']);
        $this->actingAs($this->supervisor)->put(route('tareas-trabajo.update', $sinVinculo), ['descripcion' => 'Señalizar zona',
            'fecha_prevista' => '2026-03-15', 'actividad_id' => $otraActividad->id])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->put(route('tareas-trabajo.update', $tarea), ['descripcion' => $tarea->descripcion,
            'fecha_prevista' => '2026-03-15', 'actividad_id' => $otraActividad->id])->assertSessionHasNoErrors();
        foreach ([route('tareas-trabajo.index'), route('tareas-trabajo.show', $tarea), route('obra-proyecto.show', $this->proyecto),
            route('operaciones.show', $this->orden)] as $url) {
            $this->actingAs($this->supervisor)->get($url)->assertOk();
        }
        $this->avanzar($tarea, EstadoTareaTrabajo::EnProgreso)->assertSessionHasNoErrors();

        $this->assertSame($huella, $servicio->huellaActual($this->orden->fresh()));
        $this->assertSame(EstadoAutorizacion::Aprobada, $this->estadoAutorizacion());
        $this->assertSame($solicitudes, SolicitudAutorizacion::query()->count());
    }

    public function test_los_listados_evaluan_la_autorizacion_una_vez_por_orden(): void
    {
        $this->iniciarAutorizada();
        $this->tarea($this->actividad);
        $contar = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->supervisor)->get($url)->assertOk();
            $n = collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/from "(solicitudes_autorizacion|actividades)"/', $q['query']))->count();
            DB::disableQueryLog();

            return $n;
        };
        $urls = [route('obra-proyecto.show', $this->proyecto), route('tareas-trabajo.index', ['alcance' => 'todas'])];
        $antes = array_map($contar, $urls);
        foreach (range(1, 4) as $i) {
            $this->tarea($i % 2 ? $this->actividad : null, ['descripcion' => 'Tarea extra '.$i]);
        }
        $this->assertSame($antes, array_map($contar, $urls));
    }
}
