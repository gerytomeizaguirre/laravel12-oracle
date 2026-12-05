<?php

namespace App\Models;

use App\Enums\EstadoOrdenCompra;
use App\Enums\TipoMovimientoPresupuesto;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Adquisiciones (etapa 1): orden de compra a un proveedor homologado para el área y proceso. Al emitirla compromete el
 * presupuesto anual del área (D-29); cada recepción registra el gasto que liquida ese compromiso y, si la línea es un
 * material, su entrada de inventario. Los importes solo se muestran a quien puede ver costos.
 */
class OrdenCompra extends Model
{
    protected $table = 'ordenes_compra';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoOrdenCompra::class, 'fecha_entrega' => 'date', 'emitida_at' => 'datetime',
            'finalizada_at' => 'datetime', 'version' => 'integer', 'total' => 'decimal:2'];
    }

    public function solicitud(): BelongsTo
    {
        return $this->belongsTo(SolicitudCompra::class, 'solicitud_compra_id');
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function proceso(): BelongsTo
    {
        return $this->belongsTo(Proceso::class);
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    public function moneda(): BelongsTo
    {
        return $this->belongsTo(Moneda::class);
    }

    public function presupuesto(): BelongsTo
    {
        return $this->belongsTo(PresupuestoAnual::class, 'presupuesto_anual_id');
    }

    public function emitidaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'emitida_por_id');
    }

    public function finalizadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalizada_por_id');
    }

    /** @return HasMany<LineaOrdenCompra, $this> */
    public function lineas(): HasMany
    {
        return $this->hasMany(LineaOrdenCompra::class)->orderBy('orden');
    }

    /** @return HasMany<RecepcionCompra, $this> */
    public function recepciones(): HasMany
    {
        return $this->hasMany(RecepcionCompra::class)->orderBy('id');
    }

    /** @return HasMany<MovimientoPresupuesto, $this> */
    public function movimientosPresupuesto(): HasMany
    {
        return $this->hasMany(MovimientoPresupuesto::class)->orderBy('id');
    }

    /** @return BelongsTo<CotizacionCompra, $this> */
    public function cotizacion(): BelongsTo
    {
        return $this->belongsTo(CotizacionCompra::class, 'cotizacion_compra_id');
    }

    /** @return HasMany<FacturaCompra, $this> */
    public function facturas(): HasMany
    {
        return $this->hasMany(FacturaCompra::class)->orderBy('id');
    }

    public function compromiso(): ?MovimientoPresupuesto
    {
        return $this->movimientosPresupuesto->firstWhere('tipo', TipoMovimientoPresupuesto::Compromiso);
    }

    /** Mismo alcance que la solicitud; el Operador ve las órdenes de sus propias solicitudes. */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        SolicitudCompra::alcance($consulta, $usuario, $this, fn (Builder $q) => $q->whereHas('solicitud',
            fn (Builder $s) => $s->where('solicitante_id', $usuario->id)));
    }
}
