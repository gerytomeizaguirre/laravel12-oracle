<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Adquisiciones, etapa 2: pago (total o parcial) de una factura. Inmutable. */
class PagoCompra extends Model
{
    protected $table = 'pagos_compra';

    public const UPDATED_AT = null;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'importe' => 'decimal:2', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn (self $p) => $p->isDirty('codigo') && count($p->getDirty()) === 1 ? null
            : throw new LogicException('Los pagos de compra no se modifican.'));
        static::deleting(fn () => throw new LogicException('Los pagos de compra no se eliminan.'));
    }

    /** @return BelongsTo<User, $this> */
    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por_id');
    }
}
