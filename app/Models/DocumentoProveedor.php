<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class DocumentoProveedor extends Model
{
    protected $table = 'documentos_proveedor';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $hidden = ['ruta'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El documento no se modifica.'));
        static::deleting(fn () => throw new LogicException('El documento no se elimina.'));
    }
}
