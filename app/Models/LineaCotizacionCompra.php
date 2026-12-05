<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LineaCotizacionCompra extends Model
{
    protected $table = 'lineas_cotizacion_compra';

    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['precio_unitario' => 'decimal:4', 'importe' => 'decimal:2'];
    }

    /** @return BelongsTo<LineaSolicitudCompra, $this> */
    public function lineaSolicitud(): BelongsTo
    {
        return $this->belongsTo(LineaSolicitudCompra::class, 'linea_solicitud_compra_id');
    }
}
