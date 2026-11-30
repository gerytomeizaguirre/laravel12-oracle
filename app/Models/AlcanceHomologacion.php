<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class AlcanceHomologacion extends Model
{
    protected $table = 'alcances_homologacion';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El alcance decidido no se modifica.'));
        static::deleting(fn () => throw new LogicException('El alcance decidido no se elimina.'));
    }
}
