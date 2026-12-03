<?php

namespace App\Policies;

use App\Enums\EstadoTareaTrabajo;
use App\Models\TareaTrabajo;
use App\Models\User;

/** Tareas de mantenimientos o proyectos: las gestiona quien gestiona su contenedor; las actualiza su responsable. */
class TareaTrabajoPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->puedeAcceder();
    }

    public function view(User $actor, TareaTrabajo $tarea): bool
    {
        return TareaTrabajo::withTrashed()->visiblePara($actor)->whereKey($tarea->id)->exists();
    }

    /** Gestión: crear, reasignar, eliminar y restaurar (Supervisor del mantenimiento o del proyecto). */
    public function gestionar(User $actor, TareaTrabajo $tarea): bool
    {
        if ($tarea->mantenimiento_id !== null) {
            $mantenimiento = $tarea->mantenimiento()->withTrashed()->first();

            return $mantenimiento !== null && $actor->can('update', $mantenimiento);
        }

        return $tarea->proyecto !== null && $actor->can('gestionarObra', $tarea->proyecto);
    }

    /** Avance: el responsable de la tarea o quien la gestiona, mientras no esté eliminada. */
    public function avanzar(User $actor, TareaTrabajo $tarea): bool
    {
        if ($tarea->trashed() || ! $actor->puedeAcceder()) {
            return false;
        }
        if ($tarea->mantenimiento_id !== null && $tarea->mantenimiento()->withTrashed()->first()?->estado->cerrado()) {
            return false;
        }

        return (int) $tarea->responsable_id === $actor->id || $this->gestionar($actor, $tarea);
    }

    /**
     * Fase 2: editar nombre y fecha prevista. Quien gestiona el contenedor, mientras la tarea no esté eliminada ni
     * completada y su mantenimiento siga abierto (una tarea ejecutada conserva lo que se registró).
     */
    public function update(User $actor, TareaTrabajo $tarea): bool
    {
        if ($tarea->trashed() || $tarea->estado === EstadoTareaTrabajo::Completada) {
            return false;
        }
        if ($tarea->mantenimiento_id !== null && $tarea->mantenimiento()->withTrashed()->first()?->estado->cerrado()) {
            return false;
        }

        return $this->gestionar($actor, $tarea);
    }

    /** Eliminación lógica: no las completadas (ejecutadas), que conservan la trazabilidad. */
    public function delete(User $actor, TareaTrabajo $tarea): bool
    {
        return ! $tarea->trashed() && $tarea->estado !== EstadoTareaTrabajo::Completada && $this->gestionar($actor, $tarea);
    }

    public function restore(User $actor, TareaTrabajo $tarea): bool
    {
        return $tarea->trashed() && $this->gestionar($actor, $tarea);
    }
}
