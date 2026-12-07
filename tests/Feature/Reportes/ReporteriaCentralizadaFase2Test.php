<?php

namespace Tests\Feature\Reportes;

use App\Models\User;
use App\Support\Reportes\CatalogoReportes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Fase 2: Inicio → Reportes agrupa los reportes existentes por categoría, con formatos y sin ofrecer lo no autorizado. */
class ReporteriaCentralizadaFase2Test extends TestCase
{
    use RefreshDatabase;

    public function test_catalogo_por_categorias_con_formatos(): void
    {
        $this->withoutVite();
        $admin = User::factory()->administrador()->create();
        $this->actingAs($admin)->get(route('reportes.index'))->assertOk()
            ->assertSee('data-catalogo-reportes', false)->assertSee('Operación y mantenimiento')->assertSee('Tickets e incidencias')
            ->assertSee('Excel .xlsx')->assertSee('PDF')->assertSee('data-enlace-matriz', false)->assertSee('data-reportes-pendientes', false)
            ->assertSee('Reportes aún no disponibles');
    }

    public function test_cada_rol_solo_ve_los_reportes_autorizados(): void
    {
        $this->withoutVite();
        foreach (['operador', 'administrador', 'supervisor'] as $rol) {
            $usuario = User::factory()->rol($rol)->create();
            $respuesta = $this->actingAs($usuario)->get(route('reportes.index'));
            if ($respuesta->status() === 403) {
                continue;
            }
            $respuesta->assertOk();
            $disponibles = app(CatalogoReportes::class)->disponiblesPara($usuario);
            foreach (['operaciones', 'actividades', 'mantenimiento', 'tickets', 'proyectos', 'reservas', 'economico'] as $clave) {
                array_key_exists($clave, $disponibles)
                    ? $respuesta->assertSee('data-reporte="'.$clave.'"', false)
                    : $respuesta->assertDontSee('data-reporte="'.$clave.'"', false);
            }
        }
    }
}
