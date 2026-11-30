<?php

namespace App\Models;

use App\Enums\FacultadContractual;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DesignacionContractual extends Model
{
    protected $table = 'designaciones_contractuales';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['facultad' => FacultadContractual::class, 'activa' => 'boolean',
            'vigente_desde' => 'datetime', 'vigente_hasta' => 'datetime', 'revocada_at' => 'datetime'];
    }

    public function eventos(): HasMany
    {
        return $this->hasMany(EventoDesignacionContractual::class);
    }
}
