<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** M10.1: categoría o concepto reutilizable de partidas. Desactivarla conserva las partidas históricas. */
class CategoriaPresupuestaria extends Model
{
    protected $table = 'categorias_presupuestarias';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }
}
