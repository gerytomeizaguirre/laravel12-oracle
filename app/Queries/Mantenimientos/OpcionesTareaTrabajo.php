<?php

namespace App\Queries\Mantenimientos;

use App\Enums\EstadoMantenimiento;
use App\Enums\Rol;
use App\Models\Mantenimiento;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Policies\TareaTrabajoPolicy;
use App\Support\Organizacion\AlcanceInfraestructura;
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
            ->with(['activo:id,codigo,nombre,infraestructura_id,activo'])->orderBy('codigo')
            ->get(['id', 'codigo', 'nombre', 'activo_id', 'estado', 'deleted_at'])
            ->filter(fn (Mantenimiento $m) => $actor->can('gestionarEn', [TareaTrabajo::class, $m]))->values();
    }

    public function puedeCrear(User $actor): bool
    {
        return $this->mantenimientos($actor)->isNotEmpty();
    }

    /**
     * Operadores que trabajan en las infraestructuras indicadas (asignados por el Administrador) y sus Supervisores en funciones;
     * cada uno lleva `infraestructuras_trabajo` para acotar el selector en el formulario. El servidor revalida al guardar.
     *
     * @param  list<int>  $infraestructuras
     * @return Collection<int, User>
     */
    public function responsables(array $infraestructuras, Rol $rol = Rol::Operador): Collection
    {
        $alcance = app(AlcanceInfraestructura::class);
        $ids = array_values(array_unique(array_map('intval', $infraestructuras)));
        if ($ids === []) {
            return collect();
        }

        // Ajuste del asesor: las tareas las ejecutan operadores; el encargado de un mantenimiento es un Supervisor.
        return User::query()->where('activo', true)->where('rol', $rol->value)->orderBy('name')->get()
            ->map(function (User $u) use ($alcance, $ids) {
                $propias = $u->rolDefinido() === Rol::Operador ? $alcance->deTrabajo($u) : $alcance->gestionadas($u);

                return $u->setAttribute('infraestructuras_trabajo', array_values(array_intersect($propias, $ids)));
            })
            ->filter(fn (User $u) => $u->infraestructuras_trabajo !== [])->values();
    }

    public function infraestructuraDe(TareaTrabajo $tarea): ?int
    {
        $infraestructura = $tarea->mantenimiento_id !== null
            ? $tarea->mantenimiento()->withTrashed()->first()?->activo?->infraestructura_id
            : null;

        return $infraestructura === null ? null : (int) $infraestructura;
    }
}
