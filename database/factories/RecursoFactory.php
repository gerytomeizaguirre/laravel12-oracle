<?php

namespace Database\Factories;

use App\Enums\CategoriaRecurso;
use App\Enums\EstadoRecurso;
use App\Enums\TipoRecurso;
use App\Models\Area;
use App\Models\Recurso;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Solo para pruebas.
 *
 * @extends Factory<Recurso>
 */
class RecursoFactory extends Factory
{
    protected $model = Recurso::class;

    public function definition(): array
    {
        return [
            'codigo' => 'REC-T-'.fake()->unique()->numerify('#####'),
            'nombre' => 'Recurso '.fake()->words(2, true),
            'categoria' => CategoriaRecurso::Equipos,
            'tipo' => TipoRecurso::Individual,
            'cantidad_total' => 1,
            'unidad' => null,
            'estado' => EstadoRecurso::Disponible,
            'area_id' => Area::factory(),
        ];
    }

    public function en(Area $area): static
    {
        return $this->state(fn () => ['area_id' => $area->id]);
    }

    public function porCantidad(int $total, string $unidad = 'unidades'): static
    {
        return $this->state(fn () => ['tipo' => TipoRecurso::Cantidad, 'cantidad_total' => $total, 'unidad' => $unidad, 'categoria' => CategoriaRecurso::Herramientas]);
    }

    public function estado(EstadoRecurso $estado): static
    {
        return $this->state(fn () => ['estado' => $estado]);
    }
}
