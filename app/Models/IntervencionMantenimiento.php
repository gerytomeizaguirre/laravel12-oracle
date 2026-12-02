<?php

namespace App\Models;

use App\Enums\ResultadoIntervencion;
use App\Enums\TipoIntervencion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * M6.3: registro técnico de la intervención realizada en una orden de trabajo (como máximo uno por orden).
 * Contiene el estado vigente; cada versión guardada queda en RevisionIntervencion. Avances, tareas y
 * evidencias siguen en las actividades de la orden: aquí no se duplican.
 */
class IntervencionMantenimiento extends Model
{
    protected $table = 'intervenciones_mantenimiento';

    /** Solo se escribe mediante GuardarIntervencion con forceFill. */
    protected $guarded = ['*'];

    /** Campos de contenido que se versionan y comparan al corregir. */
    public const CONTENIDO = ['activo_id', 'tipo', 'resultado', 'inicio_real', 'fin_real', 'ejecutor_id', 'indisponibilidad_minutos',
        'falla_detectada', 'diagnostico', 'trabajo_realizado', 'observaciones', 'recomendaciones', 'periodo_indisponibilidad_id'];

    /**
     * B-26 (D-03 §2.5): una intervención usa una sola fuente de indisponibilidad. Los minutos declarados con las reglas
     * anteriores son dato legado y no conviven con un período vinculado (no se suman ni se convierten).
     */
    protected static function booted(): void
    {
        static::saving(function (self $intervencion): void {
            if ($intervencion->periodo_indisponibilidad_id !== null && $intervencion->indisponibilidad_minutos !== null) {
                throw new \LogicException('Una intervención con minutos legados no se vincula a un período de indisponibilidad.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'tipo' => TipoIntervencion::class,
            'resultado' => ResultadoIntervencion::class,
            'inicio_real' => 'datetime',
            'fin_real' => 'datetime',
            'indisponibilidad_minutos' => 'integer',
            'revision' => 'integer',
        ];
    }

    /** @return BelongsTo<Operacion, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class, 'operacion_id');
    }

    /** @return BelongsTo<Activo, $this> */
    public function activo(): BelongsTo
    {
        return $this->belongsTo(Activo::class, 'activo_id');
    }

    /** B-26: período de indisponibilidad B-25 del mismo activo. @return BelongsTo<PeriodoIndisponibilidad, $this> */
    public function periodoIndisponibilidad(): BelongsTo
    {
        return $this->belongsTo(PeriodoIndisponibilidad::class, 'periodo_indisponibilidad_id');
    }

    /** @return BelongsTo<OcurrenciaMantenimiento, $this> */
    public function ocurrencia(): BelongsTo
    {
        return $this->belongsTo(OcurrenciaMantenimiento::class, 'ocurrencia_mantenimiento_id');
    }

    /** @return BelongsTo<PlanMantenimiento, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(PlanMantenimiento::class, 'plan_mantenimiento_id');
    }

    /** @return BelongsTo<User, $this> */
    public function ejecutor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ejecutor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function registradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrada_por_id');
    }

    /** @return HasMany<RevisionIntervencion, $this> */
    public function revisiones(): HasMany
    {
        return $this->hasMany(RevisionIntervencion::class, 'intervencion_mantenimiento_id');
    }

    public function duracionMinutos(): int
    {
        return (int) $this->inicio_real->diffInMinutes($this->fin_real);
    }
}
