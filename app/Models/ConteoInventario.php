<?php

namespace App\Models;

use App\Enums\EstadoConteo;
use App\Enums\Rol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Inventario, etapa 2: conteo físico de un área (o de uno de sus almacenes). Ver App\Actions\Inventario\GestionConteos. */
class ConteoInventario extends Model
{
    protected $table = 'conteos_inventario';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoConteo::class, 'presentado_at' => 'datetime', 'decidido_at' => 'datetime', 'version' => 'integer'];
    }

    /** @return BelongsTo<Area, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class, 'area_id');
    }

    /** @return BelongsTo<Almacen, $this> */
    public function almacen(): BelongsTo
    {
        return $this->belongsTo(Almacen::class, 'almacen_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function presentadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'presentado_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decididoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidido_por_id');
    }

    /** @return HasMany<LineaConteoInventario, $this> */
    public function lineas(): HasMany
    {
        return $this->hasMany(LineaConteoInventario::class, 'conteo_inventario_id')->orderBy('id');
    }

    /** Administrador: todos; Supervisor: sus áreas; Auditor: áreas con algún proceso asignado. El Operador no cuenta. */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        match ($usuario->tienePermiso('recursos.consultar') ? $usuario->rolDefinido() : null) {
            Rol::Administrador => null,
            Rol::Supervisor => $consulta->whereIn($this->qualifyColumn('area_id'), $usuario->idsAreasSupervisadas() ?: [0]),
            Rol::Auditor => $consulta->whereIn($this->qualifyColumn('area_id'), Proceso::query()->whereIn('id', $usuario->consultaProcesosAsignados())->select('area_id')),
            default => $consulta->whereRaw('1 = 0'),
        };
    }
}
