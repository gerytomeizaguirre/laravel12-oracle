<?php

namespace App\Models;

use App\Enums\EstadoCierreFinanciero;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * M10.5: solicitud de revisión del cierre financiero de una orden. No representa un cierre confirmado: esa decisión
 * requiere una facultad institucional todavía no definida (D-04/D-05). Sin borrado.
 */
class CierreFinanciero extends Model
{
    protected $table = 'cierres_financieros';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoCierreFinanciero::class, 'solicitado_at' => 'datetime', 'desactualizado_at' => 'datetime', 'retirado_at' => 'datetime'];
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
}
