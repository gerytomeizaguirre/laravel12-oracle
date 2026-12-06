<?php

namespace Tests\Feature\Infraestructura;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Observación del asesor: cada módulo describe en su página principal para qué sirve y qué se hace en él. */
class ObservacionesAsesorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_cada_modulo_describe_para_que_sirve_en_su_pagina_principal(): void
    {
        $vista = file_get_contents(resource_path('views/components/ayuda-modulo.blade.php'));
        preg_match_all("/^        '([a-z.-]+)' => \\[/m", $vista, $m);
        $this->assertGreaterThanOrEqual(15, count($m[1]));
        foreach ($m[1] as $ruta) {
            $this->assertTrue(Route::has($ruta), "La descripción usa una ruta inexistente: {$ruta}");
        }

        $admin = User::factory()->administrador()->create();
        $this->actingAs($admin)->get(route('mantenimientos.index'))->assertOk()
            ->assertSee('data-ayuda-modulo="mantenimientos.index"', false);
        // Las páginas internas no repiten la descripción.
        $this->actingAs($admin)->get(route('usuarios.create'))->assertOk()->assertDontSee('data-ayuda-modulo', false);
    }
}
