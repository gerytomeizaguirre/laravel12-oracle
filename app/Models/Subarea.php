<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subarea extends Model
{
    protected $table = 'subareas';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function proceso(): BelongsTo
    {
        return $this->belongsTo(Proceso::class);
    }

    public function activos(): HasMany
    {
        return $this->hasMany(Activo::class);
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function scopeVisiblePara(Builder $consulta, User $actor): void
    {
        $consulta->whereHas('proceso', fn (Builder $q) => $q->visiblePara($actor));
    }

    public function scopeSeleccionablesPara(Builder $consulta, User $actor, Proceso $proceso): void
    {
        $consulta->where('subareas.proceso_id', $proceso->id)->where('subareas.activo', true)
            ->whereHas('proceso', fn (Builder $q) => $q->seleccionablesPara($actor));
    }
}
