<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Operacion;
use App\Models\User;

/**
 * Matriz de ARQUITECTURA_SIGO.md: Administrador gestiona global; Supervisor crea, planifica y cierra
 * en sus áreas a cargo; Operador consulta las vinculadas a sus asignaciones; Auditor consulta global.
 * M5.2: en órdenes con proceso, el Supervisor necesita además asignación vigente al proceso.
 */
class OperacionPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('operaciones.consultar');
    }

    /** Mismo criterio que Operacion::scopeVisiblePara: un ID ajeno nunca da acceso. */
    public function view(User $actor, Operacion $operacion): bool
    {
        return match ($actor->tienePermiso('operaciones.consultar') ? $actor->rolDefinido() : null) {
            Rol::Administrador, Rol::Auditor => true,
            // M5.2: con proceso, además, asignación explícita vigente a ese proceso.
            Rol::Supervisor => ($actor->supervisaArea((int) $operacion->area_id) || (int) $operacion->supervisor_id === $actor->id)
                && $operacion->procesoAlAlcance($actor),
            // Operador: solo operaciones con actividades de las que es o fue responsable; nunca toda su área.
            Rol::Operador => $operacion->actividades()->where('responsable_id', $actor->id)->exists(),
            default => false,
        };
    }

    /** Administrador, o Supervisor con al menos un área activa a cargo. */
    public function create(User $actor): bool
    {
        if (! $actor->tienePermiso('operaciones.gestionar')) {
            return false;
        }

        return $actor->rolDefinido() === Rol::Administrador
            || $actor->areasSupervisadas()->where('areas.activo', true)->exists();
    }

    /** Edición ordinaria: solo estados no terminales y solo quien gestiona el área de la operación. */
    public function update(User $actor, Operacion $operacion): bool
    {
        return ! $operacion->estado->terminal() && $this->gestiona($actor, $operacion);
    }

    public function cambiarEstado(User $actor, Operacion $operacion): bool
    {
        return ! $operacion->estado->terminal() && $this->gestiona($actor, $operacion);
    }

    /** Bitácora de la operación: Administrador y Auditor global; Supervisor en su alcance de gestión. */
    public function verHistorial(User $actor, Operacion $operacion): bool
    {
        return ($actor->tienePermiso('operaciones.consultar') && $actor->rolDefinido() === Rol::Auditor)
            || $this->gestiona($actor, $operacion);
    }

    /** M5.3: enviar a autorización (o reenviar) lo hace quien gestiona la orden; la acción revisa estado y planificación. */
    public function solicitarAutorizacion(User $actor, Operacion $operacion): bool
    {
        return ! $operacion->estado->terminal() && $this->gestiona($actor, $operacion);
    }

    /**
     * M5.3: decidir una autorización técnica exige, todo a la vez (D-04 sigue pendiente; ninguna excepción definida):
     * - permiso operaciones.autorizar (solo Supervisor: ser Administrador no aprueba automáticamente);
     * - designación vigente como aprobador del área y seguir siendo su supervisor;
     * - acceso al proceso de la orden (M5.2);
     * - no ser el supervisor a cargo ni responsable de una actividad de la orden (no aprobar el propio trabajo).
     * La separación respecto del solicitante se comprueba en DecidirAutorizacion, que conoce la solicitud.
     */
    public function decidirAutorizacion(User $actor, Operacion $operacion): bool
    {
        return ! $operacion->estado->terminal()
            && $actor->tienePermiso('operaciones.autorizar')
            && $actor->supervisaArea((int) $operacion->area_id)
            && $actor->esAprobadorDeArea((int) $operacion->area_id)
            && $operacion->procesoAlAlcance($actor)
            && (int) $operacion->supervisor_id !== $actor->id
            && ! $operacion->actividades()->where('responsable_id', $actor->id)->exists();
    }

    private function gestiona(User $actor, Operacion $operacion): bool
    {
        return match ($actor->tienePermiso('operaciones.gestionar') ? $actor->rolDefinido() : null) {
            Rol::Administrador => true,
            Rol::Supervisor => $actor->supervisaArea((int) $operacion->area_id) && $operacion->procesoAlAlcance($actor),
            default => false,
        };
    }
}
