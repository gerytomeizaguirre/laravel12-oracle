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
        'falla_detectada', 'diagnostico', 'trabajo_realizado', 'observaciones', 'recomendaciones'];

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
