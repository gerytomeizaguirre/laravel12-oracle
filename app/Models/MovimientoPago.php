<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** M10.4: decisión única por pago y tipo (registro, cancelación). Inmutable y sin borrado. */
class MovimientoPago extends Model
{
    protected $table = 'movimientos_pago';

    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La decisión sobre el pago no se modifica.'));
        static::deleting(fn () => throw new LogicException('La decisión sobre el pago no se elimina.'));
    }

    public function pago(): BelongsTo
    {
        return $this->belongsTo(Pago::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
