<?php

namespace Tests\Feature\Organizacion;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Pantalla de organización: solo el Administrador asigna Supervisores (varios por infraestructura) y operadores. */
class PantallasOrganizacionTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    public function test_el_administrador_asigna_supervisores_y_operadores(): void
    {
        $this->withoutVite();
        $admin = User::factory()->administrador()->create();
        [$laura, $carlos] = User::factory()->rol('supervisor')->count(2)->create()->all();
        $pedro = User::factory()->rol('operador')->create();
        $datos = $this->crearInfraestructura($laura, ['codigo' => 'CD-01']);
        $energia = $this->crearInfraestructura($carlos, ['codigo' => 'ELE-01']);

        foreach ([$laura, $pedro] as $otro) {
            $this->actingAs($otro)->get(route('organizacion.index'))->assertForbidden();
            $this->actingAs($otro)->patch(route('organizacion.supervisores', $datos), ['supervisores' => [$otro->id]])->assertForbidden();
        }
        $this->actingAs($admin)->get(route('organizacion.index'))->assertOk()->assertSee('data-organizacion-infraestructuras', false)
            ->assertDontSee('Sustituciones')->assertDontSee('Supervisor financiero');

        $this->actingAs($admin)->patch(route('organizacion.supervisores', $datos), ['supervisores' => [$laura->id, $carlos->id]])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$laura->id, $carlos->id], $datos->fresh()->supervisores->pluck('id')->all());
        $this->actingAs($admin)->patch(route('organizacion.infraestructuras-operador', $pedro), ['infraestructuras' => [$datos->id, $energia->id]])
            ->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$datos->id, $energia->id], $pedro->fresh()->infraestructuras->pluck('id')->all());
        $this->actingAs($admin)->get(route('infraestructuras.show', $datos))->assertOk()->assertSee($laura->name)->assertSee($carlos->name);
        $this->actingAs($admin)->get(route('usuarios.show', $pedro))->assertOk()->assertSee('CD-01')->assertSee('ELE-01');
        $this->actingAs($admin)->patch(route('organizacion.supervisores', $datos), [])->assertSessionHasNoErrors();
        $this->assertSame(0, $datos->fresh()->supervisores()->count());
    }
}
