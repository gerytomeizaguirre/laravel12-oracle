<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * D-22: ajuste económico posterior al cierre de una orden terminal. Es un acto nuevo que referencia el cierre vigente
 * (que no cambia) y, una vez autorizado, habilita un único acto ya existente de B-05/B-06 (anulación de pago, reintegro
 * o anulación de gasto) con sus propias reglas y autorización. Queda «aplicado» cuando ese acto se autoriza.
 * Estados: solicitado → autorizado → aplicado; solicitado → denegado | retirado. Sin borrado.
 * D-23: quién lo autoriza está pendiente; mientras tanto ningún ajuste se solicita ni se autoriza.
 */
class AjustePoscierre extends Model
{
    public const SOLICITADO = 'solicitado';

    public const AUTORIZADO = 'autorizado';

    public const APLICADO = 'aplicado';

    public const DENEGADO = 'denegado';

    public const RETIRADO = 'retirado';

    public const ANULACION_PAGO = 'anulacion_pago';

    public const REINTEGRO_PAGO = 'reintegro_pago';

    public const ANULACION_GASTO = 'anulacion_gasto';

    public const ACTOS = [
        self::ANULACION_PAGO => 'Anulación acreditada de un pago',
        self::REINTEGRO_PAGO => 'Reintegro de un pago',
        self::ANULACION_GASTO => 'Anulación de un gasto',
    ];

    protected $table = 'ajustes_poscierre';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['operacion_id' => 'integer', 'cierre_financiero_id' => 'integer', 'pago_id' => 'integer', 'gasto_id' => 'integer',
            'solicitado_por_id' => 'integer', 'decidido_por_id' => 'integer', 'retirado_por_id' => 'integer',
            'solicitado_at' => 'datetime', 'decidido_at' => 'datetime', 'retirado_at' => 'datetime', 'aplicado_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Un ajuste posterior al cierre no se elimina.'));
    }

    public static function clave(string $acto, int $objetivo): string
    {
        return "{$acto}:{$objetivo}";
    }

    public function objetivo(): int
    {
        return (int) ($this->pago_id ?? $this->gasto_id);
    }

    public function etiqueta(): string
    {
        return match ($this->estado) {
            self::SOLICITADO => 'Pendiente de autorización',
            self::AUTORIZADO => 'Autorizado, pendiente del acto',
            self::APLICADO => 'Aplicado',
            self::DENEGADO => 'Denegado',
            self::RETIRADO => 'Retirado',
            default => $this->estado,
        };
    }

    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    public function cierre(): BelongsTo
    {
        return $this->belongsTo(CierreFinanciero::class, 'cierre_financiero_id');
    }

    public function pago(): BelongsTo
    {
        return $this->belongsTo(Pago::class);
    }

    public function gasto(): BelongsTo
    {
        return $this->belongsTo(Gasto::class);
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitado_por_id');
    }

    public function decisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidido_por_id');
    }

    public function evidencia(): HasOne
    {
        return $this->hasOne(EvidenciaCorreccionEconomica::class, 'ajuste_poscierre_id');
    }
}
