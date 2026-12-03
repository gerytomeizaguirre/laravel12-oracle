<?php

namespace App\Queries\Mantenimientos;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoOperacion;
use App\Enums\Rol;
use App\Models\Mantenimiento;
use App\Models\Proyecto;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Policies\TareaTrabajoPolicy;
use Illuminate\Support\Collection;

/**
 * Fase 2: opciones del alta de tareas desde «Tareas». Solo se ofrecen los mantenimientos abiertos y los proyectos que la
 * cuenta gestiona (las mismas Policies que crean la tarea dentro de su contenedor); el servidor lo vuelve a comprobar.
 */
class OpcionesTareaTrabajo
{
    /** @return Collection<int, Mantenimiento> */
    public function mantenimientos(User $actor): Collection
    {
        if (! $actor->can('create', Mantenimiento::class) && ! TareaTrabajoPolicy::administradorEnRevision($actor)) {
            return collect();
        }

        return Mantenimiento::query()->visiblePara($actor)
            ->whereNotIn('estado', [EstadoMantenimiento::Finalizado->value, EstadoMantenimiento::Cancelado->value])
            ->with(['activo:id,codigo,nombre,proceso_id,activo', 'activo.proceso:id,area_id'])->orderBy('codigo')
            ->get(['id', 'codigo', 'nombre', 'activo_id', 'estado', 'deleted_at'])
            ->filter(fn (Mantenimiento $m) => $actor->can('gestionarEn', [TareaTrabajo::class, $m]))->values();
    }

    /** @return Collection<int, Proyecto> */
    public function proyectos(User $actor): Collection
    {
        return Proyecto::query()->visiblePara($actor)->with('operacion:id,codigo,nombre,area_id,proceso_id,estado,supervisor_id')
            ->orderBy('codigo')->get(['id', 'codigo', 'operacion_id'])
            ->filter(fn (Proyecto $p) => $p->operacion?->estado !== EstadoOperacion::Cancelada
                && $actor->can('gestionarEn', [TareaTrabajo::class, $p]))->values();
    }

    public function puedeCrear(User $actor): bool
    {
        return $this->mantenimientos($actor)->isNotEmpty() || $this->proyectos($actor)->isNotEmpty();
    }

    /** Operadores y Supervisores activos con acceso vigente a los procesos indicados (el servidor revalida al guardar). */
    public function responsables(array $procesos): Collection
    {
        return User::query()->where('activo', true)->whereIn('rol', [Rol::Operador->value, Rol::Supervisor->value])
            ->whereHas('procesos', fn ($q) => $q->whereIn('procesos.id', $procesos ?: [0])->where('proceso_usuario.activo', true))
            ->with(['procesos' => fn ($q) => $q->where('proceso_usuario.activo', true)->select('procesos.id')])
            ->orderBy('name')->get(['id', 'name', 'rol']);
    }

    public function procesoDe(TareaTrabajo $tarea): ?int
    {
        $proceso = $tarea->mantenimiento_id !== null
            ? $tarea->mantenimiento()->withTrashed()->first()?->activo?->proceso_id
            : $tarea->proyecto?->operacion?->proceso_id;

        return $proceso === null ? null : (int) $proceso;
    }
}
