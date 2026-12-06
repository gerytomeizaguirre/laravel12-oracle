<?php

namespace App\Models;

use App\Enums\EstadoTecnico;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Equipo o instalación individual. Pertenece a un proceso y, opcionalmente, a una subárea del mismo
 * proceso. `activo` es la habilitación administrativa; `estado_tecnico` su condición operativa.
 */
class Activo extends Model
{
    protected $table = 'activos';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'estado_tecnico' => EstadoTecnico::class, 'fecha_puesta_servicio' => 'date',
            'token_publico_revocado_at' => 'datetime'];
    }

    /** Órdenes de trabajo (operaciones) asociadas al activo (M5.1). */
    public function operaciones(): HasMany
    {
        return $this->hasMany(Operacion::class, 'activo_id');
    }

    public function periodosIndisponibilidad(): HasMany
    {
        return $this->hasMany(PeriodoIndisponibilidad::class);
    }

    public function tipo(): BelongsTo
    {
        return $this->belongsTo(TipoActivo::class, 'tipo_activo_id');
    }

    public function proceso(): BelongsTo
    {
        return $this->belongsTo(Proceso::class);
    }

    public function subarea(): BelongsTo
    {
        return $this->belongsTo(Subarea::class);
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    /** Infraestructura crítica que contiene el activo (Área → Subárea → Infraestructura → Activo). */
    public function infraestructura(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'infraestructura_id');
    }

    /** Historial de mantenimiento del activo (incluye eliminados lógicamente solo cuando se pide withTrashed). */
    public function mantenimientos(): HasMany
    {
        return $this->hasMany(Mantenimiento::class);
    }

    /** QR público: token no enumerable y revocable; null si no existe o se revocó. */
    public function tokenPublicoVigente(): ?string
    {
        return $this->token_publico !== null && $this->token_publico_revocado_at === null ? $this->token_publico : null;
    }

    /** Alcance de consulta: el del proceso (asignación explícita). Responsable o área no conceden acceso. */
    public function scopeVisiblePara(Builder $consulta, User $actor): void
    {
        if (! $actor->tienePermiso('activos.consultar')) {
            $consulta->whereRaw('1 = 0');

            return;
        }
        // Versión reducida: activos de las infraestructuras visibles. Transición: también por el proceso, hasta eliminarlo.
        $visibles = app(AlcanceInfraestructura::class)->visibles($actor);
        if ($visibles === null) {
            return;
        }
        $consulta->where(fn (Builder $q) => $q->whereIn($q->qualifyColumn('infraestructura_id'), $visibles ?: [0])
            ->orWhereHas('proceso', fn (Builder $p) => $p->visiblePara($actor)));
    }

    /**
     * Contrato para trabajos futuros (correctivos, órdenes, tickets): activos habilitados de procesos y
     * subáreas seleccionables. No filtra por estado técnico: un equipo averiado sigue siendo seleccionable.
     */
    public function scopeSeleccionablesPara(Builder $consulta, User $actor, Proceso $proceso, ?Subarea $subarea = null): void
    {
        $consulta->where('activos.activo', true)->where('activos.proceso_id', $proceso->id)
            ->whereHas('proceso', fn (Builder $q) => $q->seleccionablesPara($actor))
            ->where(fn (Builder $q) => $q->whereNull('activos.subarea_id')
                ->orWhereHas('subarea', fn (Builder $s) => $s->where('subareas.activo', true)));
        if ($subarea) {
            $consulta->where('activos.subarea_id', $subarea->id);
        }
    }
}
