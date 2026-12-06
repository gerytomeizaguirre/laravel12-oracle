<?php

namespace Tests\Feature\Infraestructura;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\TestCase;

/** Observación del asesor: cada módulo describe en su página principal para qué sirve y qué se hace en él. */
class ObservacionesAsesorTest extends TestCase
{
    use ContextoActividades, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->prepararContexto();
    }

    public function test_cada_modulo_describe_para_que_sirve_en_su_pagina_principal(): void
    {
        $vista = file_get_contents(resource_path('views/components/ayuda-modulo.blade.php'));
        preg_match_all("/^        '([a-z.-]+)' => \\[/m", $vista, $m);
        $this->assertGreaterThanOrEqual(25, count($m[1]));
        foreach ($m[1] as $ruta) {
            $this->assertTrue(Route::has($ruta), "La descripción usa una ruta inexistente: {$ruta}");
        }

        $this->actingAs($this->laura)->get(route('operaciones.index'))->assertOk()
            ->assertSee('data-ayuda-modulo="operaciones.index"', false)->assertSee('¿Para qué sirve «Órdenes de trabajo»?');
        $this->actingAs($this->admin)->get(route('mantenimientos.index'))->assertOk()
            ->assertSee('Un mantenimiento no depende de una orden de trabajo');
        // Las páginas internas no repiten la descripción.
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()->assertDontSee('data-ayuda-modulo', false);
    }
}
