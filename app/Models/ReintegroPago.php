<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * B-06 (D-05): reintegro de dinero efectivamente desembolsado (total o parcial), acreditado con la evidencia del
 * ingreso. SIGO no ejecuta la devolución: la registra. Solo lo autorizado reduce el pagado neto del pago; no modifica el
 * gasto, el compromiso ni la disponibilidad. Estados: solicitado → autorizado | retirado. Contenido inmutable.
 */
class ReintegroPago extends Model
{
    public const SOLICITADO = 'solicitado';

    public const AUTORIZADO = 'autorizado';

    public const RETIRADO = 'retirado';

    protected $table = 'reintegros_pago';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['pago_id' => 'integer', 'abierto_pago_id' => 'integer', 'importe' => 'decimal:2', 'fecha_ingreso' => 'date',
            'solicitado_por_id' => 'integer', 'autorizado_por_id' => 'integer', 'retirado_por_id' => 'integer',
            'solicitado_at' => 'datetime', 'autorizado_at' => 'datetime', 'retirado_at' => 'datetime'];
    }

    public function pago(): BelongsTo
    {
        return $this->belongsTo(Pago::class);
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitado_por_id');
    }

    public function autorizador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'autorizado_por_id');
    }

    public function evidencia(): HasOne
    {
        return $this->hasOne(EvidenciaCorreccionEconomica::class, 'reintegro_pago_id');
    }

    public function abierto(): bool
    {
        return $this->estado === self::SOLICITADO;
    }
}
