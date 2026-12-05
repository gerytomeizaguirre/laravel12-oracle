<?php

namespace App\Models;

use App\Enums\Rol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Equipos de campo, etapa 2: grupo de técnicos de un área (y opcionalmente de un proceso) con un líder. */
class Cuadrilla extends Model
{
    protected $table = 'cuadrillas';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'version' => 'integer'];
    }

    /** @return BelongsTo<Area, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /** @return BelongsTo<Proceso, $this> */
    public function proceso(): BelongsTo
    {
        return $this->belongsTo(Proceso::class);
    }

    /** @return HasMany<CuadrillaIntegrante, $this> */
    public function integrantes(): HasMany
    {
        return $this->hasMany(CuadrillaIntegrante::class)->orderBy('desde');
    }

    /** @return HasMany<CuadrillaIntegrante, $this> */
    public function vigentes(): HasMany
    {
        return $this->hasMany(CuadrillaIntegrante::class)->whereNull('hasta')->orderByDesc('lider')->orderBy('desde');
    }

    /**
     * Administrador: todas. Supervisor: las de sus áreas. Auditor: las de áreas con algún proceso asignado.
     * Operador: aquella de la que es integrante vigente.
     *
     * @param  Builder<Cuadrilla>  $consulta
     */
    public function scopeVisiblePara(Builder $consulta, User $actor): void
    {
        match ($actor->puedeAcceder() ? $actor->rolDefinido() : null) {
            Rol::Administrador => null,
            Rol::Supervisor => $consulta->whereIn('cuadrillas.area_id', $actor->idsAreasSupervisadas() ?: [0]),
            Rol::Auditor => $consulta->whereIn('cuadrillas.area_id', Proceso::query()->whereIn('id', $actor->consultaProcesosAsignados())->select('area_id')),
            Rol::Operador => $consulta->whereHas('vigentes', fn (Builder $q) => $q->where('user_id', $actor->id)),
            default => $consulta->whereRaw('1 = 0'),
        };
    }
}
