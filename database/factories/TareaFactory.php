<?php

namespace Database\Factories;

use App\Enums\EstadoTarea;
use App\Models\Actividad;
use App\Models\Tarea;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Solo para pruebas: tarea dentro del período de su actividad.
 *
 * @extends Factory<Tarea>
 */
class TareaFactory extends Factory
{
    protected $model = Tarea::class;

    public function definition(): array
    {
        return [
            'actividad_id' => Actividad::factory(),
            'titulo' => 'Tarea '.fake()->words(3, true),
            'orden' => fn (array $a) => (int) Tarea::query()->where('actividad_id', $a['actividad_id'])->max('orden') + 1,
            'estado' => EstadoTarea::Pendiente,
            'fecha_inicio' => fn (array $a) => Actividad::query()->findOrFail($a['actividad_id'])->fecha_inicio->format('Y-m-d'),
            'fecha_limite' => fn (array $a) => Actividad::query()->findOrFail($a['actividad_id'])->fecha_limite->format('Y-m-d'),
        ];
    }

    public function estado(EstadoTarea $estado): static
    {
        return $this->state(fn () => ['estado' => $estado]);
    }
}
