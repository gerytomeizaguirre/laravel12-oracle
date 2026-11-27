<?php

namespace App\Actions\Actividades;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Recursos\ValidarReservasEnPeriodo;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Actividad;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ActualizarActividad
{
    /** Cambios cuyo antes/después se audita; nombre y descripción solo como campo modificado. */
    private const CON_VALORES = ['responsable_id', 'prioridad', 'fecha_inicio', 'fecha_limite'];

    public function __construct(
        private RegistrarAuditoria $auditoria,
        private ValidarAsignacionActividad $validar,
        private BloquearActividad $bloquear,
        private ValidarReservasEnPeriodo $reservas,
        private NotificarEvento $notificar,
    ) {}

    /**
     * Las actividades terminales no se editan (ActividadPolicy::update). Cambiar fechas en ejecución
     * exige motivo; en pendiente es opcional. Cada cambio de fechas queda en actividad_reprogramaciones.
     *
     * @param  array{nombre: string, descripcion: string, responsable_id: int, prioridad: string, fecha_inicio: string, fecha_limite: string}  $datos
     */
    public function ejecutar(User $actor, Actividad $actividad, array $datos, ?string $motivoReprogramacion = null): Actividad
    {
        return DB::transaction(function () use ($actor, $actividad, $datos, $motivoReprogramacion) {
            $actividad = ($this->bloquear)($actividad);
            Gate::forUser($actor)->authorize('update', $actividad);

            if ($datos['responsable_id'] !== (int) $actividad->responsable_id) {
                $this->validar->responsable($actividad->operacion, $datos['responsable_id']);
            }

            $actividad->forceFill([
                'nombre' => $datos['nombre'],
                'descripcion' => $datos['descripcion'],
                'responsable_id' => $datos['responsable_id'],
                'prioridad' => $datos['prioridad'],
                'fecha_inicio' => $datos['fecha_inicio'],
                'fecha_limite' => $datos['fecha_limite'],
            ]);
            $campos = array_keys($actividad->getDirty());
            $reprogramada = array_intersect($campos, ['fecha_inicio', 'fecha_limite']) !== [];

            if ($reprogramada) {
                if ($actividad->estado->reprogramarRequiereMotivo() && mb_strlen((string) $motivoReprogramacion) < 5) {
                    throw ValidationException::withMessages([
                        'motivo_reprogramacion' => 'Indica el motivo de la reprogramación (al menos 5 caracteres): la actividad está '
                            .mb_strtolower($actividad->estado->etiqueta()).'.',
                    ]);
                }
                // Las fechas de las tareas no se ajustan solas: el cambio se rechaza si alguna quedaría fuera.
                $this->validar->fechasEnOperacion($actividad->operacion, $datos['fecha_inicio'], $datos['fecha_limite']);
                $this->validar->tareasDentroDe($actividad, $datos['fecha_inicio'], $datos['fecha_limite']);
                $this->reservas->exigir(fn () => $actividad->reservas(), $datos['fecha_inicio'], $datos['fecha_limite'], 'actividad');
            }

            $valores = [];
            foreach (array_intersect($campos, self::CON_VALORES) as $campo) {
                $valores[$campo] = ['antes' => $actividad->getRawOriginal($campo), 'despues' => $actividad->getAttributes()[$campo]];
            }
            $anteriores = [$actividad->getRawOriginal('fecha_inicio'), $actividad->getRawOriginal('fecha_limite')];
            $actividad->save();

            if ($reprogramada) {
                // Historial propio con el motivo; la bitácora genérica solo conserva fechas e identificador.
                $reprogramacion = $actividad->reprogramaciones()->forceCreate([
                    'estado' => $actividad->estado,
                    'fecha_inicio_anterior' => $anteriores[0],
                    'fecha_limite_anterior' => $anteriores[1],
                    'fecha_inicio_nueva' => $actividad->getRawOriginal('fecha_inicio'),
                    'fecha_limite_nueva' => $actividad->getRawOriginal('fecha_limite'),
                    'motivo' => $motivoReprogramacion,
                    'user_id' => $actor->id,
                ]);
                $valores['reprogramacion_id'] = ['antes' => null, 'despues' => $reprogramacion->id];
            }

            if ($campos !== []) {
                $this->auditoria->registrarActividad('actividad.actualizada', $actividad, $actor, $campos, $valores);
            }
            // M11.2: reasignación → aviso al nuevo responsable. La transición es el evento de auditoría que la registró.
            if (in_array('responsable_id', $campos, true)) {
                $evento = DB::table('eventos_auditoria')->where('entidad_tipo', 'actividad')->where('entidad_id', $actividad->id)->max('id');
                $this->notificar->despuesDelCommit('actividad.asignada', 'actividad', $actividad->id, 'evento-'.$evento, [$actividad->responsable_id], $actor,
                    "Se te asignó la actividad {$actividad->codigo}", 'Orden '.$actividad->operacion->codigo.' · '.mb_substr($actividad->nombre, 0, 120));
            }

            return $actividad;
        });
    }
}
