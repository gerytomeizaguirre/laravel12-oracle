<?php

namespace Tests\Feature\Recursos;

use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Feature\Actividades\ContextoActividades;

/**
 * Escenario de M4 (Mantenimiento con Laura y Pedro; Logística con Diego y Marta) más recursos.
 * El reloj se fija el 30/11/2026 a las 10:00 locales (16:00 UTC); la operación cubre diciembre.
 */
trait ContextoRecursos
{
    use ContextoActividades;

    protected Recurso $taladro;

    protected Recurso $andamios;

    protected Recurso $ajeno;

    protected Operacion $otraOperacion;

    protected function prepararRecursos(EstadoOperacion $estado = EstadoOperacion::EnEjecucion): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 16:00:00', 'UTC'));
        $this->prepararContexto($estado);
        $this->taladro = Recurso::factory()->en($this->area)->create(['codigo' => 'EQ-00001', 'nombre' => 'Taladro percutor']);
        $this->andamios = Recurso::factory()->en($this->area)->porCantidad(10, 'cuerpos')->create(['codigo' => 'IN-00002', 'nombre' => 'Andamio modular']);
        $this->ajeno = Recurso::factory()->en($this->otraArea)->create(['codigo' => 'VE-00003', 'nombre' => 'Camión grúa']);
        $this->otraOperacion = Operacion::factory()->en($this->otraArea, $this->otroSupervisor)->estado(EstadoOperacion::EnEjecucion)
            ->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
    }

    /** Datos del formulario de reserva (hora local). */
    protected function datosReserva(array $cambios = []): array
    {
        return $cambios + [
            'operacion_id' => $this->operacion->id,
            'cantidad' => 1,
            'inicio' => '2026-12-02T08:00',
            'fin' => '2026-12-02T12:00',
            'token_envio' => (string) Str::uuid(),
        ];
    }

    /** M9.3: formulario de entrega (receptor autorizado: la supervisora de la orden) con token nuevo. */
    protected function datosEntrega(array $cambios = []): array
    {
        return $cambios + ['receptor_id' => $this->laura->id, 'token_envio' => (string) Str::uuid()];
    }

    /** Reserva insertada directamente (hora local convertida a UTC). */
    protected function reserva(Recurso $recurso, string $inicioLocal, string $finLocal, array $atributos = []): Reserva
    {
        $utc = fn (string $local) => CarbonImmutable::parse($local, Operacion::ZONA)->utc();

        return Reserva::factory()->para($recurso, $this->operacion)
            ->create($atributos + ['inicio' => $utc($inicioLocal), 'fin' => $utc($finLocal), 'creado_por_id' => $this->laura->id]);
    }

    protected function actividadDe(EstadoActividad $estado = EstadoActividad::Pendiente, array $atributos = []): Actividad
    {
        return $this->actividad($estado, $atributos);
    }
}
