<?php

namespace App\Models;

use App\Enums\EstadoCierreFinanciero;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * M10.5: solicitud de cierre financiero de una orden. B-08: el conciliador designado e independiente la confirma
 * (estado «confirmado», definitivo). Sin borrado.
 */
class CierreFinanciero extends Model
{
    protected $table = 'cierres_financieros';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoCierreFinanciero::class, 'solicitado_at' => 'datetime', 'desactualizado_at' => 'datetime', 'retirado_at' => 'datetime',
            'confirmado_at' => 'datetime', 'devuelto_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Una solicitud de cierre financiero no se elimina.'));
    }

    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    public function conciliacion(): BelongsTo
    {
        return $this->belongsTo(ConciliacionFinanciera::class, 'conciliacion_financiera_id');
    }

    public function conciliacionPosterior(): BelongsTo
    {
        return $this->belongsTo(ConciliacionFinanciera::class, 'conciliacion_posterior_id');
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitado_por_id');
    }

    public function retiradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'retirado_por_id');
    }

    public function confirmadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmado_por_id');
    }

    public function devueltoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'devuelto_por_id');
    }

    public function esNoAplica(): bool
    {
        return $this->justificacion_no_aplica !== null;
    }
}
