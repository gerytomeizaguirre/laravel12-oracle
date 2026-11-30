<?php

namespace App\Models;

use App\Enums\EstadoCierreFinanciero;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * M10.5: solicitud de cierre financiero de una orden. B-08: el conciliador designado e independiente la confirma
 * (estado «confirmado», definitivo e inmutable). Sin borrado.
 *
 * D-20: la vigencia se deriva, no se guarda. `ciclo` es el número de reaperturas autorizadas de la orden cuando se
 * solicitó; el cierre vigente es el confirmado del ciclo actual. Un cierre reabierto conserva todos sus datos y su
 * fotografía certificada, pero ya no tiene validez operativa. D-24: `tipo` «cancelacion» es el cierre de una orden
 * cancelada con registros económicos; nunca habilita la finalización.
 */
class CierreFinanciero extends Model
{
    public const ORDINARIO = 'ordinario';

    public const CANCELACION = 'cancelacion';

    protected $table = 'cierres_financieros';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoCierreFinanciero::class, 'solicitado_at' => 'datetime', 'desactualizado_at' => 'datetime', 'retirado_at' => 'datetime',
            'confirmado_at' => 'datetime', 'devuelto_at' => 'datetime', 'ciclo' => 'integer'];
    }

    /** Ciclo de conciliación actual de la orden: reaperturas autorizadas. */
    public static function cicloActual(int $operacionId): int
    {
        return ReaperturaCierreFinanciero::query()->where('operacion_id', $operacionId)
            ->where('estado', ReaperturaCierreFinanciero::AUTORIZADA)->count();
    }

    /** Cierre confirmado vigente de la orden (el del ciclo actual), o null. */
    public static function vigenteDe(int $operacionId): ?self
    {
        return self::query()->where('cerrada_operacion_id', $operacionId)->where('ciclo', self::cicloActual($operacionId))->first();
    }

    public function vigente(): bool
    {
        return $this->estado === EstadoCierreFinanciero::Confirmado && $this->ciclo === self::cicloActual((int) $this->operacion_id);
    }

    public function esCancelacion(): bool
    {
        return $this->tipo === self::CANCELACION;
    }

    public function reapertura(): HasOne
    {
        return $this->hasOne(ReaperturaCierreFinanciero::class, 'reabierto_cierre_id');
    }

    public function ajustes(): HasMany
    {
        return $this->hasMany(AjustePoscierre::class)->orderBy('id');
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
