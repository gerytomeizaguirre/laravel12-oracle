<?php

namespace Tests\Feature\Areas;

use App\Models\Area;
use App\Models\User;
use App\Queries\Areas\HistorialAuditoriaArea;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class UsuariosYAreasTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create(['codigo' => 'AREA-MNT', 'nombre' => 'Mantenimiento']);
    }

    private function editar(User $usuario, array $cambios): TestResponse
    {
        return $this->actingAs($this->admin)->put(route('usuarios.update', $usuario), $cambios + [
            'name' => $usuario->name, 'email' => $usuario->email, 'rol' => $usuario->rol,
            'activo' => $usuario->activo ? '1' : '0', 'area_id' => $usuario->area_id,
        ]);
    }

    // ---- Área principal en el formulario de usuarios ----

    public function test_el_formulario_de_usuarios_ofrece_areas_activas(): void
    {
        $this->actingAs($this->admin)->get(route('usuarios.create'))->assertOk()
            ->assertSee('Área principal')->assertSee('AREA-MNT · Mantenimiento');
    }

    public function test_operador_requiere_area_y_otros_roles_pueden_no_tenerla(): void
    {
        $base = ['name' => 'Nuevo', 'activo' => '1'];
        $this->actingAs($this->admin)->post(route('usuarios.store'), $base + ['email' => 'op@example.test', 'rol' => 'operador'])
            ->assertSessionHasErrors('area_id');
        $this->assertStringContainsString('obligatoria para el rol Operador', session('errors')->first('area_id'));

        foreach (['administrador', 'supervisor', 'auditor'] as $rol) {
            $this->post(route('usuarios.store'), $base + ['email' => "$rol@example.test", 'rol' => $rol])->assertSessionHasNoErrors();
            $this->assertNull(User::where('email', "$rol@example.test")->value('area_id'));
        }
    }

    public function test_asigna_y_cambia_el_area_principal_con_auditoria(): void
    {
        $otra = Area::factory()->create(['codigo' => 'AREA-LOG']);
        $usuario = User::factory()->create(['area_id' => $this->area->id]);

        $this->editar($usuario, ['area_id' => $otra->id])->assertSessionHasNoErrors();
        $this->assertSame($otra->id, $usuario->fresh()->area_id);

        $evento = DB::table('eventos_auditoria')->where('accion', 'usuario.actualizado')->sole();
        $this->assertSame(['area_id'], json_decode($evento->campos, true));
        $this->assertSame(['area_id' => ['antes' => $this->area->id, 'despues' => $otra->id]], json_decode($evento->valores, true));

        $this->get(route('usuarios.show', $usuario))->assertSee('AREA-LOG')->assertSee('Campos: área principal');
        $this->get(route('usuarios.index', ['area' => $otra->id]))->assertSee($usuario->name);
        $this->get(route('usuarios.index', ['area' => $this->area->id]))->assertDontSee($usuario->name);
        $this->get(route('usuarios.index', ['area' => 999999]))->assertSessionHasErrors('area');
    }

    public function test_conserva_el_area_inactiva_actual_de_una_cuenta_inactiva(): void
    {
        $usuario = User::factory()->inactivo()->create(['area_id' => $this->area->id]);
        $this->area->forceFill(['activo' => false])->save();

        $this->actingAs($this->admin)->get(route('usuarios.edit', $usuario))->assertSee('AREA-MNT · Mantenimiento (inactiva)');
        $this->editar($usuario, ['cargo' => 'Técnico'])->assertSessionHasNoErrors();
        $this->assertSame('Técnico', $usuario->fresh()->cargo);

        // Pero no puede activarse mientras su área siga inactiva, ni por edición ni por acción directa.
        $this->editar($usuario, ['activo' => '1'])->assertSessionHasErrors('activo');
        $this->patch(route('usuarios.activar', $usuario))->assertSessionHasErrors('estado');
        $this->assertFalse($usuario->fresh()->activo);

        // Ni otra cuenta puede ser trasladada a esa área.
        $otro = User::factory()->create(['area_id' => Area::factory()->create()->id]);
        $this->editar($otro, ['area_id' => $this->area->id])->assertSessionHasErrors('area_id');
    }

    public function test_el_perfil_muestra_el_area_y_no_permite_cambiarla(): void
    {
        $usuario = User::factory()->create(['area_id' => $this->area->id]);
        $otra = Area::factory()->create();
        $this->actingAs($usuario)->get(route('perfil.edit'))->assertSee('AREA-MNT · Mantenimiento');
        $this->patch(route('perfil.update'), ['name' => $usuario->name, 'email' => $usuario->email, 'area_id' => $otra->id])
            ->assertSessionHasErrors('area_id');
        $this->assertSame($this->area->id, $usuario->fresh()->area_id);
    }

    // ---- Supervisores y responsables ----

    public function test_detalle_de_supervisor_muestra_areas_a_cargo(): void
    {
        $supervisor = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach($supervisor->id);
        $this->actingAs($this->admin)->get(route('usuarios.show', $supervisor))->assertOk()
            ->assertSee('Áreas a cargo')->assertSee('AREA-MNT · Mantenimiento');
    }

    public function test_responsable_de_area_activa_no_pierde_rol_ni_se_desactiva(): void
    {
        $supervisor = User::factory()->rol('supervisor')->create();
        $this->area->forceFill(['responsable_id' => $supervisor->id])->save();
        $this->area->supervisores()->attach($supervisor->id);

        $this->editar($supervisor, ['rol' => 'operador', 'area_id' => $this->area->id])->assertSessionHasErrors('rol');
        $this->assertStringContainsString('AREA-MNT', session('errors')->first('rol'));
        $this->editar($supervisor, ['activo' => '0'])->assertSessionHasErrors('activo');
        $this->patch(route('usuarios.desactivar', $supervisor))->assertSessionHasErrors('estado');

        $supervisor->refresh();
        $this->assertSame(['supervisor', true], [$supervisor->rol, $supervisor->activo]);
        $this->assertSame(1, $this->area->supervisores()->count());
    }

    public function test_supervisor_que_deja_de_serlo_pierde_sus_supervisiones_con_auditoria(): void
    {
        $supervisor = User::factory()->rol('supervisor')->create();
        $responsable = User::factory()->rol('supervisor')->create();
        $this->area->forceFill(['responsable_id' => $responsable->id])->save();
        $this->area->supervisores()->attach([$supervisor->id, $responsable->id]);

        $this->actingAs($this->admin)->patch(route('usuarios.desactivar', $supervisor))
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame([$responsable->id], $this->area->supervisores()->pluck('users.id')->all());

        $evento = DB::table('eventos_auditoria')->where('accion', 'area.supervisor_retirado')->sole();
        $this->assertSame(['area', $this->area->id, $supervisor->id, $this->admin->id], [$evento->entidad_tipo, $evento->entidad_id, $evento->user_id, $evento->actor_id]);
        $this->actingAs($this->admin)->get(route('usuarios.show', $supervisor))->assertSee('Retirado de la supervisión de un área');
        $this->assertStringContainsString('Supervisor retirado por cambio de rol o estado', collect(app(HistorialAuditoriaArea::class)->recientes($this->area))->map(fn ($e) => trim($e->etiqueta.' '.$e->detalle.' Por '.$e->actor))->implode(' | '));

        // Al reactivarlo no recupera supervisiones automáticamente.
        $this->patch(route('usuarios.activar', $supervisor))->assertSessionHasNoErrors();
        $this->assertSame(0, $supervisor->areasSupervisadas()->count());
    }

    public function test_responsable_de_area_inactiva_puede_cambiar_de_rol_y_el_area_queda_sin_responsable(): void
    {
        $supervisor = User::factory()->rol('supervisor')->create();
        $this->area->forceFill(['responsable_id' => $supervisor->id, 'activo' => false])->save();
        $this->area->supervisores()->attach($supervisor->id);

        $this->editar($supervisor, ['rol' => 'auditor'])->assertSessionHasNoErrors();
        $this->assertNull($this->area->fresh()->responsable_id);
        $this->assertSame(0, $this->area->supervisores()->count());
        $this->assertSame(['antes' => $supervisor->id, 'despues' => null],
            json_decode(DB::table('eventos_auditoria')->where('accion', 'area.supervisor_retirado')->sole()->valores, true)['responsable_id']);
    }

    public function test_un_supervisor_retirado_pierde_el_alcance_sobre_el_area(): void
    {
        $supervisor = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach($supervisor->id);
        $this->actingAs($supervisor)->get(route('areas.show', $this->area))->assertOk();

        $this->editar($supervisor, ['rol' => 'auditor'])->assertSessionHasNoErrors();
        $this->editar($supervisor->fresh(), ['rol' => 'supervisor'])->assertSessionHasNoErrors();
        $this->actingAs($supervisor->fresh())->get(route('areas.show', $this->area))->assertForbidden();
    }

    public function test_una_cuenta_inactiva_no_puede_ser_asignada_como_supervisor(): void
    {
        $inactivo = User::factory()->rol('supervisor')->inactivo()->create(['name' => 'Supervisor Inactivo']);
        $this->actingAs($this->admin)->get(route('areas.edit', $this->area))->assertDontSee('Supervisor Inactivo');
        $this->put(route('areas.update', $this->area), ['nombre' => 'X', 'supervisores' => [$inactivo->id]])->assertSessionHasErrors('supervisores.0');
    }
}
