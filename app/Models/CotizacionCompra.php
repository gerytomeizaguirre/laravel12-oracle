<?php

namespace App\Models;

use App\Enums\EstadoCotizacion;
use App\Support\Zona;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Adquisiciones, etapa 2: cotización privada (solo quien ve costos de la compra). Ver GestionCotizaciones. */
class CotizacionCompra extends Model
{
    protected $table = 'cotizaciones_compra';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoCotizacion::class, 'validez' => 'date', 'total' => 'decimal:2', 'plazo_entrega_dias' => 'integer'];
    }

    /** @return BelongsTo<SolicitudCompra, $this> */
    public function solicitud(): BelongsTo
    {
        return $this->belongsTo(SolicitudCompra::class, 'solicitud_compra_id');
    }

    /** @return BelongsTo<Proveedor, $this> */
    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    /** @return BelongsTo<Moneda, $this> */
    public function moneda(): BelongsTo
    {
        return $this->belongsTo(Moneda::class, 'moneda_id');
    }

    /** @return BelongsTo<User, $this> */
    public function registradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrada_por_id');
    }

    /** @return HasMany<LineaCotizacionCompra, $this> */
    public function lineas(): HasMany
    {
        return $this->hasMany(LineaCotizacionCompra::class, 'cotizacion_compra_id');
    }

    /** Vigente y dentro de su validez (hoy incluido): se puede adjudicar. */
    public function adjudicable(): bool
    {
        return $this->estado === EstadoCotizacion::Vigente && $this->validez->toDateString() >= now(Zona::ZONA)->toDateString();
    }
}
