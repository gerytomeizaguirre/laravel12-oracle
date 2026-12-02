<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Hecho temporal de indisponibilidad; los minutos de intervenciones antiguas no son períodos. */
class PeriodoIndisponibilidad extends Model
{
    protected $table = 'periodos_indisponibilidad';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(function (self $periodo): void {
            if ($periodo->isDirty(['activo_id', 'inicio_real_at', 'inicio_registrado_at', 'token_apertura', 'registrado_por_id'])
                || ($periodo->getOriginal('fin_real_at') !== null && $periodo->isDirty(['fin_real_at', 'fin_registrado_at', 'token_cierre', 'restablecido_por_id']))) {
                throw new \LogicException('El inicio y el restablecimiento confirmados son históricos.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Los períodos se conservan para su historial.'));
    }

    protected function casts(): array
    {
        return [
            'inicio_real_at' => 'immutable_datetime', 'inicio_registrado_at' => 'immutable_datetime',
            'fin_real_at' => 'immutable_datetime', 'fin_registrado_at' => 'immutable_datetime',
            'programada' => 'boolean',
        ];
    }

    public function activo(): BelongsTo
    {
        return $this->belongsTo(Activo::class);
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por_id');
    }

    public function restablecidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'restablecido_por_id');
    }

    public function correcciones(): HasMany
    {
        return $this->hasMany(CorreccionPeriodoIndisponibilidad::class);
    }

    /** B-26: intervenciones M6.3 vinculadas a este período (mismo activo, intervalos coincidentes). */
    public function intervenciones(): HasMany
    {
        return $this->hasMany(IntervencionMantenimiento::class, 'periodo_indisponibilidad_id');
    }

    /** Minutos del período cerrado según sus instantes reales; null mientras sigue abierto. Nunca suma minutos legados. */
    public function duracionMinutos(): ?int
    {
        return $this->fin_real_at === null ? null : (int) $this->inicio_real_at->diffInMinutes($this->fin_real_at);
    }
}
