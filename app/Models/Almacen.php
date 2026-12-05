<?php

namespace App\Models;

use App\Enums\Rol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Inventario, etapa 2: almacén (bodega) de un área. Agrupa materiales para ubicarlos, filtrarlos y contarlos; la
 * existencia sigue siendo del material (un mismo artículo en dos almacenes son dos materiales, y se mueve con traslados).
 */
class Almacen extends Model
{
    protected $table = 'almacenes';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'version' => 'integer'];
    }

    /** @return BelongsTo<Area, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class, 'area_id');
    }

    /** @return HasMany<Material, $this> */
    public function materiales(): HasMany
    {
        return $this->hasMany(Material::class, 'almacen_id');
    }

    /** Administrador y Auditor: todos (consulta); Supervisor: sus áreas; Operador: los de su área. */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        match ($usuario->tienePermiso('recursos.consultar') ? $usuario->rolDefinido() : null) {
            Rol::Administrador, Rol::Auditor => null,
            Rol::Supervisor => $consulta->whereIn($this->qualifyColumn('area_id'), $usuario->idsAreasSupervisadas() ?: [0]),
            Rol::Operador => $consulta->where($this->qualifyColumn('area_id'), (int) $usuario->area_id),
            default => $consulta->whereRaw('1 = 0'),
        };
    }
}
