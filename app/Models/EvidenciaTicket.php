<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EvidenciaTicket extends Model
{
    protected $table = 'evidencias_ticket';

    public const UPDATED_AT = null;

    protected $fillable = [];

    protected $hidden = ['ruta'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('La evidencia histórica no se modifica.'));
        static::deleting(fn () => throw new \LogicException('La evidencia histórica no se elimina.'));
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function seguimiento(): BelongsTo
    {
        return $this->belongsTo(SeguimientoTicket::class, 'seguimiento_ticket_id');
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
