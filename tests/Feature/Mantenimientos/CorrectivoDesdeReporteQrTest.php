<?php

namespace Tests\Feature\Mantenimientos;

use App\Enums\EstadoReportePublico;
use App\Models\ReportePublico;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/** Un reporte QR aceptado ofrece como responsables a los operadores de la infraestructura del activo y a su Supervisor. */
class CorrectivoDesdeReporteQrTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    public function test_el_supervisor_ve_sus_operadores_y_crea_el_correctivo(): void
    {
        $supervisor = $this->crearSupervisor(['name' => 'Supervisora Titular']);
        $infra = $this->crearInfraestructura($supervisor);
        $operador = $this->crearOperador($infra, ['name' => 'Operador de la Base']);
        $ajeno = $this->crearOperador($this->crearInfraestructura($this->crearSupervisor()), ['name' => 'Operador Ajeno']);
        $reporte = new ReportePublico;
        $reporte->forceFill(['activo_id' => $this->crearActivo($infra)->id, 'descripcion' => 'El equipo no enciende desde la mañana.',
            'estado' => EstadoReportePublico::Aceptado, 'huella_origen' => str_repeat('a', 64), 'codigo' => 'RPQ-000001'])->save();

        $this->actingAs($supervisor)->get(route('reportes-qr.show', $reporte))->assertOk()
            ->assertSee('Operador de la Base')->assertSee('Supervisora Titular')->assertDontSee('Operador Ajeno');

        $this->actingAs($supervisor)->post(route('reportes-qr.correctivo', $reporte), [
            'responsable_id' => $operador->id, 'fecha_programada' => now('America/Tegucigalpa')->toDateString(),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNotNull($reporte->fresh()->mantenimiento_id);
        $this->assertSame(EstadoReportePublico::EnAtencion, $reporte->fresh()->estado);
        $this->assertNotSame($ajeno->id, $reporte->fresh()->mantenimiento->responsable_id);

        // El plan de ejecución abre con una tarea pendiente en el período (antes cargaba la relación retirada «proyecto»).
        $this->actingAs($supervisor)->post(route('tareas-trabajo.store'), [
            'pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $reporte->fresh()->mantenimiento_id,
            'descripcion' => 'Revisar la fuente de poder', 'responsable_id' => $operador->id,
            'fecha_prevista' => now('America/Tegucigalpa')->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->actingAs($supervisor)->get(route('plan-ejecucion'))->assertOk()->assertSee('Revisar la fuente de poder');
    }
}
