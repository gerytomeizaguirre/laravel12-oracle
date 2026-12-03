<?php

namespace App\Policies;

use App\Enums\EstadoOperacion;
use App\Enums\ModalidadProyecto;
use App\Enums\Rol;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\User;
use App\Support\RevisionAsesor;

/**
 * M8.1:
 * - Administrador: consulta todos (ficha administrativa). B-30 (decisión 5): no registra, edita, planifica ni consulta el
 *   historial de gestión de proyectos por su rol; no aprueba nada (las autorizaciones son de M5).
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
        return ($actor->tienePermiso('proyectos.gestionar') && $actor->can('create', Operacion::class))
            || RevisionAsesor::administrador($actor, 'proyectos');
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
     * borrador y gestión del proyecto. Después de planificar no hay cambios silenciosos.
     */
    public function planificar(User $actor, Proyecto $proyecto): bool
    {
        return $this->update($actor, $proyecto);
    }

    /**
     * Fase 2: registrar o corregir la justificación de la ejecución mixta. Quien gestiona el proyecto, solo en un
     * proyecto mixto y antes de iniciar la ejecución (borrador o planificada): así un proyecto mixto histórico que ya
     * se planificó sin justificación puede completarla sin reabrir el resto de la ficha. Después queda protegida.
     */
    public function justificar(User $actor, Proyecto $proyecto): bool
    {
        return $proyecto->modalidad === ModalidadProyecto::Mixta
            && in_array($proyecto->operacion->estado, [EstadoOperacion::Borrador, EstadoOperacion::Planificada], true)
            && $this->gestiona($actor, $proyecto);
    }

    /**
     * Obra del proyecto (tareas de trabajo, ubicación prevista, movimientos del presupuesto anual del área e
     * infraestructura resultante): el Supervisor que gestiona el proyecto, en cualquier estado salvo cancelado.
     */
    public function gestionarObra(User $actor, Proyecto $proyecto): bool
    {
        return $proyecto->operacion !== null && $proyecto->operacion->estado !== EstadoOperacion::Cancelada && $this->gestiona($actor, $proyecto);
    }

    /**
     * Historial de versiones y de auditoría del proyecto. Consultarlo no es gestionar: el Administrador lo conserva como
     * en la bitácora de órdenes (OperacionPolicy::verHistorial), con la proyección sin importes de B-24.
     */
    public function verHistorial(User $actor, Proyecto $proyecto): bool
    {
        return (in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor], true)
                && $this->view($actor, $proyecto))
            || $this->gestiona($actor, $proyecto);
    }

    /** Cancelar el proyecto = cancelar su orden central (mismas reglas y efectos de CambiarEstadoOperacion). */
    public function cancelar(User $actor, Proyecto $proyecto): bool
    {
        $orden = $proyecto->operacion;

        return $orden !== null && $orden->estado->puedePasarA(EstadoOperacion::Cancelada) && $actor->can('cambiarEstado', $orden);
    }

    private function gestiona(User $actor, Proyecto $proyecto): bool
    {
        $orden = $proyecto->operacion;
        if (RevisionAsesor::administrador($actor, 'proyectos')) {
            return $orden !== null;
        }

        // B-30: solo el Supervisor del área con el proceso asignado gestiona el proyecto.
        return $actor->tienePermiso('proyectos.gestionar') && $actor->rolDefinido() === Rol::Supervisor
            && $actor->supervisaArea((int) $orden->area_id) && $orden->procesoAlAlcance($actor);
    }
}
