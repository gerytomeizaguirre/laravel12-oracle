<?php

namespace Database\Factories;

use App\Enums\EstadoReserva;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Solo para pruebas: inserta la fila sin pasar por las reglas de disponibilidad.
 *
 * @extends Factory<Reserva>
 */
class ReservaFactory extends Factory
{
    protected $model = Reserva::class;

    public function definition(): array
    {
        return [
            'codigo' => 'RES-T-'.fake()->unique()->numerify('#####'),
            'recurso_id' => Recurso::factory(),
            'operacion_id' => Operacion::factory(),
            'actividad_id' => null,
            'cantidad' => 1,
            'inicio' => now()->addDay()->startOfHour(),
            'fin' => now()->addDay()->startOfHour()->addHours(4),
            'estado' => EstadoReserva::Reservada,
        ];
    }

    public function para(Recurso $recurso, Operacion $operacion): static
    {
        return $this->state(fn () => ['recurso_id' => $recurso->id, 'operacion_id' => $operacion->id]);
    }

    public function periodo(string $inicioUtc, string $finUtc): static
    {
        return $this->state(fn () => ['inicio' => $inicioUtc, 'fin' => $finUtc]);
    }

    public function estado(EstadoReserva $estado): static
    {
        return $this->state(fn () => array_filter([
            'estado' => $estado,
            'activada_at' => in_array($estado, [EstadoReserva::EnUso, EstadoReserva::Liberada], true) ? now() : null,
            'liberada_at' => $estado === EstadoReserva::Liberada ? now() : null,
            'cancelada_at' => $estado === EstadoReserva::Cancelada ? now() : null,
            'motivo_cancelacion' => $estado === EstadoReserva::Cancelada ? 'Cancelada en prueba.' : null,
        ], fn ($v) => $v !== null));
    }
}
