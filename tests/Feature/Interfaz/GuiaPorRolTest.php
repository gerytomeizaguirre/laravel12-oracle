<?php

namespace Tests\Feature\Interfaz;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Guía de uso por rol: abre primero la sección del rol de quien la consulta, con sus flujogramas. */
class GuiaPorRolTest extends TestCase
{
    use RefreshDatabase;

    public function test_cada_rol_ve_su_seccion_abierta_con_flujogramas(): void
    {
        $this->withoutVite();
        $cuentas = [
            'administrador' => User::factory()->administrador()->create(),
            'supervisor' => User::factory()->rol('supervisor')->create(),
            'operador' => User::factory()->rol('operador')->create(),
        ];
        foreach ($cuentas as $rol => $usuario) {
            $html = $this->actingAs($usuario)->get(route('guia'))->assertOk()
                ->assertSee('data-guia-roles', false)->assertSee('data-flujograma', false)->getContent();
            $this->assertMatchesRegularExpression('/id="rol-'.$rol.'"[^>]*open/', $html, $rol);
            $this->assertSame(3, substr_count($html, 'data-guia-rol='), $rol);
        }
        $this->actingAs($cuentas['operador'])->get(route('guia'))->assertSee('Falla y mantenimiento correctivo')->assertSee('Mi jornada');
        $this->actingAs($cuentas['administrador'])->get(route('guia'))->assertSee('Presupuesto anual')->assertDontSee('Supervisor financiero')->assertDontSee('Auditor');
    }
}
