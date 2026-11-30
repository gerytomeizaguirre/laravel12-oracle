<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * B-06 (D-01, D-02): solicitud de anulación acreditada de un pago registrado (el desembolso no ocurrió o se registró
 * por error). La autoriza un aprobador económico independiente. Estados: solicitada → autorizada | retirada.
 * Contenido inmutable; sin borrado (restricciones en la base).
 */
class SolicitudAnulacionPago extends Model
{
    public const SOLICITADA = 'solicitada';

    public const AUTORIZADA = 'autorizada';

    public const RETIRADA = 'retirada';

    protected $table = 'solicitudes_anulacion_pago';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['pago_id' => 'integer', 'abierta_pago_id' => 'integer', 'solicitado_por_id' => 'integer',
            'autorizado_por_id' => 'integer', 'retirado_por_id' => 'integer',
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
        return $this->hasOne(EvidenciaCorreccionEconomica::class, 'solicitud_anulacion_pago_id');
    }

    public function abierta(): bool
    {
        return $this->estado === self::SOLICITADA;
    }
}
