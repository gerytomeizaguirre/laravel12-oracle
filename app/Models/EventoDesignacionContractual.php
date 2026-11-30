<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class EventoDesignacionContractual extends Model
{
    protected $table = 'eventos_designacion_contractual';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial no se modifica.'));
        static::deleting(fn () => throw new LogicException('El historial no se elimina.'));
    }
}
