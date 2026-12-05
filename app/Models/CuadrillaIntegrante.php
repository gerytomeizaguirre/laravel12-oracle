<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pertenencia de una persona a una cuadrilla (alta y baja). Se cierra con `hasta`; nunca se borra. */
class CuadrillaIntegrante extends Model
{
    protected $table = 'cuadrilla_integrantes';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['lider' => 'boolean', 'desde' => 'datetime', 'hasta' => 'datetime'];
    }

    /** @return BelongsTo<Cuadrilla, $this> */
    public function cuadrilla(): BelongsTo
    {
        return $this->belongsTo(Cuadrilla::class);
    }

    /** @return BelongsTo<User, $this> */
    public function retiradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'retirado_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
