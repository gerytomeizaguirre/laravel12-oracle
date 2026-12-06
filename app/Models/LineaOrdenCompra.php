<?php

namespace App\Models;

use App\Support\Inventario\Cantidades;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LineaOrdenCompra extends Model
{
    protected $table = 'lineas_orden_compra';

    public $timestamps = false;

    protected $fillable = [];

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function pendiente(): string
    {
        // Versión reducida: lo defectuoso sin sustituir no queda pendiente (se gestiona con su reclamo).
        return Cantidades::restar(Cantidades::restar($this->cantidad, $this->cantidad_recibida),
            Cantidades::restar($this->cantidad_defectuosa ?? '0', $this->cantidad_sustituida ?? '0'));
    }
}
