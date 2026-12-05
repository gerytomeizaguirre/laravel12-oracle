<?php

namespace App\Models;

use App\Enums\TipoMovimientoPresupuesto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Movimiento del estado de cuenta del presupuesto anual. Inmutable: se corrige con un movimiento nuevo. */
class MovimientoPresupuesto extends Model
{
    protected $table = 'movimientos_presupuesto';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(function (self $m): void {
            if (array_diff(array_keys($m->getDirty()), ['referencia', 'updated_at']) !== []) {
                throw new LogicException('Los movimientos presupuestarios no se modifican.');
            }
        });
        static::deleting(fn () => throw new LogicException('Los movimientos presupuestarios no se eliminan.'));
    }

    protected function casts(): array
    {
        return ['tipo' => TipoMovimientoPresupuesto::class, 'fecha' => 'date', 'monto' => 'decimal:2'];
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function moneda(): BelongsTo
    {
        return $this->belongsTo(Moneda::class);
    }

    public function mantenimiento(): BelongsTo
    {
        return $this->belongsTo(Mantenimiento::class)->withTrashed();
    }

    public function proyecto(): BelongsTo
    {
        return $this->belongsTo(Proyecto::class);
    }

    /** Adquisiciones: orden de compra que originó el compromiso, el gasto o la liberación. */
    public function ordenCompra(): BelongsTo
    {
        return $this->belongsTo(OrdenCompra::class);
    }

    public function compromisoOrigen(): BelongsTo
    {
        return $this->belongsTo(self::class, 'compromiso_origen_id');
    }

    public function presupuesto(): BelongsTo
    {
        return $this->belongsTo(PresupuestoAnual::class, 'presupuesto_anual_id');
    }

    public function etiquetaOrigen(): string
    {
        return match ($this->origen) {
            'mantenimiento' => 'Mantenimiento '.($this->mantenimiento?->codigo ?? ''),
            'proyecto' => 'Proyecto '.($this->proyecto?->codigo ?? ''),
            'compra' => 'Orden de compra '.($this->ordenCompra?->codigo ?? ''),
            default => 'Institucional',
        };
    }
}
