<?php

namespace Database\Factories;

use App\Enums\EstadoOperacion;
use App\Enums\Prioridad;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Solo para pruebas. El supervisor queda asignado al área, como exige la regla de negocio.
 *
 * @extends Factory<Operacion>
 */
class OperacionFactory extends Factory
{
    protected $model = Operacion::class;

    public function definition(): array
    {
        $inicio = now(Operacion::ZONA)->startOfDay()->addDays(fake()->numberBetween(1, 20));

        return [
            'codigo' => 'OP-T-'.fake()->unique()->numerify('#####'),
            'nombre' => 'Operación '.fake()->words(3, true),
            'objetivo' => fake()->sentence(),
            'descripcion' => null,
            'area_id' => Area::factory(),
            'supervisor_id' => User::factory()->rol('supervisor'),
            'prioridad' => Prioridad::Media,
            'estado' => EstadoOperacion::Borrador,
            'fecha_inicio' => $inicio->toDateString(),
            'fecha_limite' => $inicio->addDays(10)->toDateString(),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Operacion $operacion) {
            $operacion->area->supervisores()->syncWithoutDetaching([$operacion->supervisor_id]);
        });
    }

    public function estado(EstadoOperacion $estado): static
    {
        return $this->state(fn () => ['estado' => $estado]);
    }

    public function en(Area $area, User $supervisor): static
    {
        return $this->state(fn () => ['area_id' => $area->id, 'supervisor_id' => $supervisor->id]);
    }
}
