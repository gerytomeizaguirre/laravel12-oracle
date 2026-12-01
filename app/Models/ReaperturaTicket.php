<?php

namespace App\Models;

use App\Enums\EstadoTicket;
use App\Enums\OrigenReaperturaTicket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** B-19: ciclo de reapertura de un ticket. Registro inmutable; la verificación que pierde vigencia se conserva intacta. */
class ReaperturaTicket extends Model
{
    protected $table = 'reaperturas_ticket';

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['origen' => OrigenReaperturaTicket::class, 'estado_nuevo' => EstadoTicket::class,
            'cerrado_at_anterior' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La reapertura histórica no se modifica.'));
        static::deleting(fn () => throw new LogicException('La reapertura histórica no se elimina.'));
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitada_por_id');
    }

    public function verificacion(): BelongsTo
    {
        return $this->belongsTo(VerificacionTicket::class, 'verificacion_ticket_id');
    }

    public function seguimiento(): BelongsTo
    {
        return $this->belongsTo(SeguimientoTicket::class, 'seguimiento_ticket_id');
    }

    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    /** B-28: solicitud de rectificación autorizada que abrió este ciclo (solo origen «rectificacion»). */
    public function rectificacion(): BelongsTo
    {
        return $this->belongsTo(RectificacionVerificacionTicket::class, 'rectificacion_verificacion_ticket_id');
    }
}
