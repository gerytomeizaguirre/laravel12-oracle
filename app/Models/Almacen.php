<?php

namespace App\Models;

use App\Enums\Rol;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Inventario: almacén (bodega) de una infraestructura crítica. Agrupa materiales para ubicarlos, filtrarlos y contarlos; la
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

    /** @return BelongsTo<InfraestructuraCritica, $this> */
    public function infraestructura(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'infraestructura_id');
    }

    /** @return HasMany<Material, $this> */
    public function materiales(): HasMany
    {
        return $this->hasMany(Material::class, 'almacen_id');
    }

    /** Administrador, Auditor y financiero: todos (consulta); Supervisor y Operador: los de sus infraestructuras. */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        $infraestructuras = app(AlcanceInfraestructura::class)->visibles($usuario);
        match ($usuario->tienePermiso('recursos.consultar') ? $usuario->rolDefinido() : null) {
            Rol::Administrador, Rol::Auditor => null,
            Rol::Supervisor, Rol::Operador => $infraestructuras === null ? null
                : $consulta->whereIn($this->qualifyColumn('infraestructura_id'), $infraestructuras ?: [0]),
            default => $consulta->whereRaw('1 = 0'),
        };
    }
}
