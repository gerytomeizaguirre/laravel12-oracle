<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Especialidad técnica (electricidad, refrigeración, fontanería…). Catálogo del Administrador; se desactiva, no se borra. */
class Especialidad extends Model
{
    protected $table = 'especialidades';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    /** @return BelongsToMany<User, $this> */
    public function usuarios(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'especialidad_usuario');
    }
}
