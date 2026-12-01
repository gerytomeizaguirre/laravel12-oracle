<?php

namespace App\Policies;

use App\Enums\EstadoActividad;
use App\Enums\EstadoAutorizacion;
use App\Enums\EstadoOperacion;
use App\Enums\Rol;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use Illuminate\Support\Facades\Gate;

/**
 * Matriz de ARQUITECTURA_SIGO.md con B-30 (D-02 §2.4): el Administrador consulta actividades e historial, pero no las crea,
 * edita, inicia, completa ni aporta seguimiento por su rol; Supervisor crea, asigna y supervisa
 * actividades y tareas en sus áreas a cargo; Operador actualiza avance, tareas y evidencias de sus
 * actividades sin reasignarlas; Auditor consulta actividades de operaciones autorizadas. Las reglas de negocio que dependen del estado
 * de la operación o del avance se comprueban en las acciones con mensajes explicativos.
 */
class ActividadPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('actividades.consultar');
    }

    /** Mismo criterio que Actividad::scopeVisiblePara: un ID ajeno nunca da acceso. */
    public function view(User $actor, Actividad $actividad): bool
    {
        return match ($actor->tienePermiso('actividades.consultar') ? $actor->rolDefinido() : null) {
            Rol::Administrador => true,
            Rol::Auditor => Gate::forUser($actor)
                ->allows('view', $actividad->operacion),
            Rol::Supervisor => ($actor->supervisaArea((int) $actividad->operacion->area_id)
                || (int) $actividad->operacion->supervisor_id === $actor->id) && $actividad->operacion->procesoAlAlcance($actor),
            Rol::Operador => $actividad->esResponsable($actor),
            default => false,
        };
    }

    /**
     * Sin operación: si la cuenta puede crear actividades en alguna operación (menú y botón).
     * Con operación: debe gestionarla y la operación debe admitir actividades nuevas.
     */
    public function create(User $actor, ?Operacion $operacion = null): bool
    {
        if (! $actor->tienePermiso('actividades.gestionar')) {
            return false;
        }
        if ($operacion === null) {
            return $actor->rolDefinido() === Rol::Supervisor
                && $actor->areasSupervisadas()->where('areas.activo', true)->exists();
        }

        return self::admiteActividades($operacion) && $this->gestiona($actor, $operacion);
    }

    /** Operaciones terminales o en revisión no reciben actividades nuevas. */
    public static function admiteActividades(Operacion $operacion): bool
    {
        return ! $operacion->estado->terminal() && $operacion->estado !== EstadoOperacion::EnRevision;
    }

    /** Edición, reasignación, gestión de tareas y cancelación: Supervisor del área (B-30: no el Administrador), nunca el operador. */
    public function update(User $actor, Actividad $actividad): bool
    {
        return $this->editable($actividad) && $this->gestiona($actor, $actividad->operacion);
    }

    public function cancelar(User $actor, Actividad $actividad): bool
    {
        return $this->update($actor, $actividad);
    }

    /** M9.4: repetir la cancelación de una actividad ya cancelada (sin efectos) solo para quien gestiona su orden. */
    public function confirmarCancelacion(User $actor, Actividad $actividad): bool
    {
        return $actividad->estado === EstadoActividad::Cancelada && $this->gestiona($actor, $actividad->operacion);
    }

    public function gestionarTareas(User $actor, Actividad $actividad): bool
    {
        return $this->update($actor, $actividad);
    }

    /** Iniciar: el responsable o quien gestiona la operación. */
    public function iniciar(User $actor, Actividad $actividad): bool
    {
        return $actividad->estado === EstadoActividad::Pendiente && $this->editable($actividad)
            && ($this->ejecuta($actor, $actividad) || $this->gestiona($actor, $actividad->operacion));
    }

    /** Completar: el responsable o quien gestiona; la acción exige 100 % y ninguna tarea pendiente. */
    public function completar(User $actor, Actividad $actividad): bool
    {
        return $actividad->estado === EstadoActividad::EnEjecucion && $this->editable($actividad)
            && ($this->ejecuta($actor, $actividad) || $this->gestiona($actor, $actividad->operacion));
    }

    /** Avance manual y tareas: el responsable de la actividad, con la actividad en ejecución. */
    public function actualizarAvance(User $actor, Actividad $actividad): bool
    {
        return $actividad->estado === EstadoActividad::EnEjecucion && $this->editable($actividad)
            && $this->ejecuta($actor, $actividad);
    }

    public function completarTareas(User $actor, Actividad $actividad): bool
    {
        return $this->actualizarAvance($actor, $actividad);
    }

    /** Notas y evidencias: el responsable o quien gestiona, mientras la actividad no sea terminal. */
    public function agregarSeguimiento(User $actor, Actividad $actividad): bool
    {
        return $this->editable($actividad)
            && ($this->ejecuta($actor, $actividad) || $this->gestiona($actor, $actividad->operacion));
    }

    /** Evidencia adicional sin reabrir ni modificar el alcance de una actividad completada. */
    public function agregarEvidencia(User $actor, Actividad $actividad): bool
    {
        if ($actividad->estado !== EstadoActividad::Completada) {
            return $this->agregarSeguimiento($actor, $actividad);
        }
        $orden = $actividad->operacion;
        if ($orden->estado !== EstadoOperacion::EnEjecucion
            || ! $orden->procesoAlAlcance($actor)
            || ! ($this->ejecuta($actor, $actividad) || $this->gestiona($actor, $orden))
            || app(AutorizacionOrden::class)->estado($orden) !== EstadoAutorizacion::Aprobada
            || $orden->recepciones()->where('estado', 'pendiente')->exists()) {
            return false;
        }
        // La última transición debe ser una corrección explícita desde revisión, con motivo.
        $transicion = $orden->transiciones()->latest('id')->first();

        return $transicion !== null
            && $transicion->estado_anterior === EstadoOperacion::EnRevision
            && $transicion->estado_nuevo === EstadoOperacion::EnEjecucion
            && trim((string) $transicion->motivo) !== '';
    }

    /** Bitácora de la actividad: Administrador y Auditor en su alcance de consulta; Supervisor en su alcance de gestión. */
    public function verHistorial(User $actor, Actividad $actividad): bool
    {
        return (in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor], true)
                && $this->view($actor, $actividad))
            || $this->gestiona($actor, $actividad->operacion);
    }

    private function editable(Actividad $actividad): bool
    {
        return ! $actividad->estado->terminal() && ! $actividad->operacion->estado->terminal();
    }

    private function ejecuta(User $actor, Actividad $actividad): bool
    {
        return $actor->tienePermiso('actividades.ejecutar') && $actividad->esResponsable($actor);
    }

    /** B-30: gestión operativa solo del Supervisor del área con acceso al proceso. */
    private function gestiona(User $actor, Operacion $operacion): bool
    {
        return match ($actor->tienePermiso('actividades.gestionar') ? $actor->rolDefinido() : null) {
            Rol::Supervisor => $actor->supervisaArea((int) $operacion->area_id) && $operacion->procesoAlAlcance($actor),
            default => false,
        };
    }
}
