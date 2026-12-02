<?php

namespace App\Policies;

use App\Actions\Proyectos\ValidarCoordinadorProyecto;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\Rol;
use App\Enums\TipoEjecucion;
use App\Models\EntregableProyecto;
use App\Models\PresentacionEntregable;
use App\Models\User;

/**
 * M8.4 (matriz provisional, pendiente de ratificar):
 *
 * - Consultar: quien ve el proyecto. El Operador, además, solo los entregables en los que participa (asignación, aunque
 *   esté retirada; actividad M5 vinculada; presentaciones registradas o ejecutadas) o todos si coordina el proyecto.
 * - Presentar (orden en ejecución, entregable e hito vigentes): interno, el propio ejecutor apto con asignación activa o
 *   responsable de la actividad M5 vigente; externo, un registrador institucional (Supervisor que gestiona la orden, o
 *   el coordinador apto del proyecto; B-30: no el Administrador por su rol). El proveedor no tiene cuenta y nunca se simula su sesión.
 * - Verificar: el revisor designado de M5 (OperacionPolicy::revisarRecepcion: aprobador activo del área, Supervisor con
 *   proceso asignado, distinto del supervisor de la orden y de los responsables de sus actividades) que además no
 *   coordina el proyecto ni participó en ese entregable (asignado, responsable de su actividad, registrador o ejecutor
 *   de cualquiera de sus presentaciones). Ningún rol, Administrador incluido, obtiene la facultad de forma automática.
 * - Descargar evidencias: quien puede consultar el entregable.
 */
class EntregableProyectoPolicy
{
    public function view(User $actor, EntregableProyecto $entregable): bool
    {
        if (! $actor->can('view', $entregable->proyecto)) {
            return false;
        }

        return $actor->rolDefinido() !== Rol::Operador
            || (int) $entregable->proyecto->coordinador_id === $actor->id
            || $this->participa($actor, $entregable);
    }

    public function presentar(User $actor, EntregableProyecto $entregable): bool
    {
        $orden = $entregable->proyecto->operacion;
        if (! $actor->activo || ! $entregable->vigente() || ! $entregable->hito->vigente()
            || $orden->estado !== EstadoOperacion::EnEjecucion || ! $actor->can('view', $entregable->proyecto)) {
            return false;
        }
        if ($entregable->tipo_ejecucion === TipoEjecucion::Interna) {
            return ValidarCoordinadorProyecto::apto($actor, $orden)
                && ($entregable->asignaciones()->where('activa', true)->where('usuario_id', $actor->id)->exists()
                    || ($entregable->actividad !== null && $entregable->actividad->estado !== EstadoActividad::Cancelada
                        && (int) $entregable->actividad->responsable_id === $actor->id));
        }

        return $this->registraExterno($actor, $entregable);
    }

    public function verificar(User $actor, EntregableProyecto $entregable): bool
    {
        $orden = $entregable->proyecto->operacion;

        return $entregable->vigente() && $entregable->hito->vigente()
            && $orden->estado === EstadoOperacion::EnEjecucion
            && $actor->can('view', $entregable->proyecto)
            && $actor->can('revisarRecepcion', $orden)
            && (int) $entregable->proyecto->coordinador_id !== $actor->id
            && ! $this->participa($actor, $entregable);
    }

    public function descargar(User $actor, EntregableProyecto $entregable): bool
    {
        return $this->view($actor, $entregable);
    }

    /** ¿Participó el usuario en la realización de este entregable (asignación histórica, actividad o presentaciones)? */
    public function participa(User $actor, EntregableProyecto $entregable): bool
    {
        return $entregable->asignaciones()->where('usuario_id', $actor->id)->exists()
            || (int) $entregable->actividad?->responsable_id === $actor->id
            || PresentacionEntregable::query()->where('entregable_id', $entregable->id)
                ->where(fn ($q) => $q->where('registrada_por_id', $actor->id)->orWhere('ejecutor_usuario_id', $actor->id))->exists();
    }

    private function registraExterno(User $actor, EntregableProyecto $entregable): bool
    {
        $orden = $entregable->proyecto->operacion;
        if ((int) $entregable->proyecto->coordinador_id === $actor->id && ValidarCoordinadorProyecto::apto($actor, $orden)) {
            return true;
        }

        // B-30: registrar la presentación externa es un acto de ejecución; no corresponde al Administrador por su rol.
        return $actor->tienePermiso('proyectos.gestionar') && $actor->rolDefinido() === Rol::Supervisor
            && $actor->supervisaArea((int) $orden->area_id) && $orden->procesoAlAlcance($actor);
    }
}
