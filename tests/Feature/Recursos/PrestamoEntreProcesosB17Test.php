<?php

namespace Tests\Feature\Recursos;

use App\Actions\Recursos\CambiarEstadoReserva;
use App\Actions\Recursos\CrearReserva;
use App\Enums\EstadoOperacion;
use App\Models\MovimientoReserva;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Reserva;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PrestamoEntreProcesosB17Test extends TestCase
{
    use ContextoRecursos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->prepararRecursos();
    }

    public function test_reserva_ordinaria_no_presta_un_recurso_entre_procesos_de_la_misma_area(): void
    {
        $origen = $this->proceso('PR-ORIGEN');
        $destino = $this->proceso('PR-DESTINO');
        $this->laura->procesos()->attach([$origen->id => ['activo' => true], $destino->id => ['activo' => true]]);
        $this->taladro->forceFill(['proceso_id' => $origen->id])->save();
        $operacion = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnEjecucion)
            ->create(['proceso_id' => $destino->id, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);

        $datos = [
            'operacion_id' => $operacion->id,
            'actividad_id' => null,
            'cantidad' => 1,
            'inicio' => CarbonImmutable::parse('2026-12-02 14:00:00', 'UTC'),
            'fin' => CarbonImmutable::parse('2026-12-02 18:00:00', 'UTC'),
        ];
        try {
            app(CrearReserva::class)->ejecutar($this->laura, $this->taladro->id, $datos);
            $this->fail('La reserva ordinaria no debe autorizar un préstamo entre procesos.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('operacion_id', $error->errors());
            $this->assertStringContainsString('aprobación independiente', $error->errors()['operacion_id'][0]);
        }
        $this->assertSame(0, Reserva::query()->count());
        $this->actingAs($this->laura)->get(route('recursos.show', $this->taladro))
            ->assertOk()->assertDontSee($operacion->codigo);

        $operacion->forceFill(['proceso_id' => $origen->id])->save();
        $reserva = app(CrearReserva::class)->ejecutar($this->laura, $this->taladro->id, $datos);
        $this->assertSame($origen->id, $reserva->operacion->proceso_id);
        $this->assertSame(1, Reserva::query()->count());
    }

    public function test_una_reserva_cruzada_heredada_sin_aprobacion_no_puede_entregarse(): void
    {
        $origen = $this->proceso('PR-ORIGEN');
        $this->taladro->forceFill(['proceso_id' => $origen->id])->save();
        // B-30: actúa la supervisora custodia con el proceso origen asignado; el rechazo es el bloqueo B-17, no el alcance.
        $this->laura->procesos()->attach($origen->id, ['activo' => true]);
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', Operacion::ZONA));

        try {
            app(CambiarEstadoReserva::class)->activar($this->laura, $reserva, $this->datosEntrega());
            $this->fail('La fila antigua no equivale a una autorización de préstamo.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('aprobación independiente', $error->errors()['estado'][0]);
        }
        $this->assertSame(0, MovimientoReserva::query()->count());
        $this->assertSame('reservada', $reserva->fresh()->estado->value);
    }

    private function proceso(string $codigo): Proceso
    {
        $proceso = new Proceso;
        $proceso->forceFill(['codigo' => $codigo, 'nombre' => $codigo, 'area_id' => $this->area->id, 'activo' => true])->save();

        return $proceso;
    }
}
