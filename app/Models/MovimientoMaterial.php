<?php

namespace App\Models;

use App\Enums\TipoMovimientoMaterial;
use App\Support\Inventario\Cantidades;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Inventario de consumo: libro inmutable de movimientos de un material. No se edita ni se borra desde la aplicación;
 * un error se corrige con un movimiento compensatorio (ajuste o devolución), que queda en el libro y en la auditoría.
 */
class MovimientoMaterial extends Model
{
    protected $table = 'movimientos_material';

    public const UPDATED_AT = null;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'tipo' => TipoMovimientoMaterial::class,
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Los movimientos de material no se modifican.'));
        static::deleting(fn () => throw new LogicException('Los movimientos de material no se eliminan.'));
    }

    /** @return BelongsTo<Material, $this> */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    /** @return BelongsTo<Actividad, $this> */
    public function actividad(): BelongsTo
    {
        return $this->belongsTo(Actividad::class, 'actividad_id');
    }

    /** @return BelongsTo<Mantenimiento, $this> */
    public function mantenimiento(): BelongsTo
    {
        return $this->belongsTo(Mantenimiento::class, 'mantenimiento_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** Importe valorizado del movimiento (cantidad × costo unitario), o null si no tiene costo. */
    public function importe(): ?string
    {
        return Cantidades::importe($this->cantidad, $this->costo_unitario);
    }
}
