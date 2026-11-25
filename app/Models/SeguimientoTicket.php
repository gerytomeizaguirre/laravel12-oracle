<?php

namespace App\Models;

use App\Enums\EstadoTicket;
use App\Enums\TipoSeguimientoTicket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SeguimientoTicket extends Model
{
    protected $table = 'seguimientos_ticket';

    public const UPDATED_AT = null;

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('El seguimiento histórico no se modifica.'));
        static::deleting(fn () => throw new \LogicException('El seguimiento histórico no se elimina.'));
    }

    protected function casts(): array
    {
        return ['tipo' => TipoSeguimientoTicket::class, 'estado_anterior' => EstadoTicket::class,
            'estado_nuevo' => EstadoTicket::class];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function evidencia(): HasOne
    {
        return $this->hasOne(EvidenciaTicket::class, 'seguimiento_ticket_id');
    }
}
