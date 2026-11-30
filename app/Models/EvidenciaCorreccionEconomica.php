<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * B-06/B-07: documento privado que acredita un acto de corrección económica (anulación de pago, reintegro, cumplimiento
 * o liberación de compromiso). Uno por acto; se adjunta al solicitar y no se reemplaza ni se borra. Misma regla de
 * archivo que los comprobantes (ArchivoComprobante).
 */
class EvidenciaCorreccionEconomica extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'evidencias_correccion_economica';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['tamano' => 'integer', 'registrado_por_id' => 'integer', 'created_at' => 'datetime'];
    }

    public function solicitudAnulacionPago(): BelongsTo
    {
        return $this->belongsTo(SolicitudAnulacionPago::class);
    }

    public function reintegroPago(): BelongsTo
    {
        return $this->belongsTo(ReintegroPago::class);
    }

    public function solicitudCierreCompromiso(): BelongsTo
    {
        return $this->belongsTo(SolicitudCierreCompromiso::class);
    }

    public function reaperturaCierreFinanciero(): BelongsTo
    {
        return $this->belongsTo(ReaperturaCierreFinanciero::class);
    }

    public function ajustePoscierre(): BelongsTo
    {
        return $this->belongsTo(AjustePoscierre::class);
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por_id');
    }
}
