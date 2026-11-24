<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Clase genérica configurable (p. ej. «Transformadores»); no es un equipo físico. */
class TipoActivo extends Model
{
    protected $table = 'tipos_activo';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function procesos(): BelongsToMany
    {
        return $this->belongsToMany(Proceso::class, 'proceso_tipo_activo')->withPivot('activo')->withTimestamps();
    }

    public function activos(): HasMany
    {
        return $this->hasMany(Activo::class);
    }

    /** Tipos disponibles para registrar activos nuevos en el proceso: activos y con aplicabilidad vigente. */
    public function scopeAplicablesA(Builder $consulta, Proceso $proceso): void
    {
        $consulta->where('tipos_activo.activo', true)->whereHas('procesos', fn (Builder $q) => $q
            ->where('procesos.id', $proceso->id)->where('proceso_tipo_activo.activo', true));
    }
}
