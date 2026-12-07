<?php

namespace App\Actions\Mantenimientos;

use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Models\EventoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\ProyectoInfraestructura;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\ArchivosPrivados;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Tareas de mantenimientos y de proyectos de infraestructura: crear, avanzar (con comentario y evidencia), corregir,
 * reasignar, asignar operadores, eliminar y restaurar. Todo queda en el historial.
 */
class GestionTareasTrabajo
{
    public function __construct(private GestionMantenimientos $mantenimientos, private AlcanceInfraestructura $alcance) {}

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

    public function avanzar(User $actor, TareaTrabajo $tarea, string $estado, ?string $comentario, ?UploadedFile $evidencia): TareaTrabajo
    {
        Gate::forUser($actor)->authorize('avanzar', $tarea);
        $archivo = $evidencia ? ArchivosPrivados::guardar($evidencia, 'tareas-trabajo', 'evidencia') : null;

        try {
            return DB::transaction(function () use ($actor, $tarea, $estado, $comentario, $archivo) {
                // Mantenimiento antes que la tarea (mismo orden que cambiarEstado y revisar).
                $mantenimientoId = TareaTrabajo::query()->whereKey($tarea->id)->value('mantenimiento_id');
                $mantenimiento = $mantenimientoId === null ? null : Mantenimiento::query()->lockForUpdate()->findOrFail($mantenimientoId);
                $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
                $nuevo = EstadoTareaTrabajo::from($estado);
                if ($nuevo === EstadoTareaTrabajo::Reabierta && $actual->estado !== EstadoTareaTrabajo::Reabierta) {
                    throw ValidationException::withMessages(['estado' => 'Una tarea se reabre solo con la revisión de calidad del Supervisor.']);
                }
                // El avance de una tarea de mantenimiento exige el mantenimiento aprobado o en ejecución; el primer
                // avance de uno aprobado lo pone en ejecución.
                if ($mantenimiento !== null) {
                    if (! $mantenimiento->estado->admiteAvance()) {
                        throw ValidationException::withMessages(['estado' => 'El mantenimiento '.$mantenimiento->codigo.' está «'.$mantenimiento->estado->etiqueta()
                            .'»: el avance se registra cuando está aprobado o en ejecución.']);
                    }
                    if ($nuevo !== EstadoTareaTrabajo::Pendiente && $nuevo !== $actual->estado) {
                        $this->mantenimientos->iniciarPorAvance($actor, $mantenimiento);
                    }
                }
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
                    $this->contexto($actual));

                return $actual;
            });
        } catch (\Throwable $e) {
            ArchivosPrivados::eliminar($archivo ? [$archivo['ruta']] : []);
            throw $e;
        }
    }

    /** Corrige el nombre y la fecha prevista; el responsable se cambia con reasignar(). */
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
            if (isset($cambios['fecha_prevista'])) {
                GestionMantenimientos::exigirFechaFutura($cambios['fecha_prevista'], 'fecha_prevista');
            }
            $antes = $actual->descripcion;
            $actual->forceFill($cambios)->save();
            EventoMantenimiento::registrar($actor, 'tarea.actualizada', $antes.' → '.$actual->descripcion.' ('.$actual->fecha_prevista->format('d/m/Y').')',
                $this->contexto($actual));

            return $actual;
        });
    }

    public function reasignar(User $actor, TareaTrabajo $tarea, int $responsableId): TareaTrabajo
    {
        Gate::forUser($actor)->authorize('gestionar', $tarea);

        return DB::transaction(function () use ($actor, $tarea, $responsableId) {
            $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
            $responsable = $this->apto($actual, $responsableId);
            $actual->forceFill(['responsable_id' => $responsable->id])->save();
            EventoMantenimiento::registrar($actor, 'tarea.reasignada', $actual->descripcion.' → '.$responsable->name, $this->contexto($actual));

            return $actual;
        });
    }

    /**
     * Operadores adicionales de la tarea (además del responsable), con la misma regla de aptitud que el responsable.
     *
     * @param  list<int>  $ids
     */
    public function asignarOperadores(User $actor, TareaTrabajo $tarea, array $ids): TareaTrabajo
    {
        Gate::forUser($actor)->authorize('gestionar', $tarea);

        return DB::transaction(function () use ($actor, $tarea, $ids) {
            $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
            $ids = array_values(array_diff(array_unique(array_map('intval', $ids)), [(int) $actual->responsable_id]));
            $operadores = collect($ids)->map(fn (int $id) => $this->apto($actual, $id));
            $antes = $actual->operadores()->pluck('users.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $actual->operadores()->sync($operadores->mapWithKeys(fn (User $u) => [$u->id => ['asignado_por_id' => $actor->id]])->all());
            if ($antes !== $operadores->pluck('id')->sort()->values()->all()) {
                EventoMantenimiento::registrar($actor, 'tarea.operadores', $actual->descripcion.' → '
                    .($operadores->isEmpty() ? 'solo el responsable' : $operadores->pluck('name')->implode(', ')), $this->contexto($actual));
            }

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
            EventoMantenimiento::registrar($actor, 'tarea.eliminada', $actual->descripcion.' — '.$motivo, $this->contexto($actual));
        });
    }

    public function restaurar(User $actor, TareaTrabajo $tarea): void
    {
        DB::transaction(function () use ($actor, $tarea) {
            $actual = TareaTrabajo::withTrashed()->lockForUpdate()->findOrFail($tarea->id);
            Gate::forUser($actor)->authorize('restore', $actual);
            $actual->restore();
            $actual->forceFill(['eliminado_por_id' => null, 'motivo_eliminacion' => null])->save();
            EventoMantenimiento::registrar($actor, 'tarea.restaurada', $actual->descripcion, $this->contexto($actual));
        });
    }

    /** Responsable u operador apto: en mantenimientos, operadorApto; en proyectos, operador de la infraestructura o su Supervisor. */
    private function apto(TareaTrabajo $tarea, int $usuarioId): User
    {
        if ($tarea->mantenimiento_id !== null) {
            return $this->mantenimientos->operadorApto($usuarioId, $tarea->mantenimiento()->withTrashed()->first()->activo);
        }
        $proyecto = ProyectoInfraestructura::query()->findOrFail($tarea->proyecto_infraestructura_id);
        $usuario = User::query()->where('activo', true)->where('rol', Rol::Operador->value)->find($usuarioId);
        $valido = $usuario && ($proyecto->esNueva() || in_array((int) $proyecto->infraestructura_id, $this->alcance->deTrabajo($usuario), true));
        if (! $valido) {
            throw ValidationException::withMessages(['responsable_id' => 'El responsable debe ser un operador de la infraestructura del proyecto.']);
        }

        return $usuario;
    }

    /** @return array<string, int|null> */
    private function contexto(TareaTrabajo $tarea): array
    {
        return ['mantenimiento_id' => $tarea->mantenimiento_id, 'tarea_trabajo_id' => $tarea->id];
    }
}
