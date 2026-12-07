<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Clase genérica configurable (p. ej. «Transformadores»); no es un equipo físico. */
class TipoActivo extends Model
{
    protected $table = 'tipos_activo';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function activos(): HasMany
    {
        return $this->hasMany(Activo::class);
    }
}
