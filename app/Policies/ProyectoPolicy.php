<?php

namespace App\Policies;

use App\Enums\EstadoOperacion;
use App\Enums\Rol;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\User;

/**
 * M8.1, matriz provisional (pendiente de ratificación institucional):
 * - Administrador: registra y edita proyectos; consulta todos. No aprueba nada por serlo (las autorizaciones son de M5).
 * - Supervisor: registra en procesos asignados de sus áreas a cargo; consulta los de sus áreas, los que supervisa
 *   y los que coordina (con asignación vigente al proceso); edita los de sus áreas a cargo.
 * - Operador: solo consulta los proyectos que coordina o en los que tiene una asignación interna activa (M8.3), con
 *   asignación vigente al proceso. No registra, edita ni planifica.
 * - Auditor: consulta proyectos de procesos asignados e historial; nunca modifica.
 *
 * Cada permiso se evalúa por sí mismo: poder ver la orden central no da acceso al proyecto, ni a la inversa.
 */
class ProyectoPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('proyectos.consultar');
    }

    /** Mismo criterio que Proyecto::scopeVisiblePara. */
    public function view(User $actor, Proyecto $proyecto): bool
    {
        $orden = $proyecto->operacion;

        return match ($actor->tienePermiso('proyectos.consultar') ? $actor->rolDefinido() : null) {
            Rol::Administrador => true,
            Rol::Auditor => $orden->procesoAlAlcance($actor),
            Rol::Supervisor => ($actor->supervisaArea((int) $orden->area_id) || (int) $orden->supervisor_id === $actor->id
                || (int) $proyecto->coordinador_id === $actor->id || $proyecto->tieneEjecutorInterno($actor)) && $orden->procesoAlAlcance($actor),
            Rol::Operador => ((int) $proyecto->coordinador_id === $actor->id || $proyecto->tieneEjecutorInterno($actor)) && $orden->procesoAlAlcance($actor),
            default => false,
        };
    }

    /** Además debe poder crear la orden central (mismas reglas de área a cargo de M5). */
    public function create(User $actor): bool
    {
        return $actor->tienePermiso('proyectos.gestionar') && $actor->can('create', Operacion::class);
    }

    /**
     * Solo con la orden central en borrador: planificada o autorizada, el alcance queda protegido hasta que exista un
     * flujo de reautorización (no implementado en M8.1).
     */
    public function update(User $actor, Proyecto $proyecto): bool
    {
        return $proyecto->operacion->estado === EstadoOperacion::Borrador && $this->gestiona($actor, $proyecto);
    }

    /**
     * M8.3: planificar hitos, entregables y asignaciones. Mismas condiciones que editar la ficha: orden central en
     * borrador y gestión del proyecto. Después de planificar no hay cambios silenciosos, tampoco para el Administrador.
     */
    public function planificar(User $actor, Proyecto $proyecto): bool
    {
        return $this->update($actor, $proyecto);
    }

    /** Historial de versiones y de auditoría del proyecto. */
    public function verHistorial(User $actor, Proyecto $proyecto): bool
    {
        return ($actor->rolDefinido() === Rol::Auditor
                && $this->view($actor, $proyecto))
            || $this->gestiona($actor, $proyecto);
    }

    private function gestiona(User $actor, Proyecto $proyecto): bool
    {
        $orden = $proyecto->operacion;

        return match ($actor->tienePermiso('proyectos.gestionar') ? $actor->rolDefinido() : null) {
            Rol::Administrador => true,
            Rol::Supervisor => $actor->supervisaArea((int) $orden->area_id) && $orden->procesoAlAlcance($actor),
            default => false,
        };
    }
}
