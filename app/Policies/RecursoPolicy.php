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
 * B-30 en M9 (D-02 §2.4; D-12 §3.4 y §4): el Administrador no registra movimientos operativos ni declara bajas por su rol.
 * gestiona() (reservar, entregar, devolver, liberar, cancelar, inactivar y cambiar la disponibilidad) queda para el
 * Supervisor del área custodia con acceso al proceso. administra() conserva al Administrador para el alta, los datos
 * descriptivos, la asignación del área custodia y la bitácora, mientras D-12 §3.4 no se ratifique.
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

    /** Registrar: Administrador, o Supervisor con al menos un área activa a cargo. */
    public function create(User $actor): bool
    {
        return $actor->tienePermiso('recursos.gestionar')
            && ($actor->rolDefinido() === Rol::Administrador || $actor->areasSupervisadas()->where('areas.activo', true)->exists());
    }

    /** Datos del recurso y área custodia; el cambio de disponibilidad exige además gestiona() (ActualizarRecurso). */
    public function update(User $actor, Recurso $recurso): bool
    {
        return ! $recurso->inactivo() && $this->administra($actor, $recurso);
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

    /** Bitácora del recurso: Auditor en sus procesos asignados; Administrador y Supervisor en su alcance de administración. */
    public function verHistorial(User $actor, Recurso $recurso): bool
    {
        return ($this->view($actor, $recurso) && $actor->rolDefinido() === Rol::Auditor)
            || $this->administra($actor, $recurso);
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

    /** Administración no operativa: Administrador global (D-12 §3.4 pendiente) o quien gestiona el recurso. */
    private function administra(User $actor, Recurso $recurso): bool
    {
        return ($actor->tienePermiso('recursos.gestionar') && $actor->rolDefinido() === Rol::Administrador)
            || $this->gestiona($actor, $recurso);
    }
}
