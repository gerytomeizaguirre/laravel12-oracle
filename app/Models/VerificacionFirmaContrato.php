<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class VerificacionFirmaContrato extends Model
{
    protected $table = 'verificaciones_firma_contrato';

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La verificación histórica no se modifica.'));
        static::deleting(fn () => throw new LogicException('La verificación histórica no se elimina.'));
    }
}
