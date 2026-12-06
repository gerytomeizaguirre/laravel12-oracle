<?php

namespace App\Models;

use App\Enums\EstadoMantenimiento;
use App\Enums\PeriodicidadMantenimiento;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Enums\TipoMantenimiento;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Mantenimiento (preventivo, correctivo o predictivo) sobre un activo existente. Eliminación lógica con motivo. */
class Mantenimiento extends Model
{
    use SoftDeletes;

    protected $table = 'mantenimientos';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'tipo' => TipoMantenimiento::class, 'estado' => EstadoMantenimiento::class,
            'periodicidad' => PeriodicidadMantenimiento::class, 'fecha_programada' => 'date', 'fecha_fin_programacion' => 'date',
            'iniciado_at' => 'datetime', 'finalizado_at' => 'datetime',
            'prioridad' => Prioridad::class, 'prioridad_fijada_at' => 'datetime',
            'aprobado_at' => 'datetime', 'revision_solicitada_at' => 'datetime',
        ];
    }

    public function activo(): BelongsTo
    {
        return $this->belongsTo(Activo::class);
    }

    public function planEjecucion(): BelongsTo
    {
        return $this->belongsTo(CatalogoActividad::class, 'catalogo_actividad_id');
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function aprobadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobado_por_id');
    }

    /** Revisiones de calidad del Supervisor, la más reciente primero. */
    public function revisiones(): HasMany
    {
        return $this->hasMany(RevisionMantenimiento::class)->orderByDesc('id');
    }

    /** Preventivo cerrado del que nació esta ocurrencia. */
    public function origen(): BelongsTo
    {
        return $this->belongsTo(Mantenimiento::class, 'mantenimiento_origen_id');
    }

    /** Siguiente ocurrencia programada al cerrar este preventivo. */
    public function siguiente(): HasOne
    {
        return $this->hasOne(Mantenimiento::class, 'mantenimiento_origen_id');
    }

    public function eliminadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'eliminado_por_id');
    }

    public function tareas(): HasMany
    {
        return $this->hasMany(TareaTrabajo::class);
    }

    public function eventos(): HasMany
    {
        return $this->hasMany(EventoMantenimiento::class)->orderByDesc('id');
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoPresupuesto::class);
    }

    public function reportePublico(): BelongsTo
    {
        return $this->belongsTo(ReportePublico::class, 'reporte_publico_id');
    }

    /** Área responsable: la del proceso del activo. */
    public function areaId(): ?int
    {
        $area = $this->activo?->proceso?->area_id;

        return $area === null ? null : (int) $area;
    }

    /**
     * Administrador y Auditor: todos. Supervisor: procesos asignados de sus áreas. Operador: los
     * que tiene como responsable o con tareas suyas.
     */
    public function scopeVisiblePara(Builder $consulta, User $actor): Builder
    {
        return match ($actor->puedeAcceder() ? $actor->rolDefinido() : null) {
            Rol::Administrador => $consulta,
            // Versión reducida: el Auditor consulta todas las infraestructuras.
            Rol::Auditor => $consulta,
            // Versión reducida: el Supervisor ve los mantenimientos de sus infraestructuras (el financiero, todos). Transición:
            // también por proceso y área, hasta eliminarlos.
            Rol::Supervisor => $actor->supervisor_financiero ? $consulta : $consulta->whereHas('activo', fn ($q) => $q
                ->where(fn ($w) => $w->whereIn('infraestructura_id', app(AlcanceInfraestructura::class)->visibles($actor) ?: [0])
                    ->orWhere(fn ($l) => $l->whereIn('proceso_id', $actor->consultaProcesosAsignados())
                        ->whereHas('proceso', fn ($p) => $p->whereIn('area_id', $actor->idsAreasSupervisadas() ?: [0]))))),
            Rol::Operador => $consulta->where(fn ($q) => $q->where('responsable_id', $actor->id)
                ->orWhereHas('tareas', fn ($t) => $t->where('responsable_id', $actor->id))),
            default => $consulta->whereRaw('1 = 0'),
        };
    }
}
