<?php

namespace App\Policies;

use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\Rol;
use App\Models\Operacion;
use App\Models\RevisionIntervencion;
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

    /** M9.4: repetir la cancelación de una orden ya cancelada (sin efectos) solo para quien la gestiona. */
    public function confirmarCancelacion(User $actor, Operacion $operacion): bool
    {
        return $operacion->estado === EstadoOperacion::Cancelada && $this->gestiona($actor, $operacion);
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

    /** M5.4: solicitar la recepción técnica lo hace quien gestiona la orden en ejecución; la acción revisa los requisitos. */
    public function solicitarRecepcion(User $actor, Operacion $operacion): bool
    {
        return $operacion->estado === EstadoOperacion::EnEjecucion && $this->gestiona($actor, $operacion);
    }

    /**
     * M6.3 (regla provisional): registrar o corregir la intervención técnica de la orden. Solo durante la ejecución
     * (antes de pedir la recepción o tras una devolución) y solo el Operador activo responsable de una actividad
     * vigente de la orden, con acceso al proceso: quien ejecuta registra, el supervisor solicita la recepción y un
     * aprobador distinto la decide. Supervisor, Administrador y Auditor no registran (ningún privilegio automático).
     * La acción comprueba además la autorización técnica vigente con la orden bloqueada.
     */
    public function registrarIntervencion(User $actor, Operacion $operacion): bool
    {
        return $operacion->estado === EstadoOperacion::EnEjecucion && $this->participaEnIntervencion($actor, $operacion);
    }

    /** Participación en el trabajo sin depender del estado (la usa la petición para explicar en lugar de responder 403). */
    public function participaEnIntervencion(User $actor, Operacion $operacion): bool
    {
        return (bool) $actor->activo
            && $actor->rolDefinido() === Rol::Operador
            && $actor->tienePermiso('actividades.ejecutar')
            && $operacion->procesoAlAlcance($actor)
            && $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)->where('responsable_id', $actor->id)->exists();
    }

    /**
     * M5.4: declarar la conformidad (regla provisional; D-07 pendiente de ratificación institucional). Reutiliza la
     * designación de aprobadores técnicos de M5.3 con la misma separación de funciones:
     * - cuenta activa con permiso operaciones.autorizar (ser Administrador no concede la conformidad);
     * - aprobador designado vigente del área, que la sigue supervisando, y con acceso al proceso de la orden;
     * - no es el supervisor a cargo ni responsable de una actividad de la orden (no certifica su propio trabajo).
     * La separación respecto de quien solicitó la recepción se comprueba en DecidirRecepcion.
     */
    public function decidirRecepcion(User $actor, Operacion $operacion): bool
    {
        return $operacion->estado === EstadoOperacion::EnRevision && $this->revisarRecepcion($actor, $operacion);
    }

    /**
     * Facultad de revisor sobre la orden, sin depender de su estado: la usa la petición, para que quien llega tarde
     * a una recepción ya resuelta reciba una explicación en lugar de un 403. La acción exige además decidirRecepcion.
     */
    public function revisarRecepcion(User $actor, Operacion $operacion): bool
    {
        return ! $operacion->estado->terminal()
            && (bool) $actor->activo
            && $actor->tienePermiso('operaciones.autorizar')
            && $actor->supervisaArea((int) $operacion->area_id)
            && $actor->esAprobadorDeArea((int) $operacion->area_id)
            && $operacion->procesoAlAlcance($actor)
            && (int) $operacion->supervisor_id !== $actor->id
            && ! $operacion->actividades()->where('responsable_id', $actor->id)->exists()
            // M6.3: quien registró o corrigió la intervención técnica no certifica ese trabajo, aunque luego deje
            // de ser responsable de la actividad.
            && ! RevisionIntervencion::query()->where('autor_id', $actor->id)
                ->whereIn('intervencion_mantenimiento_id', $operacion->intervencion()->select('id'))->exists();
    }

    /**
     * M10.1: consultar el presupuesto de la orden exige poder consultar la orden y el permiso de presupuestos
     * (Administrador y Auditor: todas; Supervisor: su alcance; Operador: no consulta importes).
     */
    public function verPresupuesto(User $actor, Operacion $operacion): bool
    {
        return $actor->tienePermiso('presupuestos.consultar') && $this->view($actor, $operacion);
    }

    /**
     * M10.1: preparar, versionar y presentar el presupuesto. Orden no terminal; Administrador o Supervisor del área
     * con el proceso asignado. Decidirlo no forma parte de esta facultad: usa decidirAutorizacion (aprobador
     * designado, sin aprobar el propio trabajo) y DecidirAutorizacion impide decidir la solicitud propia.
     */
    public function gestionarPresupuesto(User $actor, Operacion $operacion): bool
    {
        if ($operacion->estado->terminal() || ! $actor->tienePermiso('presupuestos.gestionar')) {
            return false;
        }

        return match ($actor->rolDefinido()) {
            Rol::Administrador => true,
            Rol::Supervisor => $actor->supervisaArea((int) $operacion->area_id) && $operacion->procesoAlAlcance($actor),
            default => false,
        };
    }

    /**
     * M10.5: confirmar, devolver o rechazar un cierre financiero. No se concede a nadie: la facultad institucional no
     * está definida (D-04/D-05). Ni el Administrador ni el aprobador técnico (decidirAutorizacion) la tienen por su rol.
     */
    public function decidirCierreFinanciero(User $actor, Operacion $operacion): bool
    {
        return false;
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
