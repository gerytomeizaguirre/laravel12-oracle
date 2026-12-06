<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Aviso de riesgo predictivo de un medidor (abierto, programado o descartado). */
class AvisoRiesgo extends Model
{
    public const ABIERTO = 'abierto';

    public const PROGRAMADO = 'programado';

    public const DESCARTADO = 'descartado';

    protected $table = 'avisos_riesgo';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['fecha_estimada' => 'date', 'decidido_at' => 'datetime'];
    }

    public function medidor(): BelongsTo
    {
        return $this->belongsTo(Medidor::class);
    }

    public function activo(): BelongsTo
    {
        return $this->belongsTo(Activo::class);
    }

    public function mantenimiento(): BelongsTo
    {
        return $this->belongsTo(Mantenimiento::class);
    }

    /** Mismo alcance que el activo. */
    public function scopeVisiblePara(Builder $consulta, User $actor): Builder
    {
        return $consulta->whereHas('activo', fn (Builder $a) => $a->visiblePara($actor));
    }
}
