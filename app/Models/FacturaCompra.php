<?php

namespace App\Models;

use App\Enums\EstadoFacturaCompra;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Adquisiciones, etapa 2: factura del proveedor. No crea gasto (el gasto se registra al recibir). Ver GestionFacturasCompra. */
class FacturaCompra extends Model
{
    protected $table = 'facturas_compra';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoFacturaCompra::class, 'fecha_emision' => 'date', 'importe' => 'decimal:2'];
    }

    /** @return BelongsTo<OrdenCompra, $this> */
    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenCompra::class, 'orden_compra_id');
    }

    /** @return BelongsTo<User, $this> */
    public function registradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrada_por_id');
    }

    /** @return HasMany<PagoCompra, $this> */
    public function pagos(): HasMany
    {
        return $this->hasMany(PagoCompra::class, 'factura_compra_id')->orderBy('id');
    }

    public function pagado(): string
    {
        return Dinero::sumar($this->pagos->pluck('importe')->map(fn ($v) => (string) $v));
    }

    public function saldo(): string
    {
        return Dinero::restar((string) $this->importe, $this->pagado());
    }
}
