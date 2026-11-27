<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ComprobanteGasto extends Model
{
    protected $table = 'comprobantes_gasto';

    public const DISCO = 'privado';

    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El comprobante histórico no se modifica.'));
        static::deleting(fn () => throw new LogicException('El comprobante histórico no se elimina.'));
    }

    public function gasto(): BelongsTo
    {
        return $this->belongsTo(Gasto::class);
    }
}
