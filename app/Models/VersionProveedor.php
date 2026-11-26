<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class VersionProveedor extends Model
{
    protected $table = 'versiones_proveedor';

    public $timestamps = false;

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial no se modifica.'));
        static::deleting(fn () => throw new LogicException('El historial no se elimina.'));
    }

    protected function casts(): array
    {
        return ['datos' => 'array'];
    }
}
