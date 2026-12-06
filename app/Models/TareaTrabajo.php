<?php

namespace App\Models;

use App\Enums\EstadoOperacion;
use App\Enums\EstadoTareaTrabajo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Tarea de un mantenimiento o de un proyecto (exactamente uno de los dos; nunca independiente). */
class TareaTrabajo extends Model
{
    use SoftDeletes;

    protected $table = 'tareas_trabajo';

    protected $fillable = [];

    /** Etapa 1 (D5): sin historial de evidencias todavía, la evidencia registrada de una tarea de proyecto no se reemplaza. */
    public const EVIDENCIA_REGISTRADA = 'Esta tarea ya tiene una evidencia registrada y se conserva. Podrás agregar otra cuando exista el historial de evidencias.';

    protected function casts(): array
    {
        return ['estado' => EstadoTareaTrabajo::class, 'fecha_prevista' => 'date', 'completada_at' => 'datetime'];
    }

    /** Fase 1 (C.3): ninguna escritura deja una tarea sin entidad principal ni con las dos a la vez. */
    protected static function booted(): void
    {
        static::saving(function (TareaTrabajo $tarea): void {
            // Versión reducida: también un proyecto de infraestructura (proyecto_infraestructura_id).
            if (count(array_filter([$tarea->mantenimiento_id, $tarea->proyecto_id, $tarea->proyecto_infraestructura_id], fn ($v) => $v !== null)) !== 1) {
                throw new \LogicException('Una tarea pertenece a exactamente un mantenimiento o un proyecto.');
            }
            // Etapa 2: solo las tareas de proyecto se vinculan con una actividad M5 (de su orden central, validado al guardar).
            if ($tarea->actividad_id !== null && $tarea->proyecto_id === null) {
                throw new \LogicException('Solo una tarea de proyecto se vincula con una actividad de la orden central.');
            }
        });
    }

    public function mantenimiento(): BelongsTo
    {
        return $this->belongsTo(Mantenimiento::class);
    }

    public function proyecto(): BelongsTo
    {
        return $this->belongsTo(Proyecto::class);
    }

    public function proyectoInfraestructura(): BelongsTo
    {
        return $this->belongsTo(ProyectoInfraestructura::class, 'proyecto_infraestructura_id');
    }

    public function contratista(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'contratista_id');
    }

    /** Etapa 2 (D1): actividad M5 de la orden central del proyecto que la tarea subdivide; nula mientras sea solo planificación. */
    public function actividad(): BelongsTo
    {
        return $this->belongsTo(Actividad::class);
    }

    /** Tarea de proyecto todavía sin actividad: no podrá ejecutarse cuando rija el control de la etapa 3. */
    public function requiereVinculacion(): bool
    {
        return $this->proyecto_id !== null && $this->actividad_id === null;
    }

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    public function eliminadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'eliminado_por_id');
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    /**
     * Etapa 1 (D4, D8 del diseño): motivo por el que una tarea de proyecto no admite la ejecución ordinaria (orden
     * central finalizada o cancelada, o tarea ya completada); null si la admite. Las tareas de mantenimiento no cambian.
     */
    public function impedimentoEjecucionProyecto(?Operacion $orden = null): ?string
    {
        if ($this->proyecto_id === null) {
            return null;
        }
        $orden ??= $this->proyecto?->operacion;
        // Una relación cargada con columnas parciales (p. ej. sin `estado`) no basta: se lee el estado de la orden.
        if ($orden !== null && ! array_key_exists('estado', $orden->getAttributes())) {
            $orden = Operacion::query()->whereKey($orden->getKey())->first(['id', 'estado']);
        }
        $estadoOrden = $orden?->estado;
        if ($estadoOrden === null || $estadoOrden->terminal()) {
            return 'El proyecto está '.($estadoOrden === EstadoOperacion::Finalizada ? 'finalizado' : 'cancelado').': sus tareas solo pueden consultarse.';
        }

        return $this->estado === EstadoTareaTrabajo::Completada ? 'La tarea está completada: no se puede reabrir ni modificar desde aquí.' : null;
    }

    public function atrasada(): bool
    {
        return $this->estado !== EstadoTareaTrabajo::Completada && $this->fecha_prevista->lt(now(Operacion::ZONA)->startOfDay());
    }

    /** Operadores adicionales de la tarea (el responsable es el principal). */
    public function operadores(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'tarea_trabajo_operador')->withTimestamps();
    }

    /** Tareas que ejecuta el usuario: como responsable o como operador adicional. */
    public function scopeAsignadaA(Builder $consulta, int $usuarioId): Builder
    {
        return $consulta->where(fn ($q) => $q->where($this->qualifyColumn('responsable_id'), $usuarioId)
            ->orWhereHas('operadores', fn ($o) => $o->whereKey($usuarioId)));
    }

    public function asignadaA(User $usuario): bool
    {
        return (int) $this->responsable_id === $usuario->id || $this->operadores()->whereKey($usuario->id)->exists();
    }

    /** Tareas de mantenimientos o proyectos que el actor puede consultar. */
    public function scopeVisiblePara(Builder $consulta, User $actor): Builder
    {
        return $consulta->where(fn ($q) => $q
            ->whereHas('mantenimiento', fn ($m) => $m->visiblePara($actor))
            ->orWhereHas('proyecto', fn ($p) => $p->visiblePara($actor))
            ->orWhereHas('proyectoInfraestructura', fn ($p) => $p->visiblePara($actor))
            ->orWhere('responsable_id', $actor->id)
            ->orWhereHas('operadores', fn ($o) => $o->whereKey($actor->id)));
    }

    public function contexto(): string
    {
        return $this->mantenimiento ? 'Mantenimiento '.$this->mantenimiento->codigo
            : 'Proyecto '.($this->proyecto?->codigo ?? $this->proyectoInfraestructura?->codigo ?? '');
    }
}
