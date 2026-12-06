<?php

namespace App\Models;

use App\Enums\EstadoReclamo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Reclamo al proveedor por material defectuoso: ligado a la compra, el lote y la cantidad. */
class ReclamoProveedor extends Model
{
    protected $table = 'reclamos_proveedor';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoReclamo::class, 'enviado_at' => 'datetime', 'respuesta_at' => 'datetime',
            'reembolso_confirmado_at' => 'datetime', 'cerrado_at' => 'datetime'];
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenCompra::class, 'orden_compra_id');
    }

    public function linea(): BelongsTo
    {
        return $this->belongsTo(LineaOrdenCompra::class, 'linea_orden_compra_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function abiertoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'abierto_por_id');
    }
}
