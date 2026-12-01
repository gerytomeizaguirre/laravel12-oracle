<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class ResolucionTicket extends Model
{
    protected $table = 'resoluciones_ticket';

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    /** B-20: sin_intervencion distingue el cierre justificado propuesto por el Supervisor del proceso (D-07 §4.4.2). */
    protected function casts(): array
    {
        return ['sin_intervencion' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La propuesta histórica no se modifica.'));
        static::deleting(fn () => throw new LogicException('La propuesta histórica no se elimina.'));
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'propuesta_por_id');
    }

    /** Evidencias del mismo ticket citadas por la propuesta (los archivos siguen siendo privados). */
    public function evidencias(): BelongsToMany
    {
        return $this->belongsToMany(EvidenciaTicket::class, 'evidencias_resolucion_ticket', 'resolucion_ticket_id', 'evidencia_ticket_id')
            ->orderBy('evidencias_ticket.id');
    }

    public function verificacion(): HasOne
    {
        return $this->hasOne(VerificacionTicket::class, 'resolucion_ticket_id')->latestOfMany();
    }

    public function verificaciones(): HasMany
    {
        return $this->hasMany(VerificacionTicket::class, 'resolucion_ticket_id');
    }
}
