<?php

namespace Tests\Feature\Operaciones;

use App\Enums\EstadoOperacion;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AlcanceOperacionesTest extends TestCase
{
    use RefreshDatabase;

    private Area $mantenimiento;

    private Area $logistica;

    private User $laura;

    private User $diego;

    private Operacion $opMantenimiento;

    private Operacion $opLogistica;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->mantenimiento = Area::factory()->create(['codigo' => 'AREA-MNT', 'nombre' => 'Mantenimiento']);
        $this->logistica = Area::factory()->create(['codigo' => 'AREA-LOG', 'nombre' => 'Logística']);
        // Laura tiene Logística como área principal, pero solo supervisa Mantenimiento.
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $this->logistica->id]);
        $this->diego = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales']);
        $this->opMantenimiento = Operacion::factory()->en($this->mantenimiento, $this->laura)->create(['nombre' => 'Revisión de tableros']);
        $this->opLogistica = Operacion::factory()->en($this->logistica, $this->diego)->create(['nombre' => 'Inventario de almacén']);
    }

    public function test_los_cuatro_roles_ven_el_menu(): void
    {
        foreach ([User::factory()->administrador()->create(), User::factory()->rol('auditor')->create(), $this->laura, User::factory()->create(['area_id' => $this->mantenimiento->id])] as $usuario) {
            // El menú lateral exacto no enlaza la bandeja anterior de operaciones; la ruta conserva su autorización.
            $this->actingAs($usuario)->get(route('perfil.edit'))->assertOk()->assertSee(route('mantenimientos.index'), false);
            $this->get(route('operaciones.index'))->assertOk();
        }
    }

    public function test_invitado_y_cuenta_inactiva_no_acceden(): void
    {
        $this->get(route('operaciones.index'))->assertRedirect(route('login'));
        $this->get(route('operaciones.show', $this->opMantenimiento))->assertRedirect(route('login'));

        $this->laura->forceFill(['activo' => false])->save();
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->opMantenimiento))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_administrador_consulta_todas(): void
    {
        $this->actingAs(User::factory()->administrador()->create())
            ->get(route('operaciones.index'))
            ->assertOk()
            ->assertSee($this->opMantenimiento->nombre)
            ->assertSee($this->opLogistica->nombre)
            ->assertViewHas('contadores', fn (array $c) => $c['total'] === 2);

        $this->get(route('operaciones.show', $this->opLogistica))
            ->assertOk()
            ->assertSee("Historial de auditor\u{00ED}a");
    }

    public function test_auditor_sin_asignacion_no_consulta_ni_modifica(): void
    {
        $auditor = User::factory()->rol('auditor')->create();

        $this->actingAs($auditor)
            ->get(route('operaciones.index'))
            ->assertOk()
            ->assertDontSee($this->opMantenimiento->nombre)
            ->assertDontSee($this->opLogistica->nombre)
            ->assertDontSee(route('operaciones.create'), false);

        $this->get(route('operaciones.show', $this->opMantenimiento))
            ->assertForbidden();

        $this->get(route('operaciones.create'))->assertForbidden();
        $this->get(route('operaciones.edit', $this->opMantenimiento))->assertForbidden();

        $this->put(route('operaciones.update', $this->opMantenimiento), [
            'nombre' => 'X',
        ])->assertForbidden();

        $this->patch(route('operaciones.estado', $this->opMantenimiento), [
            'estado' => 'planificada',
        ])->assertForbidden();

        $this->post(route('operaciones.store'), [
            'nombre' => 'X',
        ])->assertForbidden();

        $this->assertSame(
            EstadoOperacion::Borrador,
            $this->opMantenimiento->fresh()->estado
        );
    }

    public function test_supervisor_ve_y_gestiona_solo_sus_areas_a_cargo(): void
    {
        $this->actingAs($this->laura)->get(route('operaciones.index'))
            ->assertSee('Revisión de tableros')->assertDontSee('Inventario de almacén')
            ->assertViewHas('contadores', fn (array $c) => $c['total'] === 1)
            ->assertViewHas('areas', fn ($areas) => $areas->pluck('id')->all() === [$this->mantenimiento->id]);
        $this->get(route('operaciones.show', $this->opMantenimiento))->assertOk()->assertSee('Acciones del ciclo de vida')->assertSee('Historial de auditoría');

        // Su área principal no le da acceso a operaciones que no supervisa; un ID ajeno nunca da acceso.
        $this->get(route('operaciones.show', $this->opLogistica))->assertForbidden();
        $this->get(route('operaciones.edit', $this->opLogistica))->assertForbidden();
        $this->put(route('operaciones.update', $this->opLogistica), ['nombre' => 'Hackeada'])->assertForbidden();
        $this->patch(route('operaciones.estado', $this->opLogistica), ['estado' => 'cancelada', 'motivo' => 'Intento ajeno'])->assertForbidden();
        $this->get(route('operaciones.index', ['area' => $this->logistica->id]))->assertSee('No se encontraron operaciones');
        $this->get(route('operaciones.index', ['q' => $this->opLogistica->codigo]))->assertSee('No se encontraron operaciones');
        $this->assertSame('Inventario de almacén', $this->opLogistica->fresh()->nombre);
        $this->assertSame(EstadoOperacion::Borrador, $this->opLogistica->fresh()->estado);
    }

    public function test_supervisor_conserva_consulta_de_operaciones_terminadas_que_supervisó(): void
    {
        $this->opLogistica->forceFill(['estado' => EstadoOperacion::Finalizada, 'supervisor_id' => $this->laura->id])->save();
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->opLogistica))->assertOk()
            ->assertDontSee('Editar operación')->assertDontSee('Historial de auditoría');
    }

    public function test_operador_no_ve_operaciones_hasta_tener_asignaciones(): void
    {
        $operador = User::factory()->create(['area_id' => $this->mantenimiento->id]);
        $this->actingAs($operador)->get(route('operaciones.index'))->assertOk()
            ->assertSee('No hay operaciones vinculadas a tus asignaciones')->assertDontSee('Revisión de tableros')
            ->assertDontSee(route('operaciones.create'), false);
        $this->get(route('operaciones.show', $this->opMantenimiento))->assertForbidden();
        $this->get(route('operaciones.create'))->assertForbidden();
        $this->patch(route('operaciones.estado', $this->opMantenimiento), ['estado' => 'planificada'])->assertForbidden();
    }

    public function test_supervisor_sin_areas_activas_no_puede_crear(): void
    {
        $sinAreas = User::factory()->rol('supervisor')->create();
        $this->actingAs($sinAreas)->get(route('operaciones.create'))->assertForbidden();
        $this->get(route('operaciones.index'))->assertSee('No tienes áreas activas a cargo');

        $inactiva = Area::factory()->inactiva()->create();
        $inactiva->supervisores()->attach($sinAreas->id);
        $this->actingAs($sinAreas->fresh())->get(route('operaciones.create'))->assertForbidden();
    }

    public function test_al_retirar_la_supervision_del_area_se_pierde_la_gestion(): void
    {
        $this->opMantenimiento->forceFill(['supervisor_id' => $this->diego->id])->save();
        $this->mantenimiento->supervisores()->attach($this->diego->id);
        $this->mantenimiento->supervisores()->detach($this->laura->id);
        $this->actingAs($this->laura->fresh())->get(route('operaciones.show', $this->opMantenimiento))->assertForbidden();
    }

    public function test_identificadores_invalidos_devuelven_404(): void
    {
        $this->actingAs(User::factory()->administrador()->create());
        $this->get('/operaciones/999999')->assertNotFound();
        $this->get('/operaciones/abc')->assertNotFound();
        $this->patch('/operaciones/999999/estado', ['estado' => 'planificada'])->assertNotFound();
    }
}
