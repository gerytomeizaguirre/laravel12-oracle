<?php

namespace Tests\Feature\Operaciones;

use App\Enums\EstadoOperacion;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Reglas de M3 sobre M1/M2: no dejar operaciones activas sin área activa ni supervisor habilitado. */
class IntegridadAreasOperacionesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Area $area;

    private User $laura;

    private User $diego;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create(['codigo' => 'AREA-MNT']);
        $this->laura = User::factory()->rol('supervisor')->create();
        $this->diego = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach([$this->laura->id, $this->diego->id]);
    }

    private function editarUsuario(User $usuario, array $cambios): TestResponse
    {
        return $this->actingAs($this->admin)->put(route('usuarios.update', $usuario), $cambios + [
            'name' => $usuario->name, 'email' => $usuario->email, 'rol' => $usuario->rol,
            'activo' => $usuario->activo ? '1' : '0', 'area_id' => $usuario->area_id,
        ]);
    }

    public function test_no_se_desactiva_un_area_con_operaciones_no_terminales(): void
    {
        $operacion = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnRevision)->create();
        Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Finalizada)->create();

        $this->actingAs($this->admin)->patch(route('areas.desactivar', $this->area))->assertSessionHasErrors('estado');
        $this->assertStringContainsString('1 operación(es) sin finalizar ni cancelar', session('errors')->first('estado'));
        $this->assertTrue($this->area->fresh()->activo);

        $operacion->forceFill(['estado' => EstadoOperacion::Cancelada])->save();
        $this->patch(route('areas.desactivar', $this->area), ['motivo' => 'Reorganización administrativa aprobada.'])->assertSessionHasNoErrors();
        $this->assertFalse($this->area->fresh()->activo);
        // La historia se conserva y sigue consultable.
        $this->get(route('operaciones.show', $operacion))->assertOk()->assertSee('inactiva');
    }

    public function test_no_se_retira_del_area_a_quien_supervisa_operaciones_activas(): void
    {
        $operacion = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)->create();

        $this->actingAs($this->admin)->put(route('areas.update', $this->area), ['nombre' => $this->area->nombre, 'supervisores' => [$this->diego->id]])
            ->assertSessionHasErrors('supervisores');
        $this->assertStringContainsString($operacion->codigo, session('errors')->first('supervisores'));
        $this->assertSame(2, $this->area->supervisores()->count());

        // Tras reasignar la operación, el retiro procede.
        $operacion->forceFill(['supervisor_id' => $this->diego->id])->save();
        $this->put(route('areas.update', $this->area), ['nombre' => $this->area->nombre, 'supervisores' => [$this->diego->id]])->assertSessionHasNoErrors();
        $this->assertSame([$this->diego->id], $this->area->supervisores()->pluck('users.id')->all());
    }

    public function test_supervisor_con_operaciones_activas_no_cambia_de_rol_ni_se_desactiva(): void
    {
        $operacion = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnEjecucion)->create();

        $this->editarUsuario($this->laura, ['rol' => 'auditor'])->assertSessionHasErrors('rol');
        $this->assertStringContainsString($operacion->codigo, session('errors')->first('rol'));
        $this->patch(route('usuarios.desactivar', $this->laura))->assertSessionHasErrors('estado');
        $this->assertSame(['supervisor', true], [$this->laura->fresh()->rol, $this->laura->fresh()->activo]);

        // Con sus operaciones terminadas, el cambio procede y conserva la historia.
        $operacion->forceFill(['estado' => EstadoOperacion::Finalizada])->save();
        $this->patch(route('usuarios.desactivar', $this->laura))->assertSessionHasNoErrors();
        $this->assertFalse($this->laura->fresh()->activo);
        $this->assertSame($this->laura->id, $operacion->fresh()->supervisor_id);
    }

    public function test_un_supervisor_inactivo_no_puede_asignarse_a_operaciones(): void
    {
        $this->diego->forceFill(['activo' => false])->save();
        $operacion = Operacion::factory()->en($this->area, $this->laura)->create();
        $this->actingAs($this->admin)->get(route('operaciones.edit', $operacion))->assertDontSee($this->diego->name);
        $this->put(route('operaciones.update', $operacion), [
            'nombre' => $operacion->nombre, 'objetivo' => $operacion->objetivo, 'supervisor_id' => $this->diego->id, 'prioridad' => 'media',
            'fecha_inicio' => $operacion->fecha_inicio->format('Y-m-d'), 'fecha_limite' => $operacion->fecha_limite->format('Y-m-d'),
        ])->assertSessionHasErrors('supervisor_id');
    }
}
