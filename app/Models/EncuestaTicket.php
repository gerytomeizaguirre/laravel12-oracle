<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Encuesta de satisfacción del solicitante sobre un ticket cerrado (una por ticket). Inmutable. */
class EncuestaTicket extends Model
{
    protected $table = 'encuestas_ticket';

    public const UPDATED_AT = null;

    public const DIAS_PARA_RESPONDER = 30;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['calificacion' => 'integer', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las encuestas de satisfacción no se modifican.'));
        static::deleting(fn () => throw new LogicException('Las encuestas de satisfacción se conservan.'));
    }

    /** @return BelongsTo<Ticket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    /** @return BelongsTo<User, $this> */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }
}
