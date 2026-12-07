<?php

namespace App\Models;

use App\Enums\Criticidad;
use App\Enums\EstadoInfraestructura;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Infraestructura crítica con Supervisor titular y activos propios. */
class InfraestructuraCritica extends Model
{
    protected $table = 'infraestructuras_criticas';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['criticidad' => Criticidad::class, 'estado' => EstadoInfraestructura::class];
    }

    /** Supervisor titular (versión reducida): responsable único de la infraestructura. */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    /** Operadores asignados por el Administrador; un operador puede estar en varias infraestructuras. */
    public function operadores(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'infraestructura_operador', 'infraestructura_id', 'user_id')->withTimestamps();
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
     * El alcance se determina por la responsabilidad o el trabajo en la
     * infraestructura. Conocer un ID no concede acceso.
     */
    public function scopeVisiblePara(Builder $consulta, User $actor): Builder
    {
        // Versión reducida: alcance por infraestructura (titular, sustituto vigente, base u operador prestado).
        if (! $actor->puedeAcceder()) {
            return $consulta->whereRaw('1 = 0');
        }
        $visibles = app(AlcanceInfraestructura::class)->visibles($actor);
        if ($visibles === null) {
            return $consulta;
        }

        return $consulta->whereIn($consulta->qualifyColumn('id'), $visibles ?: [0]);
    }
}
