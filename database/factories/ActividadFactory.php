<?php

namespace Database\Factories;

use App\Enums\EstadoActividad;
use App\Enums\Prioridad;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Solo para pruebas. El responsable es un operador activo del área de la operación y las fechas
 * coinciden con las de la operación, como exigen las reglas de negocio.
 *
 * @extends Factory<Actividad>
 */
class ActividadFactory extends Factory
{
    protected $model = Actividad::class;

    public function definition(): array
    {
        return [
            'codigo' => 'ACT-T-'.fake()->unique()->numerify('#####'),
            'operacion_id' => Operacion::factory(),
            'nombre' => 'Actividad '.fake()->words(3, true),
            'descripcion' => fake()->sentence(8),
            'responsable_id' => fn (array $a) => User::factory()->create(['area_id' => Operacion::query()->findOrFail($a['operacion_id'])->area_id])->id,
            'prioridad' => Prioridad::Media,
            'estado' => EstadoActividad::Pendiente,
            'avance_manual' => 0,
            'fecha_inicio' => fn (array $a) => Operacion::query()->findOrFail($a['operacion_id'])->fecha_inicio->format('Y-m-d'),
            'fecha_limite' => fn (array $a) => Operacion::query()->findOrFail($a['operacion_id'])->fecha_limite->format('Y-m-d'),
        ];
    }

    public function estado(EstadoActividad $estado): static
    {
        return $this->state(fn () => ['estado' => $estado]);
    }

    public function en(Operacion $operacion, ?User $responsable = null): static
    {
        return $this->state(fn () => array_filter(['operacion_id' => $operacion->id, 'responsable_id' => $responsable?->id]));
    }
}
