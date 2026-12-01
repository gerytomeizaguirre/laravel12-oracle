<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SolicitudPrestamoRecurso extends Model
{
    protected $table = 'solicitudes_prestamo_recurso';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'cantidad' => 'integer',
            'inicio' => 'immutable_datetime',
            'fin' => 'immutable_datetime',
        ];
    }

    public function recurso(): BelongsTo
    {
        return $this->belongsTo(Recurso::class);
    }

    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitante_id');
    }
}
