<?php

namespace App\Actions\Actividades;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoTarea;
use App\Models\Actividad;
use App\Models\Tarea;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Tareas de una actividad. Supervisor/Administrador crea, edita y cancela; el responsable de la
 * actividad las completa. Ninguna tarea cambia si su actividad u operación es terminal.
 */
class GestionarTarea
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private ValidarAsignacionActividad $validar,
        private BloquearActividad $bloquear,
        private AutorizacionOrden $autorizacion,
    ) {}

    /** @param  array{titulo: string, fecha_inicio: string, fecha_limite: string}  $datos */
    public function crear(User $actor, Actividad $actividad, array $datos): Tarea
    {
        return DB::transaction(function () use ($actor, $actividad, $datos) {
            $actividad = ($this->bloquear)($actividad);
            Gate::forUser($actor)->authorize('gestionarTareas', $actividad);
            $this->validar->fechasEnActividad($actividad, $datos['fecha_inicio'], $datos['fecha_limite']);

            $tarea = $actividad->tareas()->forceCreate([
                'titulo' => $datos['titulo'],
                // Orden calculado con la actividad bloqueada: sin duplicados por envíos simultáneos.
                'orden' => (int) $actividad->tareas()->max('orden') + 1,
                'estado' => EstadoTarea::Pendiente,
                'fecha_inicio' => $datos['fecha_inicio'],
                'fecha_limite' => $datos['fecha_limite'],
                'creado_por_id' => $actor->id,
            ]);

            $this->auditoria->registrarActividad('actividad.tarea_creada', $actividad, $actor, ['tarea', 'titulo', 'fecha_inicio', 'fecha_limite'], [
                'tarea_id' => ['antes' => null, 'despues' => $tarea->id],
                'fecha_inicio' => ['antes' => null, 'despues' => $datos['fecha_inicio']],
                'fecha_limite' => ['antes' => null, 'despues' => $datos['fecha_limite']],
            ]);

            return $tarea;
        });
    }

    /** @param  array{titulo: string, fecha_inicio: string, fecha_limite: string}  $datos */
    public function actualizar(User $actor, Tarea $tarea, array $datos): Tarea
    {
        return DB::transaction(function () use ($actor, $tarea, $datos) {
            [$actividad, $tarea] = $this->bloquearTarea($tarea);
            Gate::forUser($actor)->authorize('gestionarTareas', $actividad);
            $this->exigirPendiente($tarea);
            $this->validar->fechasEnActividad($actividad, $datos['fecha_inicio'], $datos['fecha_limite']);

            $tarea->forceFill($datos);
            $campos = array_keys($tarea->getDirty());
            if ($campos === []) {
                return $tarea;
            }
            $valores = ['tarea_id' => ['antes' => $tarea->id, 'despues' => $tarea->id]];
            foreach (array_intersect($campos, ['fecha_inicio', 'fecha_limite']) as $campo) {
                $valores[$campo] = ['antes' => $tarea->getRawOriginal($campo), 'despues' => $tarea->getAttributes()[$campo]];
            }
            $tarea->save();
            $this->auditoria->registrarActividad('actividad.tarea_actualizada', $actividad, $actor,
                ['tarea', ...array_intersect($campos, ['titulo', 'fecha_inicio', 'fecha_limite'])], $valores);

            return $tarea;
        });
    }

    /** Completar: solo el responsable, con la actividad y la operación en ejecución. */
    public function completar(User $actor, Tarea $tarea): Tarea
    {
        return DB::transaction(function () use ($actor, $tarea) {
            [$actividad, $tarea] = $this->bloquearTarea($tarea);
            Gate::forUser($actor)->authorize('completarTareas', $actividad);
            $this->exigirPendiente($tarea);
            if ($actividad->operacion->estado !== EstadoOperacion::EnEjecucion) {
                throw ValidationException::withMessages(['tarea' => 'La operación debe estar en ejecución para completar tareas.']);
            }
            if ($impedimento = $this->autorizacion->impedimentoParaContinuar($actividad->operacion, 'completar tareas')) {
                throw ValidationException::withMessages(['tarea' => $impedimento]);
            }

            return $this->cerrar($actor, $actividad, $tarea, EstadoTarea::Completada, null);
        });
    }

    public function cancelar(User $actor, Tarea $tarea, string $motivo): Tarea
    {
        return DB::transaction(function () use ($actor, $tarea, $motivo) {
            [$actividad, $tarea] = $this->bloquearTarea($tarea);
            Gate::forUser($actor)->authorize('gestionarTareas', $actividad);
            $this->exigirPendiente($tarea);

            return $this->cerrar($actor, $actividad, $tarea, EstadoTarea::Cancelada, $motivo);
        });
    }

    private function cerrar(User $actor, Actividad $actividad, Tarea $tarea, EstadoTarea $estado, ?string $motivo): Tarea
    {
        $tarea->forceFill([
            'estado' => $estado,
            'motivo_cancelacion' => $motivo,
            'cerrada_por_id' => $actor->id,
            'cerrada_at' => now(),
        ])->save();

        // El motivo queda en la tarea, no en la bitácora.
        $this->auditoria->registrarActividad($estado === EstadoTarea::Completada ? 'actividad.tarea_completada' : 'actividad.tarea_cancelada',
            $actividad, $actor, ['tarea'], [
                'tarea_id' => ['antes' => $tarea->id, 'despues' => $tarea->id],
                'tarea_estado' => ['antes' => EstadoTarea::Pendiente->value, 'despues' => $estado->value],
            ]);

        return $tarea;
    }

    /** @return array{0: Actividad, 1: Tarea} */
    private function bloquearTarea(Tarea $tarea): array
    {
        $actividad = ($this->bloquear)($tarea->actividad()->firstOrFail());
        $bloqueada = $actividad->tareas()->lockForUpdate()->findOrFail($tarea->getKey());

        return [$actividad, $bloqueada->setRelation('actividad', $actividad)];
    }

    private function exigirPendiente(Tarea $tarea): void
    {
        if ($tarea->estado !== EstadoTarea::Pendiente) {
            throw ValidationException::withMessages([
                'tarea' => "La tarea «{$tarea->titulo}» ya está ".mb_strtolower($tarea->estado->etiqueta()).' y no admite cambios.',
            ]);
        }
    }
}
