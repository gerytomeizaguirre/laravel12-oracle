<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Plantilla de actividad del catálogo M4 (identidad estable). No es una actividad ejecutada:
 * `actividades` (M5) sigue intacta. El contenido vive en versiones inmutables; la vigente es la de
 * mayor número, y una ejecución futura referenciará una versión concreta.
 */
class CatalogoActividad extends Model
{
    protected $table = 'catalogo_actividades';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function versiones(): HasMany
    {
        return $this->hasMany(VersionCatalogoActividad::class)->orderByDesc('numero');
    }

    public function versionActual(): HasOne
    {
        return $this->hasOne(VersionCatalogoActividad::class)->latestOfMany('numero');
    }

    public function aplicaciones(): HasMany
    {
        return $this->hasMany(AplicacionCatalogo::class);
    }

    /**
     * Administrador: todo el catálogo. Supervisor, Operador y Auditor: plantillas con alguna regla de
     * aplicabilidad (vigente; también retirada para el Auditor) en un proceso con asignación explícita.
     * Área, responsabilidad o conocer el ID no conceden acceso.
     */
    public function scopeVisiblePara(Builder $consulta, User $actor): void
    {
        if (! $actor->tienePermiso('catalogo.consultar')) {
            $consulta->whereRaw('1 = 0');

            return;
        }
        if (! $actor->tienePermiso('catalogo.administrar')) {
            $consulta->whereHas('aplicaciones', fn (Builder $q) => $q->visiblePara($actor));
        }
    }
}
