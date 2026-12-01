<?php

namespace App\Models;

use App\Enums\Rol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Proceso extends Model
{
    protected $fillable = [];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    /** Órdenes de trabajo (operaciones) del proceso (M5.1). No afecta a la visibilidad de las operaciones. */
    public function operaciones(): HasMany
    {
        return $this->hasMany(Operacion::class, 'proceso_id');
    }

    public function subareas(): HasMany
    {
        return $this->hasMany(Subarea::class);
    }

    public function usuarios(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'proceso_usuario')->withPivot('activo')->withTimestamps();
    }

    public function tiposActivo(): BelongsToMany
    {
        return $this->belongsToMany(TipoActivo::class, 'proceso_tipo_activo')->withPivot('activo')->withTimestamps();
    }

    public function aplicacionesCatalogo(): HasMany
    {
        return $this->hasMany(AplicacionCatalogo::class);
    }

    public function activos(): HasMany
    {
        return $this->hasMany(Activo::class);
    }

    /** Asignación explícita y activa en proceso_usuario; ser responsable no la sustituye. */
    public function tieneAccesoExplicito(?User $usuario): bool
    {
        return $usuario !== null && $this->usuarios()->where('users.id', $usuario->id)
            ->wherePivot('activo', true)->exists();
    }

    /** La responsabilidad o pertenencia a un área NO concede acceso. */
    public function scopeVisiblePara(Builder $consulta, User $actor): void
    {
        if (! $actor->tienePermiso('procesos.consultar')) {
            $consulta->whereRaw('1 = 0');
        } elseif ($actor->rolDefinido() !== Rol::Administrador) {
            $consulta->whereHas('usuarios', fn (Builder $q) => $q->where('users.id', $actor->id)
                ->where('proceso_usuario.activo', true));
        }
    }

    /** Contrato para altas futuras: nunca usar visiblePara solo como selector de trabajo. */
    public function scopeSeleccionablesPara(Builder $consulta, User $actor): void
    {
        $consulta->visiblePara($actor)->where('procesos.activo', true)
            ->where(fn (Builder $q) => $q->whereNull('procesos.area_id')
                ->orWhereHas('area', fn (Builder $area) => $area->where('areas.activo', true)));
    }
}
