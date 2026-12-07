<?php

namespace Tests\Feature\Mantenimientos;

use App\Enums\EstadoReportePublico;
use App\Models\ReportePublico;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/** Un reporte QR aceptado ofrece como encargado a los Supervisores de la infraestructura del activo; la tarea es del operador. */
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
            ->assertSee('Supervisora Titular')->assertDontSee('Operador de la Base')->assertDontSee('Operador Ajeno');

        $this->actingAs($supervisor)->post(route('reportes-qr.correctivo', $reporte), [
            'responsable_id' => $supervisor->id, 'fecha_programada' => now('America/Tegucigalpa')->toDateString(),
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

    public function test_los_reportes_qr_aparecen_en_tickets(): void
    {
        $this->withoutVite();
        $supervisor = $this->crearSupervisor();
        $infra = $this->crearInfraestructura($supervisor);
        $operador = $this->crearOperador($infra);
        $ajeno = $this->crearSupervisor();
        $this->crearInfraestructura($ajeno);
        $activo = $this->crearActivo($infra);
        foreach ([['RPQ-000001', EstadoReportePublico::Recibido], ['RPQ-000002', EstadoReportePublico::Aceptado], ['RPQ-000003', EstadoReportePublico::Rechazado]] as [$codigo, $estado]) {
            (new ReportePublico)->forceFill(['activo_id' => $activo->id, 'descripcion' => 'La pantalla parpadea y se apaga.',
                'estado' => $estado, 'huella_origen' => str_repeat('b', 64), 'codigo' => $codigo])->save();
        }

        // Dos por atender: el recibido y el aceptado sin correctivo.
        $this->actingAs($supervisor)->get(route('tickets.index'))->assertOk()
            ->assertSee('data-pestanas-tickets', false)->assertSee('data-qr-por-atender="2"', false)->assertSee('data-aviso-qr', false);
        $this->actingAs($supervisor)->get(route('reportes-qr.index'))->assertOk()->assertSee('RPQ-000001')->assertSee('data-pestanas-tickets', false);
        // Otro Supervisor no ve los reportes de una infraestructura ajena; el operador no ve la bandeja de reportes QR.
        $this->actingAs($ajeno)->get(route('tickets.index'))->assertOk()->assertDontSee('data-aviso-qr', false);
        $this->actingAs($ajeno)->get(route('reportes-qr.index'))->assertOk()->assertDontSee('RPQ-000001');
        $this->actingAs($operador)->get(route('tickets.index'))->assertOk()->assertDontSee('data-pestanas-tickets', false);
        $this->actingAs($operador)->get(route('reportes-qr.index'))->assertForbidden();
    }
}
