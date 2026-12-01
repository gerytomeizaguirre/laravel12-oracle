<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Revisión inmutable de la causa y clasificación; las fechas no se rectifican sin regla de evidencia. */
class CorreccionPeriodoIndisponibilidad extends Model
{
    protected $table = 'correcciones_periodo_indisponibilidad';

    public $timestamps = false;

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Las correcciones históricas son inmutables.'));
        static::deleting(fn () => throw new \LogicException('Las correcciones históricas no se eliminan.'));
    }

    protected function casts(): array
    {
        return ['programada_anterior' => 'boolean', 'programada_nueva' => 'boolean', 'created_at' => 'immutable_datetime'];
    }

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(PeriodoIndisponibilidad::class, 'periodo_indisponibilidad_id');
    }
}
