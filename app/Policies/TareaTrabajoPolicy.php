<?php

namespace App\Policies;

use App\Enums\EstadoOperacion;
use App\Enums\EstadoProyectoInfraestructura;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Models\Mantenimiento;
use App\Models\Proyecto;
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
        // Versión reducida: tareas de un proyecto de infraestructura, las gestiona su Supervisor mientras está abierto.
        if ($tarea->proyecto_infraestructura_id !== null) {
            $proyecto = $tarea->proyectoInfraestructura;

            return $proyecto !== null && ! $proyecto->estado->terminal() && $actor->puedeAcceder() && (int) $proyecto->supervisor_id === $actor->id;
        }
        $contenedor = $tarea->mantenimiento_id !== null ? $tarea->mantenimiento()->withTrashed()->first() : $tarea->proyecto;

        return $contenedor !== null && $this->gestionarEn($actor, $contenedor);
    }

    /**
     * Crear o gestionar tareas dentro de un mantenimiento o proyecto: quien gestiona el contenedor (B-30) y, mientras dure
     * la revisión del asesor (config/revision.php), también el Administrador activo.
     */
    public function gestionarEn(User $actor, Mantenimiento|Proyecto $contenedor): bool
    {
        if (self::administradorEnRevision($actor)) {
            return $contenedor instanceof Mantenimiento
                ? ! $contenedor->trashed() && ! $contenedor->estado->cerrado()
                : $contenedor->operacion !== null && $contenedor->operacion->estado !== EstadoOperacion::Cancelada;
        }

        return $contenedor instanceof Mantenimiento ? $actor->can('update', $contenedor) : $actor->can('gestionarObra', $contenedor);
    }

    public static function administradorEnRevision(User $actor): bool
    {
        return config('revision.administrador_gestiona_tareas') === true && $actor->rolDefinido() === Rol::Administrador
            && $actor->puedeAcceder();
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
        // Etapa 1: proyecto con la orden central finalizada o cancelada, o tarea completada: solo consulta.
        if ($tarea->impedimentoEjecucionProyecto() !== null) {
            return false;
        }
        // Versión reducida: en un proyecto de infraestructura, el avance se registra con el proyecto en ejecución.
        if ($tarea->proyecto_infraestructura_id !== null
            && $tarea->proyectoInfraestructura?->estado !== EstadoProyectoInfraestructura::EnEjecucion) {
            return false;
        }

        return $tarea->asignadaA($actor) || $this->gestionar($actor, $tarea);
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
