<?php

namespace App\Models;

use App\Enums\DecisionVerificacionTicket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class VerificacionTicket extends Model
{
    protected $table = 'verificaciones_ticket';

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['decision' => DecisionVerificacionTicket::class];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La decisión histórica no se modifica.'));
        static::deleting(fn () => throw new LogicException('La decisión histórica no se elimina.'));
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function resolucion(): BelongsTo
    {
        return $this->belongsTo(ResolucionTicket::class, 'resolucion_ticket_id');
    }

    public function verificador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verificada_por_id');
    }

    public function recepcion(): BelongsTo
    {
        return $this->belongsTo(RecepcionOrden::class, 'recepcion_orden_id');
    }
}
