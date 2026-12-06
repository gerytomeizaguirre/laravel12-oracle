<?php

namespace App\Actions\Mantenimientos;

use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Models\Actividad;
use App\Models\EventoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Proyectos\EjecucionTareaProyecto;
use App\Support\ArchivosPrivados;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Tareas de mantenimientos y proyectos: crear, avanzar (con comentario y evidencia), reasignar, eliminar y restaurar. */
class GestionTareasTrabajo
{
    public function __construct(private GestionMantenimientos $mantenimientos, private EjecucionTareaProyecto $ejecucion) {}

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
            // Bloqueos en el orden de M5: orden central → actividad.
            $orden = Operacion::query()->lockForUpdate()->findOrFail($proyecto->operacion_id);
            $actividad = $this->actividadDeProyecto($datos['actividad_id'] ?? null, $orden, (string) $datos['fecha_prevista']);
            $responsable = $this->responsableDeProyecto((int) $datos['responsable_id'], $proyecto);
            $tarea = new TareaTrabajo;
            $tarea->forceFill(['proyecto_id' => $proyecto->id, 'actividad_id' => $actividad?->id, 'descripcion' => $datos['descripcion'],
                'responsable_id' => $responsable->id, 'fecha_prevista' => $datos['fecha_prevista'], 'estado' => EstadoTareaTrabajo::Pendiente,
                'creado_por_id' => $actor->id])->save();
            EventoMantenimiento::registrar($actor, 'tarea.creada', $tarea->descripcion, ['proyecto_id' => $proyecto->id, 'tarea_trabajo_id' => $tarea->id]);
            if ($actividad !== null) {
                $this->registrarVinculo($actor, $tarea, $actividad);
            }

            return $tarea;
        });
    }

    public function avanzar(User $actor, TareaTrabajo $tarea, string $estado, ?string $comentario, ?UploadedFile $evidencia): TareaTrabajo
    {
        Gate::forUser($actor)->authorize('avanzar', $tarea);
        // Etapas 1 y 3: se rechaza antes de guardar el archivo (sin archivos huérfanos) con datos leídos ahora, no con
        // relaciones cargadas antes; dentro de la transacción se repite sobre las filas bloqueadas.
        $this->exigirEjecucionDeProyecto(TareaTrabajo::query()->findOrFail($tarea->id), null, null, $evidencia !== null);
        $archivo = $evidencia ? ArchivosPrivados::guardar($evidencia, 'tareas-trabajo', 'evidencia') : null;

        try {
            return DB::transaction(function () use ($actor, $tarea, $estado, $comentario, $archivo) {
                // Bloqueos en el orden de M5 (orden central → actividad → tarea). Con la orden bloqueada no pueden
                // decidirse autorizaciones, cambiar el alcance ni el vínculo de la tarea (actualizar() también la
                // bloquea primero); la ejecución se vuelve a evaluar sobre las filas bloqueadas.
                $orden = $tarea->proyecto_id === null ? null : Operacion::query()->lockForUpdate()
                    ->find(Proyecto::query()->whereKey($tarea->proyecto_id)->value('operacion_id'));
                $vinculo = $orden === null ? null : TareaTrabajo::query()->whereKey($tarea->id)->value('actividad_id');
                $actividad = $vinculo === null ? null : Actividad::query()->lockForUpdate()->find($vinculo);
                // Mantenimiento antes que la tarea (mismo orden que cambiarEstado y revisar).
                $mantenimientoId = TareaTrabajo::query()->whereKey($tarea->id)->value('mantenimiento_id');
                $mantenimiento = $mantenimientoId === null ? null : Mantenimiento::query()->lockForUpdate()->findOrFail($mantenimientoId);
                $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
                $this->exigirEjecucionDeProyecto($actual, $orden, $actividad, $archivo !== null);
                $nuevo = EstadoTareaTrabajo::from($estado);
                if ($nuevo === EstadoTareaTrabajo::Reabierta && $actual->estado !== EstadoTareaTrabajo::Reabierta) {
                    throw ValidationException::withMessages(['estado' => 'Una tarea se reabre solo con la revisión de calidad del Supervisor.']);
                }
                // Versión reducida: el avance de una tarea de mantenimiento exige el mantenimiento aprobado o en
                // ejecución; el primer avance de uno aprobado lo pone en ejecución.
                if ($mantenimiento !== null) {
                    if (! $mantenimiento->estado->admiteAvance()) {
                        throw ValidationException::withMessages(['estado' => 'El mantenimiento '.$mantenimiento->codigo.' está «'.$mantenimiento->estado->etiqueta()
                            .'»: el avance se registra cuando está aprobado o en ejecución.']);
                    }
                    if ($nuevo !== EstadoTareaTrabajo::Pendiente && $nuevo !== $actual->estado) {
                        app(GestionMantenimientos::class)->iniciarPorAvance($actor, $mantenimiento);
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
            // Bloqueos en el orden de M5 (orden central → actividad → tarea), igual que avanzar().
            $orden = $tarea->proyecto_id === null ? null : Operacion::query()->lockForUpdate()
                ->find(Proyecto::query()->whereKey($tarea->proyecto_id)->value('operacion_id'));
            $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
            Gate::forUser($actor)->authorize('update', $actual);
            $cambios = array_filter(['descripcion' => trim($datos['descripcion']), 'fecha_prevista' => $datos['fecha_prevista']],
                fn ($valor, $campo) => $campo === 'fecha_prevista' ? $actual->fecha_prevista->format('Y-m-d') !== $valor : $actual->{$campo} !== $valor,
                ARRAY_FILTER_USE_BOTH);
            // Etapa 2: solo una tarea de proyecto cambia su actividad; sin la clave en $datos se conserva el vínculo actual.
            $nuevaActividad = $actual->actividad_id;
            if ($orden !== null && array_key_exists('actividad_id', $datos)) {
                $nuevaActividad = $datos['actividad_id'] === null ? null : (int) $datos['actividad_id'];
            }
            $cambiaVinculo = $nuevaActividad !== ($actual->actividad_id === null ? null : (int) $actual->actividad_id);
            // Etapa 3: una tarea en progreso no se desvincula (quedaría «en progreso» sin actividad que ampare su trabajo);
            // puede pasar a otra actividad vigente de la orden, cuya ejecución vuelve a exigir autorización y estado.
            if ($cambiaVinculo && $nuevaActividad === null && $actual->estado === EstadoTareaTrabajo::EnProgreso) {
                throw ValidationException::withMessages(['actividad_id' => 'Una tarea en progreso no puede quedar sin actividad. Vincúlala a otra actividad vigente de la orden central.']);
            }
            $actividad = null;
            if ($cambiaVinculo) {
                $actividad = $this->actividadDeProyecto($nuevaActividad, $orden, (string) $datos['fecha_prevista']);
            } elseif ($nuevaActividad !== null && isset($cambios['fecha_prevista'])) {
                // El vínculo se conserva aunque la actividad haya concluido; la fecha nueva debe seguir en su período.
                $this->exigirFechaEnActividad(Actividad::query()->lockForUpdate()->findOrFail($nuevaActividad), (string) $datos['fecha_prevista']);
            }
            if ($cambios === [] && ! $cambiaVinculo) {
                return $actual;
            }
            $antes = $actual->descripcion;
            $actual->forceFill($cambios + ($cambiaVinculo ? ['actividad_id' => $nuevaActividad] : []))->save();
            if ($cambios !== []) {
                EventoMantenimiento::registrar($actor, 'tarea.actualizada', $antes.' → '.$actual->descripcion.' ('.$actual->fecha_prevista->format('d/m/Y').')',
                    ['mantenimiento_id' => $actual->mantenimiento_id, 'proyecto_id' => $actual->proyecto_id, 'tarea_trabajo_id' => $actual->id]);
            }
            if ($cambiaVinculo) {
                $this->registrarVinculo($actor, $actual, $actividad);
            }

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
                : $this->responsableDeProyecto($responsableId, $actual->proyecto()->firstOrFail());
            $actual->forceFill(['responsable_id' => $responsable->id])->save();
            EventoMantenimiento::registrar($actor, 'tarea.reasignada', $actual->descripcion.' → '.$responsable->name,
                ['mantenimiento_id' => $actual->mantenimiento_id, 'proyecto_id' => $actual->proyecto_id, 'tarea_trabajo_id' => $actual->id]);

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
            $operadores = collect($ids)->map(fn (int $id) => $actual->mantenimiento_id
                ? $this->mantenimientos->operadorApto($id, $actual->mantenimiento()->withTrashed()->first()->activo)
                : $this->responsableDeProyecto($id, $actual->proyecto()->firstOrFail()));
            $antes = $actual->operadores()->pluck('users.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $actual->operadores()->sync($operadores->mapWithKeys(fn (User $u) => [$u->id => ['asignado_por_id' => $actor->id]])->all());
            if ($antes !== $operadores->pluck('id')->sort()->values()->all()) {
                EventoMantenimiento::registrar($actor, 'tarea.operadores', $actual->descripcion.' → '
                    .($operadores->isEmpty() ? 'solo el responsable' : $operadores->pluck('name')->implode(', ')),
                    ['mantenimiento_id' => $actual->mantenimiento_id, 'proyecto_id' => $actual->proyecto_id, 'tarea_trabajo_id' => $actual->id]);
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

    /**
     * Responsable de una tarea de proyecto (alta y reasignación, misma regla): Operador o Supervisor activo con acceso
     * vigente al proceso de la orden central. El mensaje no revela datos del usuario elegido.
     */
    private function responsableDeProyecto(int $usuarioId, Proyecto $proyecto): User
    {
        $procesoId = $proyecto->operacion()->value('proceso_id');
        $usuario = User::query()->where('activo', true)->find($usuarioId);
        $apto = $usuario && in_array($usuario->rolDefinido(), [Rol::Operador, Rol::Supervisor], true)
            && ($procesoId === null || $usuario->tieneProcesoAsignado((int) $procesoId));
        if (! $apto) {
            throw ValidationException::withMessages(['responsable_id' => 'El responsable debe ser un Operador o Supervisor activo con acceso al proceso del proyecto.']);
        }

        return $usuario;
    }

    /**
     * Etapas 1 y 3: una tarea de proyecto solo registra ejecución si EjecucionTareaProyecto lo admite (orden en ejecución
     * con autorización técnica vigente, actividad vinculada en ejecución, tarea no completada) y no reemplaza su
     * evidencia (D5). Las tareas de mantenimiento no cambian.
     */
    private function exigirEjecucionDeProyecto(TareaTrabajo $tarea, ?Operacion $orden, ?Actividad $actividad, bool $conEvidencia): void
    {
        if ($tarea->proyecto_id === null) {
            return;
        }
        if ($motivo = $this->ejecucion->impedimento($tarea, $orden, $actividad)) {
            throw ValidationException::withMessages(['estado' => $motivo]);
        }
        if ($conEvidencia && $tarea->evidencia_ruta !== null) {
            throw ValidationException::withMessages(['evidencia' => TareaTrabajo::EVIDENCIA_REGISTRADA]);
        }
    }

    /**
     * Etapa 2 (D1): la actividad elegida debe pertenecer a la orden central del proyecto, seguir vigente (pendiente o en
     * ejecución) y abarcar la fecha prevista. Se lee con la fila bloqueada. Un ID ajeno o inexistente recibe el mismo
     * mensaje genérico, sin revelar si existe en otra orden.
     */
    private function actividadDeProyecto(int|string|null $actividadId, Operacion $orden, string $fechaPrevista): ?Actividad
    {
        if ($actividadId === null || $actividadId === '') {
            return null;
        }
        $actividad = Actividad::query()->lockForUpdate()->find((int) $actividadId);
        if ($actividad === null || (int) $actividad->operacion_id !== (int) $orden->id || $actividad->estado->terminal()) {
            throw ValidationException::withMessages(['actividad_id' => 'Selecciona una actividad vigente de la orden central de este proyecto.']);
        }
        $this->exigirFechaEnActividad($actividad, $fechaPrevista);

        return $actividad;
    }

    private function exigirFechaEnActividad(Actividad $actividad, string $fechaPrevista): void
    {
        $inicio = $actividad->fecha_inicio->format('Y-m-d');
        $limite = $actividad->fecha_limite->format('Y-m-d');
        if ($fechaPrevista < $inicio || $fechaPrevista > $limite) {
            throw ValidationException::withMessages(['fecha_prevista' => 'La fecha prevista debe estar dentro del período de la actividad ('
                .$actividad->fecha_inicio->format('d/m/Y').' – '.$actividad->fecha_limite->format('d/m/Y').').']);
        }
    }

    private function registrarVinculo(User $actor, TareaTrabajo $tarea, ?Actividad $actividad): void
    {
        EventoMantenimiento::registrar($actor, $actividad ? 'tarea.vinculada' : 'tarea.desvinculada',
            $tarea->descripcion.' → '.($actividad ? 'actividad '.$actividad->codigo.' · '.$actividad->nombre : 'sin actividad'),
            ['proyecto_id' => $tarea->proyecto_id, 'tarea_trabajo_id' => $tarea->id]);
    }
}
