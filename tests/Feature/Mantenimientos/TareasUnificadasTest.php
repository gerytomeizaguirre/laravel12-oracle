<?php

namespace Tests\Feature\Mantenimientos;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/** Ajuste del asesor: «Tareas por ejecutar», «Tareas» y «Plan de ejecución» son una sola sección con tres pestañas. */
class TareasUnificadasTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    public function test_una_sola_entrada_de_menu_y_tres_pestanas(): void
    {
        $this->withoutVite();
        $supervisor = $this->crearSupervisor();
        $infra = $this->crearInfraestructura($supervisor);
        $operador = $this->crearOperador($infra);
        $auditor = User::factory()->rol('auditor')->create();

        foreach ([$supervisor, $operador, $auditor] as $usuario) {
            foreach (['trabajo-hoy' => 'por_ejecutar', 'tareas-trabajo.index' => 'todas', 'plan-ejecucion' => 'plan'] as $ruta => $pestana) {
                $html = $this->actingAs($usuario)->get(route($ruta))->assertOk()->assertSee('data-pestanas-tareas', false)->getContent();
                preg_match('/<nav aria-label="Navegación principal".*?<\/nav>/s', $html, $nav);
                preg_match_all('/<a [^>]*>(.*?)<\/a>/s', $nav[0], $textos);
                $textos = array_map(fn (string $t) => trim(html_entity_decode(strip_tags($t))), $textos[1]);
                $this->assertContains('Tareas', $textos, $ruta);
                $this->assertNotContains('Tareas por ejecutar', $textos, $ruta);
                $this->assertNotContains('Plan de ejecución', $textos, $ruta);
                // La pestaña actual queda marcada.
                preg_match('/data-pestanas-tareas.*?<\/nav>/s', $html, $pestanas);
                $this->assertMatchesRegularExpression('/aria-current="page"[^>]*>|>\s*'.preg_quote(['por_ejecutar' => 'Por ejecutar', 'todas' => 'Todas', 'plan' => 'Plan'][$pestana], '/').'\s*<\/a>/', $pestanas[0]);
            }
        }
    }
}
