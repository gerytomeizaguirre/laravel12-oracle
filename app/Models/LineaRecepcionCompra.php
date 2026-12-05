<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LineaRecepcionCompra extends Model
{
    protected $table = 'lineas_recepcion_compra';

    public $timestamps = false;

    protected $fillable = [];

    public function lineaOrden(): BelongsTo
    {
        return $this->belongsTo(LineaOrdenCompra::class, 'linea_orden_compra_id');
    }
}
