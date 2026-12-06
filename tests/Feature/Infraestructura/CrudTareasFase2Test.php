<?php

namespace Tests\Feature\Infraestructura;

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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Fase 2 (CRUD de Tareas): «Nueva tarea» desde Tareas (mantenimiento o proyecto, nunca ambos ni ninguno), ficha,
 * edición, búsqueda y filtros, y alcance por rol y área. Las demás acciones (avance, reasignar, eliminar, restaurar) ya
 * existían y se reutilizan en la ficha. SQLite :memory:.
 */
class CrudTareasFase2Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $auditor;

    private User $ajeno;

    private User $operadorAjeno;

    private Proceso $elec;

    private Activo $activo;

    private Activo $activoAjeno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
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
        $this->auditor = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->supervisor, $this->operador, $this->auditor] as $u) {
            $this->elec->usuarios()->attach($u, ['activo' => true]);
        }
        $this->ajeno = User::factory()->rol('supervisor')->create(['name' => 'Supervisor ajeno', 'area_id' => $otra->id]);
        $otra->supervisores()->attach($this->ajeno->id);
        $this->operadorAjeno = User::factory()->rol('operador')->create(['name' => 'Operador ajeno', 'area_id' => $otra->id]);
        foreach ([$this->ajeno, $this->operadorAjeno] as $u) {
            $hidro->usuarios()->attach($u, ['activo' => true]);
        }
        $this->activo = $this->activo($this->elec, $tipo, ['codigo' => 'PLT-1', 'infraestructura_id' => $this->infra($area, 'INF-A')->id]);
        $this->activoAjeno = $this->activo($hidro, $tipo, ['codigo' => 'BMB-1', 'infraestructura_id' => $this->infra($otra, 'INF-B')->id]);
    }

    private function infra(Area $area, string $codigo): InfraestructuraCritica
    {
        $infra = new InfraestructuraCritica;
        $infra->forceFill(['codigo' => $codigo, 'nombre' => 'Planta '.$codigo, 'area_id' => $area->id, 'criticidad' => 'alta', 'estado' => 'operativa',
            'creado_por_id' => $this->admin->id])->save();

        return $infra;
    }

    private function mantenimiento(User $supervisor, Activo $activo): Mantenimiento
    {
        $this->actingAs($supervisor)->post(route('mantenimientos.store'), ['activo_id' => $activo->id, 'tipo' => 'preventivo',
            'nombre' => 'Preventivo '.$activo->codigo, 'periodicidad' => 'mensual', 'fecha_programada' => '2026-03-02'])->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
    }

    private function proyecto(): Proyecto
    {
        $this->actingAs($this->supervisor)->post(route('proyectos.store'), [
            'nombre' => 'Ampliación de red', 'objetivo' => 'Ampliar la red eléctrica del edificio.', 'alcance' => 'Tendido y pruebas.',
            'modalidad' => 'interna', 'proceso_id' => $this->elec->id, 'subarea_id' => '', 'activo_id' => '', 'supervisor_id' => $this->supervisor->id,
            'coordinador_id' => '', 'prioridad' => 'media', 'fecha_inicio' => '2026-03-10', 'fecha_limite' => '2026-05-30', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        return Proyecto::query()->latest('id')->firstOrFail();
    }

    private function nueva(User $actor, array $datos)
    {
        return $this->actingAs($actor)->post(route('tareas-trabajo.store'), $datos + [
            'descripcion' => 'Revisar aislamiento', 'responsable_id' => $this->operador->id, 'fecha_prevista' => '2026-03-05',
        ]);
    }

    public function test_boton_nueva_tarea_solo_para_quien_gestiona_un_trabajo(): void
    {
        // Regla B-30 sin la habilitación temporal del Administrador para la revisión del asesor.
        config(['revision.administrador_gestiona_tareas' => false]);
        $this->mantenimiento($this->supervisor, $this->activo);
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.index'))->assertOk()->assertSee('data-nueva-tarea', false)->assertSee('Nueva tarea');
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.create'))->assertOk()
            ->assertSee('¿A qué pertenece la tarea?')->assertSee('Preventivo PLT-1')->assertSee('Pedro Operador');
        foreach ([$this->operador, $this->auditor, $this->admin] as $actor) {
            $this->actingAs($actor)->get(route('tareas-trabajo.index'))->assertOk()->assertDontSee('data-nueva-tarea', false);
            $this->actingAs($actor)->get(route('tareas-trabajo.create'))->assertForbidden();
        }
        // Supervisor de otra área: no ve el mantenimiento ajeno en el formulario.
        $this->mantenimiento($this->ajeno, $this->activoAjeno);
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.create'))->assertOk()->assertDontSee('Preventivo BMB-1');
    }

    public function test_administrador_en_revision_gestiona_tareas_desde_la_interfaz(): void
    {
        config(['revision.administrador_gestiona_tareas' => true]);
        $m = $this->mantenimiento($this->supervisor, $this->activo);
        $proyecto = $this->proyecto();
        $this->actingAs($this->admin)->get(route('tareas-trabajo.index'))->assertOk()->assertSee('data-nueva-tarea', false);
        $this->actingAs($this->admin)->get(route('tareas-trabajo.create'))->assertOk()
            ->assertSee('Preventivo PLT-1')->assertSee('value="'.$proyecto->id.'"', false)->assertSee('Pedro Operador');
        $this->nueva($this->admin, ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $m->id])->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->sole();
        $this->assertSame($this->admin->id, (int) $tarea->creado_por_id);
        // El listado ofrece Ver, Editar y Eliminar en la fila; «Eliminar» abre el modal de la ficha.
        $this->actingAs($this->admin)->get(route('tareas-trabajo.index', ['vista' => 'todas']))->assertOk()
            ->assertSee(route('tareas-trabajo.edit', $tarea))->assertSee(route('tareas-trabajo.show', ['tarea' => $tarea, 'eliminar' => $tarea->id]));
        $this->actingAs($this->admin)->get(route('tareas-trabajo.show', ['tarea' => $tarea, 'eliminar' => $tarea->id]))->assertOk()
            ->assertSee('id="eliminar-tarea-'.$tarea->id.'" aria-labelledby="eliminar-tarea-'.$tarea->id.'-titulo"  data-abrir-al-cargar', false);
        $this->actingAs($this->admin)->put(route('tareas-trabajo.update', $tarea), ['descripcion' => 'Revisar aislamiento (asesor)', 'fecha_prevista' => '2026-03-06'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->delete(route('tareas-trabajo.destroy', $tarea), ['motivo' => 'Prueba del asesor', 'confirmacion' => '1'])->assertSessionHasNoErrors();
        $this->assertSoftDeleted($tarea);
        $this->actingAs($this->admin)->patch(route('tareas-trabajo.restore', $tarea))->assertSessionHasNoErrors();
        $this->assertSame('Revisar aislamiento (asesor)', $tarea->fresh()->descripcion);
        $proyecto->operacion->forceFill(['estado' => 'cancelada'])->saveQuietly();
        $this->actingAs($this->admin)->get(route('tareas-trabajo.create'))->assertOk()->assertDontSee('Ampliación de red');
        $this->nueva($this->admin, ['pertenece_a' => 'proyecto', 'proyecto_id' => $proyecto->id])->assertSessionHasErrors('proyecto_id');
        $this->assertSame(1, TareaTrabajo::query()->count());
        // Los demás roles conservan su alcance: el Operador y el Auditor siguen sin alta.
        foreach ([$this->operador, $this->auditor] as $actor) {
            $this->actingAs($actor)->get(route('tareas-trabajo.create'))->assertForbidden();
        }
        // Un Administrador desactivado no gestiona nada.
        $this->admin->forceFill(['activo' => false])->save();
        $this->assertFalse($this->admin->fresh()->can('gestionar', $tarea->fresh()));
    }

    public function test_crea_tarea_en_un_mantenimiento_y_la_ficha_muestra_todo(): void
    {
        $m = $this->mantenimiento($this->supervisor, $this->activo);
        $respuesta = $this->nueva($this->supervisor, ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $m->id, 'proyecto_id' => '999']);
        $tarea = TareaTrabajo::query()->sole();
        $respuesta->assertRedirect(route('tareas-trabajo.show', $tarea));
        // El identificador del otro tipo se descarta: nunca pertenece a ambos.
        $this->assertSame([$m->id, null, $this->operador->id, EstadoTareaTrabajo::Pendiente], [(int) $tarea->mantenimiento_id, $tarea->proyecto_id, (int) $tarea->responsable_id, $tarea->estado]);
        $this->assertSame(1, DB::table('eventos_mantenimiento')->where('accion', 'tarea.creada')->where('tarea_trabajo_id', $tarea->id)->count());
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.show', $tarea))->assertOk()
            ->assertSee('Revisar aislamiento')->assertSee($m->codigo)->assertSee('Pedro Operador')
            ->assertSee('data-abrir-modal="avance-'.$tarea->id.'"', false)->assertSee('data-abrir-modal="reasignar-'.$tarea->id.'"', false)
            ->assertSee('data-abrir-modal="eliminar-tarea-'.$tarea->id.'"', false)->assertSee(route('tareas-trabajo.edit', $tarea));
    }

    public function test_crea_tarea_en_un_proyecto(): void
    {
        $proyecto = $this->proyecto();
        // El formulario debe ofrecer el proyecto gestionable (antes la consulta de opciones omitía el área de la orden).
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.create'))->assertOk()
            ->assertSee('value="'.$proyecto->id.'"', false)->assertDontSee('No tienes proyectos que gestionar.');
        $this->nueva($this->supervisor, ['pertenece_a' => 'proyecto', 'proyecto_id' => $proyecto->id])->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->sole();
        $this->assertSame([null, $proyecto->id], [$tarea->mantenimiento_id, (int) $tarea->proyecto_id]);
    }

    public function test_formulario_combina_opciones_autorizadas_y_excluye_proyectos_ajenos_o_cancelados(): void
    {
        $this->mantenimiento($this->supervisor, $this->activo);
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.create'))->assertOk()
            ->assertSee('Preventivo PLT-1')->assertDontSee('Ampliación de red');

        $proyecto = $this->proyecto();
        $this->actingAs($this->ajeno)->post(route('proyectos.store'), [
            'nombre' => 'Proyecto ajeno', 'objetivo' => 'Construir infraestructura hidráulica.', 'alcance' => 'Obra y pruebas.',
            'modalidad' => 'interna', 'proceso_id' => $this->activoAjeno->proceso_id, 'subarea_id' => '', 'activo_id' => '',
            'supervisor_id' => $this->ajeno->id, 'coordinador_id' => '', 'prioridad' => 'media',
            'fecha_inicio' => '2026-03-10', 'fecha_limite' => '2026-05-30', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.create'))->assertOk()
            ->assertSee('Preventivo PLT-1')->assertSee('Ampliación de red')->assertDontSee('Proyecto ajeno');

        $proyecto->operacion->forceFill(['estado' => 'cancelada'])->saveQuietly();
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.create'))->assertOk()
            ->assertSee('Preventivo PLT-1')->assertDontSee('Ampliación de red')->assertDontSee('Proyecto ajeno');
    }

    public function test_validaciones_y_contenedores_ajenos_o_cerrados(): void
    {
        $m = $this->mantenimiento($this->supervisor, $this->activo);
        $ajeno = $this->mantenimiento($this->ajeno, $this->activoAjeno);
        $this->nueva($this->supervisor, [])->assertSessionHasErrors(['pertenece_a' => 'Indica si la tarea pertenece a un mantenimiento o a un proyecto.']);
        $this->nueva($this->supervisor, ['pertenece_a' => 'mantenimiento'])->assertSessionHasErrors(['mantenimiento_id']);
        $this->nueva($this->supervisor, ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $m->id, 'descripcion' => '  '])->assertSessionHasErrors(['descripcion']);
        $this->nueva($this->supervisor, ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $m->id, 'fecha_prevista' => '05/03/2026'])->assertSessionHasErrors(['fecha_prevista']);
        // Mantenimiento de otra área: no se revela, se trata como selección no válida.
        $this->nueva($this->supervisor, ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $ajeno->id])
            ->assertSessionHasErrors(['mantenimiento_id' => 'Selecciona un mantenimiento abierto que gestiones.']);
        // Responsable sin acceso al proceso del activo.
        $this->nueva($this->supervisor, ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $m->id, 'responsable_id' => $this->operadorAjeno->id])
            ->assertSessionHasErrors(['responsable_id']);
        // El Operador no crea tareas aunque conozca el ID.
        $this->nueva($this->operador, ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $m->id])->assertSessionHasErrors(['mantenimiento_id']);
        // Mantenimiento cerrado: no admite tareas nuevas.
        $m->forceFill(['estado' => 'finalizado'])->save();
        $this->nueva($this->supervisor, ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $m->id])->assertSessionHasErrors(['mantenimiento_id']);
        $this->assertSame(0, TareaTrabajo::query()->count());
    }

    public function test_editar_nombre_y_fecha_con_restricciones_de_estado(): void
    {
        config(['revision.administrador_gestiona_tareas' => false]);
        $m = $this->mantenimiento($this->supervisor, $this->activo);
        $this->nueva($this->supervisor, ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $m->id]);
        $tarea = TareaTrabajo::query()->sole();
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.edit', $tarea))->assertOk()->assertSee('Editar tarea');
        $this->actingAs($this->supervisor)->put(route('tareas-trabajo.update', $tarea), ['descripcion' => 'Revisar y limpiar aislamiento', 'fecha_prevista' => '2026-03-09'])
            ->assertRedirect(route('tareas-trabajo.show', $tarea));
        $this->assertSame(['Revisar y limpiar aislamiento', '2026-03-09'], [$tarea->fresh()->descripcion, $tarea->fresh()->fecha_prevista->format('Y-m-d')]);
        $this->assertSame(1, DB::table('eventos_mantenimiento')->where('accion', 'tarea.actualizada')->count());
        // No se cambia el contenedor ni el responsable desde la edición.
        $this->actingAs($this->supervisor)->put(route('tareas-trabajo.update', $tarea), ['descripcion' => 'X otra', 'fecha_prevista' => '2026-03-09', 'responsable_id' => $this->supervisor->id])
            ->assertSessionHasErrors('responsable_id');
        // Operador responsable, Auditor y supervisor ajeno no editan.
        foreach ([$this->operador, $this->auditor, $this->ajeno, $this->admin] as $actor) {
            $this->actingAs($actor)->put(route('tareas-trabajo.update', $tarea), ['descripcion' => 'Intento', 'fecha_prevista' => '2026-03-09'])->assertForbidden();
        }
        // Completada: conserva lo registrado (el avance exige el mantenimiento aprobado).
        $this->actingAs($this->operador)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'completada', 'comentario' => 'Hecho'])->assertSessionHasErrorsIn('avance'.$tarea->id, 'estado');
        $this->actingAs($this->supervisor)->patch(route('mantenimientos.estado', $tarea->mantenimiento_id), ['estado' => 'aprobado'])->assertSessionHasNoErrors();
        $this->actingAs($this->operador)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'completada', 'comentario' => 'Hecho'])->assertSessionHasNoErrors();
        $this->assertSame('en_ejecucion', $tarea->fresh()->mantenimiento->estado->value);
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.edit', $tarea))->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.show', $tarea))->assertOk()->assertDontSee(route('tareas-trabajo.edit', $tarea));
    }

    public function test_ficha_por_url_respeta_el_alcance_y_muestra_eliminadas_para_restaurar(): void
    {
        $m = $this->mantenimiento($this->supervisor, $this->activo);
        $this->nueva($this->supervisor, ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $m->id]);
        $tarea = TareaTrabajo::query()->sole();
        $this->actingAs($this->operador)->get(route('tareas-trabajo.show', $tarea))->assertOk()->assertSee('data-abrir-modal="avance-'.$tarea->id.'"', false)
            ->assertDontSee('data-abrir-modal="reasignar-'.$tarea->id.'"', false);
        $this->actingAs($this->ajeno)->get(route('tareas-trabajo.show', $tarea))->assertForbidden();
        $this->actingAs($this->operadorAjeno)->get(route('tareas-trabajo.show', $tarea))->assertForbidden();
        $this->actingAs($this->supervisor)->delete(route('tareas-trabajo.destroy', $tarea), ['motivo' => 'Duplicada por error', 'confirmacion' => '1'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.show', $tarea))->assertOk()->assertSee('Duplicada por error')->assertSee('Restaurar');
        $this->actingAs($this->supervisor)->patch(route('tareas-trabajo.restore', $tarea))->assertSessionHasNoErrors();
        $this->assertFalse($tarea->fresh()->trashed());
    }

    public function test_busqueda_y_filtros_del_listado(): void
    {
        $m = $this->mantenimiento($this->supervisor, $this->activo);
        $proyecto = $this->proyecto();
        $this->nueva($this->supervisor, ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $m->id, 'descripcion' => 'Cambiar fusibles']);
        $this->nueva($this->supervisor, ['pertenece_a' => 'proyecto', 'proyecto_id' => $proyecto->id, 'descripcion' => 'Tender cableado']);
        $listar = fn (array $q) => $this->actingAs($this->supervisor)->get(route('tareas-trabajo.index', $q + ['alcance' => 'todas']))->assertOk();
        $listar(['buscar' => 'fusibles'])->assertSee('Cambiar fusibles')->assertDontSee('Tender cableado');
        $listar(['pertenece_a' => 'proyecto'])->assertSee('Tender cableado')->assertDontSee('Cambiar fusibles');
        $listar(['responsable_id' => $this->supervisor->id])->assertDontSee('Cambiar fusibles')->assertDontSee('Tender cableado');
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.index', ['pertenece_a' => 'otro']))->assertSessionHasErrors('pertenece_a');
    }
}
