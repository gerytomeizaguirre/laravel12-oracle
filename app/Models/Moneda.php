<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** M10.1: moneda del catálogo institucional (código ISO 4217 de tres letras). Se desactiva, nunca se borra. */
class Moneda extends Model
{
    protected $table = 'monedas';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }
}
