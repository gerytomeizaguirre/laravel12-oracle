<?php

namespace App\Actions\Mantenimientos;

use App\Enums\EstadoTareaTrabajo;
use App\Models\EventoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\Proyecto;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\ArchivosPrivados;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Tareas de mantenimientos y proyectos: crear, avanzar (con comentario y evidencia), reasignar, eliminar y restaurar. */
class GestionTareasTrabajo
{
    public function __construct(private GestionMantenimientos $mantenimientos) {}

    public function crearEnMantenimiento(User $actor, Mantenimiento $mantenimiento, array $datos): TareaTrabajo
    {
        Gate::forUser($actor)->authorize('gestionarEn', [TareaTrabajo::class, $mantenimiento]);

        return DB::transaction(function () use ($actor, $mantenimiento, $datos) {
            $actual = Mantenimiento::query()->with('activo')->lockForUpdate()->findOrFail($mantenimiento->id);
            if ($actual->estado->cerrado()) {
                throw ValidationException::withMessages(['descripcion' => 'El mantenimiento está cerrado; no admite tareas nuevas.']);
            }
            $responsable = $this->mantenimientos->operadorApto((int) $datos['responsable_id'], $actual->activo);

            return $this->mantenimientos->nuevaTarea($actor, $actual, ['responsable_id' => $responsable->id] + $datos);
        });
    }

    public function crearEnProyecto(User $actor, Proyecto $proyecto, array $datos): TareaTrabajo
    {
        Gate::forUser($actor)->authorize('gestionarEn', [TareaTrabajo::class, $proyecto]);

        return DB::transaction(function () use ($actor, $proyecto, $datos) {
            $orden = $proyecto->operacion;
            $responsable = User::query()->where('activo', true)->find($datos['responsable_id']);
            if (! $responsable || ($orden->proceso_id !== null && ! $responsable->tieneProcesoAsignado((int) $orden->proceso_id))) {
                throw ValidationException::withMessages(['responsable_id' => 'El responsable debe estar activo y tener acceso al proceso del proyecto.']);
            }
            $tarea = new TareaTrabajo;
            $tarea->forceFill(['proyecto_id' => $proyecto->id, 'descripcion' => $datos['descripcion'], 'responsable_id' => $responsable->id,
                'fecha_prevista' => $datos['fecha_prevista'], 'estado' => EstadoTareaTrabajo::Pendiente, 'creado_por_id' => $actor->id])->save();
            EventoMantenimiento::registrar($actor, 'tarea.creada', $tarea->descripcion, ['proyecto_id' => $proyecto->id, 'tarea_trabajo_id' => $tarea->id]);

            return $tarea;
        });
    }

    public function avanzar(User $actor, TareaTrabajo $tarea, string $estado, ?string $comentario, ?UploadedFile $evidencia): TareaTrabajo
    {
        Gate::forUser($actor)->authorize('avanzar', $tarea);
        $archivo = $evidencia ? ArchivosPrivados::guardar($evidencia, 'tareas-trabajo', 'evidencia') : null;

        try {
            return DB::transaction(function () use ($actor, $tarea, $estado, $comentario, $archivo) {
                $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
                $nuevo = EstadoTareaTrabajo::from($estado);
                $cambios = ['estado' => $nuevo, 'completada_at' => $nuevo === EstadoTareaTrabajo::Completada ? ($actual->completada_at ?? now()) : null];
                if ($comentario !== null && trim($comentario) !== '') {
                    $cambios['comentario'] = trim($comentario);
                }
                if ($archivo) {
                    $cambios['evidencia_ruta'] = $archivo['ruta'];
                    $cambios['evidencia_nombre'] = mb_substr($archivo['nombre_original'], 0, 255);
                }
                if ($actual->estado === $nuevo && ! isset($cambios['comentario']) && ! $archivo) {
                    return $actual;
                }
                $actual->forceFill($cambios)->save();
                EventoMantenimiento::registrar($actor, 'tarea.'.$nuevo->value, trim($actual->descripcion.($comentario ? ' — '.$comentario : '')),
                    ['mantenimiento_id' => $actual->mantenimiento_id, 'proyecto_id' => $actual->proyecto_id, 'tarea_trabajo_id' => $actual->id]);

                return $actual;
            });
        } catch (\Throwable $e) {
            ArchivosPrivados::eliminar($archivo ? [$archivo['ruta']] : []);
            throw $e;
        }
    }

    /** Fase 2: corrige el nombre y la fecha prevista; el responsable se cambia con reasignar(). */
    public function actualizar(User $actor, TareaTrabajo $tarea, array $datos): TareaTrabajo
    {
        return DB::transaction(function () use ($actor, $tarea, $datos) {
            $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
            Gate::forUser($actor)->authorize('update', $actual);
            $cambios = array_filter(['descripcion' => trim($datos['descripcion']), 'fecha_prevista' => $datos['fecha_prevista']],
                fn ($valor, $campo) => $campo === 'fecha_prevista' ? $actual->fecha_prevista->format('Y-m-d') !== $valor : $actual->{$campo} !== $valor,
                ARRAY_FILTER_USE_BOTH);
            if ($cambios === []) {
                return $actual;
            }
            $antes = $actual->descripcion;
            $actual->forceFill($cambios)->save();
            EventoMantenimiento::registrar($actor, 'tarea.actualizada', $antes.' → '.$actual->descripcion.' ('.$actual->fecha_prevista->format('d/m/Y').')',
                ['mantenimiento_id' => $actual->mantenimiento_id, 'proyecto_id' => $actual->proyecto_id, 'tarea_trabajo_id' => $actual->id]);

            return $actual;
        });
    }

    public function reasignar(User $actor, TareaTrabajo $tarea, int $responsableId): TareaTrabajo
    {
        Gate::forUser($actor)->authorize('gestionar', $tarea);

        return DB::transaction(function () use ($actor, $tarea, $responsableId) {
            $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
            $responsable = $actual->mantenimiento_id
                ? $this->mantenimientos->operadorApto($responsableId, $actual->mantenimiento()->withTrashed()->first()->activo)
                : User::query()->where('activo', true)->findOrFail($responsableId);
            $actual->forceFill(['responsable_id' => $responsable->id])->save();
            EventoMantenimiento::registrar($actor, 'tarea.reasignada', $actual->descripcion.' → '.$responsable->name,
                ['mantenimiento_id' => $actual->mantenimiento_id, 'proyecto_id' => $actual->proyecto_id, 'tarea_trabajo_id' => $actual->id]);

            return $actual;
        });
    }

    public function eliminar(User $actor, TareaTrabajo $tarea, string $motivo): void
    {
        DB::transaction(function () use ($actor, $tarea, $motivo) {
            $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
            Gate::forUser($actor)->authorize('delete', $actual);
            $actual->forceFill(['eliminado_por_id' => $actor->id, 'motivo_eliminacion' => $motivo])->save();
            $actual->delete();
            EventoMantenimiento::registrar($actor, 'tarea.eliminada', $actual->descripcion.' — '.$motivo,
                ['mantenimiento_id' => $actual->mantenimiento_id, 'proyecto_id' => $actual->proyecto_id, 'tarea_trabajo_id' => $actual->id]);
        });
    }

    public function restaurar(User $actor, TareaTrabajo $tarea): void
    {
        DB::transaction(function () use ($actor, $tarea) {
            $actual = TareaTrabajo::withTrashed()->lockForUpdate()->findOrFail($tarea->id);
            Gate::forUser($actor)->authorize('restore', $actual);
            $actual->restore();
            $actual->forceFill(['eliminado_por_id' => null, 'motivo_eliminacion' => null])->save();
            EventoMantenimiento::registrar($actor, 'tarea.restaurada', $actual->descripcion,
                ['mantenimiento_id' => $actual->mantenimiento_id, 'proyecto_id' => $actual->proyecto_id, 'tarea_trabajo_id' => $actual->id]);
        });
    }
}
