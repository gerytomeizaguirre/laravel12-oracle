<?php

namespace Tests\Feature\Actividades;

use App\Enums\EstadoActividad;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\Tarea;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AlcanceActividadesTest extends TestCase
{
    use ContextoActividades, RefreshDatabase;

    private Actividad $propia;

    private Actividad $ajena;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->prepararContexto();
        $this->propia = $this->actividad(EstadoActividad::EnEjecucion, ['nombre' => 'Actividad de Pedro']);
        $otraOperacion = Operacion::factory()->en($this->otraArea, $this->otroSupervisor)->create(['nombre' => 'Inventario de Logística']);
        $this->ajena = Actividad::factory()->en($otraOperacion, $this->otroOperador)->create(['nombre' => 'Actividad de Marta']);
    }

    public function test_administrador_consulta_todas(): void
    {
        $this->actingAs($this->admin)
            ->get(route('actividades.index'))
            ->assertOk()
            ->assertSee('Actividad de Pedro')
            ->assertSee('Actividad de Marta');

        $this->get(route('actividades.show', $this->ajena))
            ->assertOk();
    }

    public function test_supervisor_solo_ve_las_de_operaciones_de_su_alcance(): void
    {
        $this->actingAs($this->laura)->get(route('actividades.index'))->assertSee('Actividad de Pedro')->assertDontSee('Actividad de Marta');
        $this->get(route('actividades.show', $this->propia))->assertOk();
        $this->get(route('actividades.show', $this->ajena))->assertForbidden();
        $this->get(route('actividades.edit', $this->ajena))->assertForbidden();
        $this->patch(route('actividades.estado', $this->ajena), ['estado' => 'cancelada', 'motivo' => 'Intento ajeno'])->assertForbidden();
        $this->get(route('actividades.index', ['operacion' => $this->ajena->operacion_id]))->assertDontSee('Actividad de Marta');
    }

    public function test_operador_solo_ve_sus_actividades_y_las_operaciones_vinculadas(): void
    {
        $companera = Actividad::factory()->en($this->operacion)->create(['nombre' => 'Actividad de otra persona del área']);

        $this->actingAs($this->pedro)->get(route('actividades.index'))->assertOk()
            ->assertSee('Actividad de Pedro')->assertDontSee('Actividad de Marta')->assertDontSee('Actividad de otra persona del área');
        $this->get(route('actividades.show', $this->propia))->assertOk();
        $this->get(route('actividades.show', $companera))->assertForbidden();
        $this->get(route('actividades.show', $this->ajena))->assertForbidden();

        // Operaciones: solo las vinculadas a sus asignaciones; en el detalle, solo sus actividades.
        $this->get(route('operaciones.index'))->assertSee($this->operacion->codigo)->assertDontSee('Inventario de Logística');
        $this->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee('Actividad de Pedro')->assertDontSee('Actividad de otra persona del área')
            ->assertDontSee('Editar operación')->assertDontSee('Historial de auditoría');
        $this->get(route('operaciones.show', $this->ajena->operacion_id))->assertForbidden();
    }

    public function test_un_operador_del_area_sin_asignaciones_no_ve_la_operacion(): void
    {
        $sinAsignaciones = User::factory()->create(['area_id' => $this->area->id]);
        $this->actingAs($sinAsignaciones)->get(route('operaciones.show', $this->operacion))->assertForbidden();
        $this->get(route('operaciones.index'))->assertDontSee($this->operacion->codigo);
        $this->get(route('actividades.index'))->assertSee('Todavía no tienes actividades asignadas');
    }

    public function test_auditor_sin_asignacion_no_consulta_ni_modifica(): void
    {
        $tarea = Tarea::factory()->create([
            'actividad_id' => $this->propia->id,
        ]);

        $this->actingAs($this->auditor)
            ->get(route('actividades.index'))
            ->assertOk()
            ->assertDontSee('Actividad de Pedro')
            ->assertDontSee('Actividad de Marta');

        $this->get(route('actividades.show', $this->propia))
            ->assertForbidden();

        $this->get(route('actividades.create'))->assertForbidden();

        $this->patch(
            route('actividades.tareas.completar', [$this->propia, $tarea])
        )->assertForbidden();

        $this->post(
            route('actividades.notas.store', $this->propia),
            ['contenido' => 'Nota no autorizada']
        )->assertForbidden();

        $this->patch(
            route('actividades.avance', $this->propia),
            ['avance' => 50]
        )->assertForbidden();
    }

    public function test_una_tarea_de_otra_actividad_responde_404_aunque_se_conozca_su_id(): void
    {
        $tareaAjena = Tarea::factory()->create(['actividad_id' => $this->ajena->id]);
        $this->actingAs($this->pedro)->patch(route('actividades.tareas.completar', [$this->propia, $tareaAjena]))->assertNotFound();
        $this->actingAs($this->admin)->patch(route('actividades.tareas.cancelar', [$this->propia, $tareaAjena]), ['motivo' => 'Cruce de IDs'])->assertNotFound();
        $this->put(route('actividades.tareas.update', [$this->propia, $tareaAjena]), ['titulo' => 'X cambiada', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-02'])->assertNotFound();
        $this->assertSame('pendiente', $tareaAjena->fresh()->estado->value);
    }

    public function test_cuentas_inactivas_pierden_el_acceso(): void
    {
        $this->pedro->forceFill(['activo' => false])->save();
        $this->actingAs($this->pedro)->get(route('actividades.show', $this->propia))->assertRedirect(route('login'));
    }

    public function test_el_menu_muestra_actividades_a_los_cuatro_roles(): void
    {
        // Menú de la orientación de infraestructura y mantenimiento: «Tareas» sustituye a «Actividades y tareas»; el módulo
        // anterior conserva su ruta y su autorización para los cuatro roles.
        foreach ([$this->admin, $this->laura, $this->pedro, $this->auditor] as $actor) {
            $this->actingAs($actor)->get(route('perfil.edit'))->assertSee(route('tareas-trabajo.index'))->assertDontSee('Actividades y tareas');
            $this->actingAs($actor)->get(route('actividades.index'))->assertOk();
        }
    }
}
