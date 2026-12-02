<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Recurso;
use App\Models\User;

/**
 * Matriz de ARQUITECTURA_SIGO.md: Administrador administra global; Supervisor registra recursos y
 * gestiona reservas de los recursos de sus áreas a cargo; Operador consulta los vinculados a sus
 * actividades; Auditor consulta recursos de sus procesos asignados. Las reglas de disponibilidad y estado se comprueban en las acciones.
 *
 * M9.1: si el recurso tiene proceso, el Supervisor además necesita asignación explícita vigente a ese
 * proceso para verlo o gestionarlo. Un recurso inactivo conserva consulta e historial, pero no se edita,
 * no se reserva ni vuelve a inactivarse.
 *
 * B-30/B-17 en M9 (decisión 5; D-02 §2.4; D-12 §3.4 y §4): el Administrador no registra ni actualiza recursos físicos,
 * no reserva, no aprueba préstamos, no registra entregas ni devoluciones y no declara bajas, daños ni cambios de
 * disponibilidad. gestiona() queda para el Supervisor del área custodia con acceso al proceso. El Administrador
 * conserva la consulta, la bitácora y asignarCustodia(): asignar o cambiar el área custodia (con el proceso, subárea y
 * activo que deban acompañarla) como acto administrativo; ActualizarRecurso rechaza cualquier otro dato en ese acto.
 */
class RecursoPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('recursos.consultar');
    }

    /** Mismo criterio que Recurso::scopeVisiblePara: conocer el ID no da acceso. */
    public function view(User $actor, Recurso $recurso): bool
    {
        return match ($actor->tienePermiso('recursos.consultar') ? $actor->rolDefinido() : null) {
            Rol::Administrador => true,
            Rol::Auditor => $recurso->proceso_id !== null && $actor->tieneProcesoAsignado((int) $recurso->proceso_id),
            Rol::Supervisor => $actor->supervisaArea((int) $recurso->area_id) && $recurso->procesoAlAlcance($actor),
            Rol::Operador => $recurso->reservas()->whereHas('actividad', fn ($q) => $q->where('responsable_id', $actor->id))->exists(),
            default => false,
        };
    }

    /** Registrar: Supervisor con al menos un área activa a cargo (B-30: nunca el Administrador por su rol). */
    public function create(User $actor): bool
    {
        return $actor->tienePermiso('recursos.gestionar') && $actor->rolDefinido() === Rol::Supervisor
            && $actor->areasSupervisadas()->where('areas.activo', true)->exists();
    }

    /**
     * Abrir la edición: el Supervisor que gestiona el recurso, o el Administrador para el acto de custodia. Qué datos
     * puede cambiar cada uno lo decide ActualizarRecurso (gestiona() o solo el contexto de custodia).
     */
    public function update(User $actor, Recurso $recurso): bool
    {
        return ! $recurso->inactivo() && ($this->gestiona($actor, $recurso) || $this->asignarCustodia($actor, $recurso));
    }

    /** D-12 §3.4: asignar o cambiar el área custodia es un acto administrativo del Administrador. */
    public function asignarCustodia(User $actor, Recurso $recurso): bool
    {
        return ! $recurso->inactivo() && $actor->tienePermiso('recursos.custodia');
    }

    /** M9.1: inactivación controlada con motivo; la acción revalida compromisos con filas bloqueadas. */
    public function inactivar(User $actor, Recurso $recurso): bool
    {
        return ! $recurso->inactivo() && $this->gestiona($actor, $recurso);
    }

    /** Reservar el recurso para una operación de su área; la acción comprueba estado y disponibilidad. */
    public function reservar(User $actor, Recurso $recurso): bool
    {
        return ! $recurso->inactivo() && $this->gestiona($actor, $recurso);
    }

    /** Bitácora del recurso: Auditor en sus procesos asignados, Administrador (consulta) y el Supervisor que lo gestiona. */
    public function verHistorial(User $actor, Recurso $recurso): bool
    {
        return ($this->view($actor, $recurso) && in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor], true))
            || $this->gestiona($actor, $recurso);
    }

    /**
     * Gestión operativa (B-30): reservar, entregar, devolver, liberar, cancelar, inactivar y cambiar la disponibilidad.
     * Solo el Supervisor del área custodia con acceso al proceso; nunca el Administrador por su rol.
     */
    public function gestiona(User $actor, Recurso $recurso): bool
    {
        return $actor->tienePermiso('recursos.gestionar') && $actor->rolDefinido() === Rol::Supervisor
            && $actor->supervisaArea((int) $recurso->area_id) && $recurso->procesoAlAlcance($actor);
    }
}
