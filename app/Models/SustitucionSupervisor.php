<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Sustitución temporal del Supervisor titular de una infraestructura (opción B). Mientras está vigente, el sustituto
 * tiene las facultades del titular sobre esa infraestructura; vence sola al llegar su fin o al terminarla el Administrador.
 */
class SustitucionSupervisor extends Model
{
    protected $table = 'sustituciones_supervisor';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['inicio' => 'datetime', 'fin' => 'datetime', 'terminada_at' => 'datetime'];
    }

    public function infraestructura(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'infraestructura_id');
    }

    public function titular(): BelongsTo
    {
        return $this->belongsTo(User::class, 'titular_id');
    }

    public function sustituto(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sustituto_id');
    }

    /** Vigentes en este instante: iniciadas, sin vencer y sin terminar. */
    public function scopeVigentes(Builder $consulta): void
    {
        $consulta->whereNull('terminada_at')->where('inicio', '<=', now())->where('fin', '>', now());
    }

    /** Aún no vencidas ni terminadas (programadas o vigentes): no pueden solaparse en una misma infraestructura. */
    public function scopeAbiertas(Builder $consulta): void
    {
        $consulta->whereNull('terminada_at')->where('fin', '>', now());
    }

    public function vigente(): bool
    {
        return $this->terminada_at === null && $this->inicio->lte(now()) && $this->fin->gt(now());
    }

    public function estado(): string
    {
        return match (true) {
            $this->terminada_at !== null || $this->fin->lte(now()) => 'Finalizada',
            $this->inicio->gt(now()) => 'Programada',
            default => 'Vigente',
        };
    }
}
