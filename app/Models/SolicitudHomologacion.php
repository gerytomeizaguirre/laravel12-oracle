<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class SolicitudHomologacion extends Model
{
    protected $table = 'solicitudes_homologacion';

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('La homologación conserva su historial.'));
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    public function alcances(): HasMany
    {
        return $this->hasMany(AlcanceHomologacion::class);
    }
}
