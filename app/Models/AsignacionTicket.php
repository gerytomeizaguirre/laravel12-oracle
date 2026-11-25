<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AsignacionTicket extends Model
{
    protected $table = 'asignaciones_ticket';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('El historial de asignaciones no se modifica.'));
        static::deleting(fn () => throw new \LogicException('El historial de asignaciones no se elimina.'));
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function anterior(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_anterior_id');
    }

    public function asignadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asignado_por_id');
    }
}
