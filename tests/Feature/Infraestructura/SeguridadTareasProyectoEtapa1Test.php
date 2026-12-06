<?php

namespace Tests\Feature\Infraestructura;

use App\Actions\Mantenimientos\GestionTareasTrabajo;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoTareaTrabajo;
use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Models\TareaTrabajo;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Etapa 1 de docs/RELACION_PROYECTOS_ORDENES_TAREAS.md (correcciones de seguridad de tareas de proyecto):
 * reasignación con acceso al proceso, sin ejecución con la orden central finalizada o cancelada, sin reapertura
 * ordinaria de completadas y protección provisional de evidencias. Las tareas de mantenimiento no cambian.
 * La autorización técnica (etapa 3) se satisface con ContextoEjecucionProyecto; su control se prueba aparte. SQLite :memory:.
 */
class SeguridadTareasProyectoEtapa1Test extends TestCase
{
    use ContextoActivos, ContextoEjecucionProyecto, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $operador2;

    private User $auditor;

    private User $operadorAjeno;

    private Proceso $elec;

    private Activo $activo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        config(['revision.administrador_gestiona_tareas' => false]);
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create(['nombre' => 'Área A']);
        $otra = Area::factory()->create(['nombre' => 'Área B']);
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $area->id]);
        $hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $otra->id]);
        $tipo = $this->tipo([$this->elec, $hidro]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['name' => 'Laura Supervisora', 'area_id' => $area->id]);
        $area->supervisores()->attach($this->supervisor->id);
        $this->operador = User::factory()->rol('operador')->create(['name' => 'Pedro Operador', 'area_id' => $area->id]);
        $this->operador2 = User::factory()->rol('operador')->create(['name' => 'Marta Operadora', 'area_id' => $area->id]);
        $this->auditor = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->supervisor, $this->operador, $this->operador2, $this->auditor] as $u) {
            $this->elec->usuarios()->attach($u, ['activo' => true]);
        }
        $this->operadorAjeno = User::factory()->rol('operador')->create(['name' => 'Operador ajeno', 'area_id' => $otra->id]);
        $hidro->usuarios()->attach($this->operadorAjeno, ['activo' => true]);
        $infra = new InfraestructuraCritica;
        $infra->forceFill(['codigo' => 'INF-A', 'nombre' => 'Planta A', 'area_id' => $area->id, 'criticidad' => 'alta', 'estado' => 'operativa',
            'creado_por_id' => $this->admin->id])->save();
        $this->activo = $this->activo($this->elec, $tipo, ['codigo' => 'PLT-1', 'infraestructura_id' => $infra->id]);
    }

    private function tareaDeProyecto(): TareaTrabajo
    {
        $this->actingAs($this->supervisor)->post(route('proyectos.store'), [
            'nombre' => 'Ampliación de red', 'objetivo' => 'Ampliar la red eléctrica del edificio.', 'alcance' => 'Tendido y pruebas.',
            'modalidad' => 'interna', 'proceso_id' => $this->elec->id, 'subarea_id' => '', 'activo_id' => '', 'supervisor_id' => $this->supervisor->id,
            'coordinador_id' => '', 'prioridad' => 'media', 'fecha_inicio' => '2026-03-10', 'fecha_limite' => '2026-05-30', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $proyecto = Proyecto::query()->latest('id')->firstOrFail();
        $tarea = $this->nuevaTarea(['pertenece_a' => 'proyecto', 'proyecto_id' => $proyecto->id]);
        // Etapa 3: la ejecución exige actividad vinculada en ejecución y autorización vigente de la orden central.
        $tarea->forceFill(['actividad_id' => $this->prepararEjecucion($proyecto, $this->operador)->id])->save();

        return $tarea;
    }

    private function tareaDeMantenimiento(): TareaTrabajo
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $this->activo->id, 'tipo' => 'preventivo',
            'nombre' => 'Preventivo PLT-1', 'periodicidad' => 'mensual', 'fecha_programada' => '2026-03-02'])->assertSessionHasNoErrors();

        return $this->nuevaTarea(['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => Mantenimiento::query()->latest('id')->value('id')]);
    }

    private function nuevaTarea(array $datos): TareaTrabajo
    {
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), $datos + [
            'descripcion' => 'Revisar aislamiento', 'responsable_id' => $this->operador->id, 'fecha_prevista' => '2026-03-05',
        ])->assertSessionHasNoErrors();

        return TareaTrabajo::query()->latest('id')->firstOrFail();
    }

    private function avanzar(User $actor, TareaTrabajo $tarea, array $datos): TestResponse
    {
        return $this->actingAs($actor)->from(route('tareas-trabajo.show', $tarea))->patch(route('tareas-trabajo.avance', $tarea), $datos);
    }

    private function reasignar(TareaTrabajo $tarea, int $responsableId): TestResponse
    {
        return $this->actingAs($this->supervisor)->from(route('tareas-trabajo.show', $tarea))
            ->patch(route('tareas-trabajo.responsable', $tarea), ['responsable_id' => $responsableId]);
    }

    private function eventos(string $accion): int
    {
        return DB::table('eventos_mantenimiento')->where('accion', $accion)->count();
    }

    private function cerrarOrden(TareaTrabajo $tarea, EstadoOperacion $estado): void
    {
        $tarea->proyecto->operacion->forceFill(['estado' => $estado])->save();
    }

    public function test_reasignar_tarea_de_proyecto_exige_operador_o_supervisor_activo_con_el_proceso(): void
    {
        $tarea = $this->tareaDeProyecto();
        $inactivo = User::factory()->rol('operador')->create(['activo' => false]);
        $this->elec->usuarios()->attach($inactivo, ['activo' => true]);
        $revocado = User::factory()->rol('operador')->create();
        $this->elec->usuarios()->attach($revocado, ['activo' => false]);

        foreach ([$this->operadorAjeno->id, $this->auditor->id, $inactivo->id, $revocado->id, 999999] as $id) {
            $this->reasignar($tarea, $id)->assertRedirect(route('tareas-trabajo.show', $tarea))
                ->assertSessionHasErrorsIn('reasignar'.$tarea->id, 'responsable_id');
            $this->assertStringNotContainsString('Operador ajeno', (string) session('errors')->getBag('reasignar'.$tarea->id)->first('responsable_id'));
        }
        $this->assertSame($this->operador->id, (int) $tarea->fresh()->responsable_id);
        $this->assertSame(0, $this->eventos('tarea.reasignada'));
    }

    public function test_reasignar_tarea_de_proyecto_a_un_responsable_valido(): void
    {
        $tarea = $this->tareaDeProyecto();
        $this->reasignar($tarea, $this->operador2->id)->assertSessionHasNoErrors();
        $this->assertSame($this->operador2->id, (int) $tarea->fresh()->responsable_id);
        $this->assertSame(1, $this->eventos('tarea.reasignada'));
    }

    public function test_alta_en_proyecto_aplica_la_misma_regla_de_responsable(): void
    {
        $proyectoId = $this->tareaDeProyecto()->proyecto_id;
        foreach ([$this->operadorAjeno, $this->auditor] as $responsable) {
            $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['pertenece_a' => 'proyecto', 'proyecto_id' => $proyectoId,
                'descripcion' => 'Otra tarea', 'responsable_id' => $responsable->id, 'fecha_prevista' => '2026-03-05'])->assertSessionHasErrors('responsable_id');
        }
        $this->assertSame(1, TareaTrabajo::query()->count());
    }

    public function test_orden_finalizada_o_cancelada_no_admite_avance_y_conserva_la_consulta(): void
    {
        foreach ([[EstadoOperacion::Finalizada, 'finalizado'], [EstadoOperacion::Cancelada, 'cancelado']] as [$estado, $texto]) {
            $tarea = $this->tareaDeProyecto();
            $this->avanzar($this->operador, $tarea, ['estado' => 'en_progreso', 'comentario' => 'Inicio'])->assertSessionHasNoErrors();
            $this->cerrarOrden($tarea, $estado);
            $antes = $tarea->fresh()->only(['estado', 'comentario', 'updated_at']);

            foreach ([$this->operador, $this->supervisor] as $actor) {
                $this->avanzar($actor, $tarea, ['estado' => 'completada', 'comentario' => 'Cierre tardío'])->assertForbidden();
            }
            $this->assertEquals($antes, $tarea->fresh()->only(['estado', 'comentario', 'updated_at']));
            $this->actingAs($this->operador)->get(route('tareas-trabajo.show', $tarea))->assertOk()
                ->assertSee("El proyecto está {$texto}: sus tareas solo pueden consultarse.")->assertDontSee('Registrar avance</button>', false);
            $this->actingAs($this->supervisor)->get(route('tareas-trabajo.show', $tarea))->assertOk();
        }
        $this->assertSame(0, $this->eventos('tarea.completada'));
    }

    /** Si la orden se cierra entre la carga del formulario y el envío, la comprobación sobre filas bloqueadas lo rechaza. */
    public function test_la_accion_vuelve_a_comprobar_la_orden_dentro_de_la_transaccion(): void
    {
        $tarea = $this->tareaDeProyecto();
        $cargada = TareaTrabajo::query()->with('proyecto.operacion')->findOrFail($tarea->id);
        $this->cerrarOrden($tarea, EstadoOperacion::Cancelada);
        // La relación cargada antes del cierre aún dice «borrador»: la policy no basta y la acción lo detecta.
        $this->expectException(ValidationException::class);
        try {
            app(GestionTareasTrabajo::class)->avanzar($this->operador, $cargada, 'completada', null, null);
        } finally {
            $this->assertSame(EstadoTareaTrabajo::Pendiente, $tarea->fresh()->estado);
        }
    }

    public function test_tarea_completada_no_se_reabre_ni_se_vuelve_a_completar_por_avance(): void
    {
        $tarea = $this->tareaDeProyecto();
        $this->avanzar($this->operador, $tarea, ['estado' => 'completada', 'comentario' => 'Hecho'])->assertSessionHasNoErrors();
        $completada = $tarea->fresh();
        $this->travel(2)->hours();

        foreach (['pendiente', 'en_progreso', 'completada'] as $estado) {
            foreach ([$this->operador, $this->supervisor] as $actor) {
                $this->avanzar($actor, $tarea, ['estado' => $estado, 'comentario' => 'Corrección'])->assertForbidden();
            }
        }
        $despues = $tarea->fresh();
        $this->assertSame(EstadoTareaTrabajo::Completada, $despues->estado);
        $this->assertTrue($completada->completada_at->equalTo($despues->completada_at));
        $this->assertSame(['Hecho', $this->operador->id], [$despues->comentario, (int) $despues->responsable_id]);
        $this->assertSame(1, $this->eventos('tarea.completada'));
        $this->assertSame(0, $this->eventos('tarea.pendiente') + $this->eventos('tarea.en_progreso'));
        $this->actingAs($this->operador)->get(route('tareas-trabajo.show', $tarea))->assertOk()
            ->assertSee('La tarea está completada: no se puede reabrir ni modificar desde aquí.');
    }

    public function test_tarea_completada_no_admite_evidencia_nueva_y_conserva_la_existente(): void
    {
        $tarea = $this->tareaDeProyecto();
        $this->avanzar($this->operador, $tarea, ['estado' => 'completada', 'evidencia' => UploadedFile::fake()->image('acta.png')])->assertSessionHasNoErrors();
        $ruta = $tarea->fresh()->evidencia_ruta;
        $this->assertNotNull($ruta);

        $this->avanzar($this->operador, $tarea, ['estado' => 'completada', 'evidencia' => UploadedFile::fake()->image('otra.png')])->assertForbidden();
        $this->assertSame([$ruta, 'acta.png'], [$tarea->fresh()->evidencia_ruta, $tarea->fresh()->evidencia_nombre]);
        $this->assertSame([$ruta], Storage::disk('privado')->allFiles());
    }

    public function test_tarea_abierta_admite_la_primera_evidencia_y_rechaza_el_reemplazo_sin_archivos_huerfanos(): void
    {
        $tarea = $this->tareaDeProyecto();
        $this->avanzar($this->operador, $tarea, ['estado' => 'en_progreso', 'evidencia' => UploadedFile::fake()->image('inicio.png')])->assertSessionHasNoErrors();
        $original = $tarea->fresh();
        $this->assertSame('inicio.png', $original->evidencia_nombre);
        Storage::disk('privado')->assertExists($original->evidencia_ruta);

        $this->avanzar($this->operador, $tarea, ['estado' => 'completada', 'comentario' => 'Reemplazo', 'evidencia' => UploadedFile::fake()->image('nueva.png')])
            ->assertRedirect(route('tareas-trabajo.show', $tarea))->assertSessionHasErrorsIn('avance'.$tarea->id, 'evidencia');
        $this->assertStringContainsString('historial de evidencias', (string) session('errors')->getBag('avance'.$tarea->id)->first('evidencia'));

        $despues = $tarea->fresh();
        $this->assertSame([EstadoTareaTrabajo::EnProgreso, null, $original->evidencia_ruta, 'inicio.png'],
            [$despues->estado, $despues->comentario, $despues->evidencia_ruta, $despues->evidencia_nombre]);
        $this->assertSame([$original->evidencia_ruta], Storage::disk('privado')->allFiles());
        $this->assertSame(0, $this->eventos('tarea.completada'));
        // La ficha explica por qué no se ofrece el reemplazo; sin archivo, el avance sigue disponible.
        $this->actingAs($this->operador)->get(route('tareas-trabajo.show', $tarea))->assertOk()->assertSee(TareaTrabajo::EVIDENCIA_REGISTRADA);
        $this->avanzar($this->operador, $tarea, ['estado' => 'completada', 'comentario' => 'Terminado'])->assertSessionHasNoErrors();
        $this->assertSame($original->evidencia_ruta, $tarea->fresh()->evidencia_ruta);
    }

    public function test_tareas_de_mantenimiento_conservan_sus_reglas(): void
    {
        $tarea = $this->tareaDeMantenimiento();
        // Versión reducida: el avance exige el mantenimiento aprobado o en ejecución.
        $tarea->mantenimiento->forceFill(['estado' => 'aprobado'])->save();
        // Reasignación: regla del mantenimiento (Operador o Supervisor con el proceso del activo).
        $this->reasignar($tarea, $this->operadorAjeno->id)->assertSessionHasErrorsIn('reasignar'.$tarea->id, 'responsable_id');
        $this->reasignar($tarea, $this->operador2->id)->assertSessionHasNoErrors();
        // Avance con evidencia y sustitución de la evidencia, como antes de la etapa 1.
        $this->avanzar($this->operador2, $tarea, ['estado' => 'en_progreso', 'evidencia' => UploadedFile::fake()->image('uno.png')])->assertSessionHasNoErrors();
        $this->avanzar($this->operador2, $tarea, ['estado' => 'completada', 'evidencia' => UploadedFile::fake()->image('dos.png')])->assertSessionHasNoErrors();
        $this->assertSame([EstadoTareaTrabajo::Completada, 'dos.png'], [$tarea->fresh()->estado, $tarea->fresh()->evidencia_nombre]);
        $this->assertNull($tarea->fresh()->impedimentoEjecucionProyecto());
    }
}
