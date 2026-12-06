<?php

namespace App\Models;

use App\Enums\Criticidad;
use App\Enums\EstadoInfraestructura;
use App\Enums\Rol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Área → Subárea (opcional) → Infraestructura crítica → Activos. */
class InfraestructuraCritica extends Model
{
    protected $table = 'infraestructuras_criticas';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['criticidad' => Criticidad::class, 'estado' => EstadoInfraestructura::class];
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function subarea(): BelongsTo
    {
        return $this->belongsTo(Subarea::class);
    }

    /** Supervisor titular (versión reducida): responsable único de la infraestructura. */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    public function operadores(): HasMany
    {
        return $this->hasMany(User::class, 'infraestructura_base_id');
    }

    public function sustituciones(): HasMany
    {
        return $this->hasMany(SustitucionSupervisor::class, 'infraestructura_id');
    }

    public function activos(): HasMany
    {
        return $this->hasMany(Activo::class, 'infraestructura_id');
    }

    /**
     * Administrador y Auditor: todas. Supervisor: áreas a cargo. Operador: las que contienen activos de sus procesos
     * asignados. Conocer el ID no da acceso.
     */
    public function scopeVisiblePara(Builder $consulta, User $actor): Builder
    {
        return match ($actor->puedeAcceder() ? $actor->rolDefinido() : null) {
            Rol::Administrador, Rol::Auditor => $consulta,
            Rol::Supervisor => $consulta->whereIn('area_id', $actor->idsAreasSupervisadas() ?: [0]),
            Rol::Operador => $consulta->whereHas('activos', fn ($q) => $q->whereIn('proceso_id', $actor->consultaProcesosAsignados())),
            default => $consulta->whereRaw('1 = 0'),
        };
    }
}
