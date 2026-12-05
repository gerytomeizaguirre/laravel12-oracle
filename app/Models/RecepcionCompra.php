<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Adquisiciones: recepción (inmutable) de una orden de compra, con sus cantidades por línea. */
class RecepcionCompra extends Model
{
    protected $table = 'recepciones_compra';

    public const UPDATED_AT = null;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['conforme' => 'boolean', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $r): void {
            if (array_diff(array_keys($r->getDirty()), ['codigo']) !== []) {
                throw new LogicException('Las recepciones no se modifican.');
            }
        });
        static::deleting(fn () => throw new LogicException('Las recepciones no se eliminan.'));
    }

    public function recibidaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recibida_por_id');
    }

    /** @return HasMany<LineaRecepcionCompra, $this> */
    public function lineas(): HasMany
    {
        return $this->hasMany(LineaRecepcionCompra::class);
    }
}
