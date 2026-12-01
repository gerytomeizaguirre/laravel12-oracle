<?php

namespace App\Models;

use App\Enums\EstadoRectificacionTicket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RectificacionVerificacionTicket extends Model
{
    protected $table = 'rectificaciones_verificacion_ticket';

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(function (self $solicitud): void {
            if ($solicitud->getRawOriginal('estado') !== EstadoRectificacionTicket::Pendiente->value
                || $solicitud->isDirty(['ticket_id', 'verificacion_ticket_id', 'token_envio', 'solicitada_por_id',
                    'motivo', 'evidencia_ticket_id', 'created_at'])) {
                throw new \LogicException('La solicitud y su decisión histórica no se modifican.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Las rectificaciones se conservan para auditoría.'));
    }

    protected function casts(): array
    {
        return ['estado' => EstadoRectificacionTicket::class, 'decidida_at' => 'datetime'];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function verificacion(): BelongsTo
    {
        return $this->belongsTo(VerificacionTicket::class, 'verificacion_ticket_id');
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitada_por_id');
    }

    public function decisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidida_por_id');
    }

    public function evidencia(): BelongsTo
    {
        return $this->belongsTo(EvidenciaTicket::class, 'evidencia_ticket_id');
    }
}
