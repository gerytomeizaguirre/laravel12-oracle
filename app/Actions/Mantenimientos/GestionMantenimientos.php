<?php

namespace App\Actions\Mantenimientos;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\PeriodicidadMantenimiento;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Enums\TipoMantenimiento;
use App\Models\Activo;
use App\Models\CatalogoActividad;
use App\Models\EventoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Inspecciones\PermisoTrabajo;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Casos de uso del mantenimiento: programar (con plan de ejecución opcional que siembra las tareas), asignar
 * responsable, cambiar estado, eliminar lógicamente con motivo y restaurar. Todo queda en el historial.
 */
class GestionMantenimientos
{
    public function crear(User $actor, array $datos): Mantenimiento
    {
        Gate::forUser($actor)->authorize('create', Mantenimiento::class);

        return DB::transaction(function () use ($actor, $datos) {
            $activo = Activo::query()->with('proceso')->lockForUpdate()->find($datos['activo_id']);
            if (! $activo || ! Gate::forUser($actor)->allows('gestionaActivo', [Mantenimiento::class, $activo])) {
                throw ValidationException::withMessages(['activo_id' => 'Selecciona un activo habilitado de un proceso asignado de tus áreas.']);
            }
            $responsable = isset($datos['responsable_id']) ? $this->operadorApto((int) $datos['responsable_id'], $activo) : null;
            $plan = null;
            if (! empty($datos['catalogo_actividad_id'])) {
                $plan = CatalogoActividad::query()->with('versionActual.criterios')->where('activo', true)->find($datos['catalogo_actividad_id']);
                if (! $plan) {
                    throw ValidationException::withMessages(['catalogo_actividad_id' => 'Selecciona un plan de ejecución vigente.']);
                }
            }
            $tipo = TipoMantenimiento::from($datos['tipo']);
            $periodicidad = $tipo === TipoMantenimiento::Preventivo
                ? PeriodicidadMantenimiento::from($datos['periodicidad'] ?? 'unica') : PeriodicidadMantenimiento::Unica;

            $mantenimiento = new Mantenimiento;
            $mantenimiento->forceFill([
                'activo_id' => $activo->id, 'tipo' => $tipo, 'nombre' => $datos['nombre'], 'descripcion' => $datos['descripcion'] ?? null,
                'catalogo_actividad_id' => $plan?->id, 'periodicidad' => $periodicidad,
                'fecha_programada' => $datos['fecha_programada'],
                'fecha_fin_programacion' => $periodicidad === PeriodicidadMantenimiento::Unica ? null : ($datos['fecha_fin_programacion'] ?? null),
                'supervisor_id' => $actor->id, 'responsable_id' => $responsable?->id, 'estado' => EstadoMantenimiento::Programado,
                'recursos_utilizados' => $datos['recursos_utilizados'] ?? null, 'reporte_publico_id' => $datos['reporte_publico_id'] ?? null,
                'creado_por_id' => $actor->id,
                // SLA (docs/SLA_MANTENIMIENTOS.md): prioridad opcional, solo en correctivos.
                'prioridad' => $prioridad = $this->prioridad($tipo, $datos), 'prioridad_fijada_at' => $prioridad ? now() : null,
            ])->save();
            $mantenimiento->forceFill(['codigo' => sprintf('MNT-%06d', $mantenimiento->id)])->save();
            EventoMantenimiento::registrar($actor, 'mantenimiento.programado',
                $tipo->etiqueta().' · '.$periodicidad->etiqueta().' desde '.$mantenimiento->fecha_programada->format('d/m/Y')
                .($plan ? ' · plan '.$plan->codigo : ''), ['mantenimiento_id' => $mantenimiento->id]);

            // Plan de ejecución: sus criterios vigentes se copian como tareas (no se aplican cambios retrospectivos).
            if ($plan?->versionActual) {
                foreach ($plan->versionActual->criterios as $criterio) {
                    $this->nuevaTarea($actor, $mantenimiento, [
                        'descripcion' => mb_substr($criterio->descripcion, 0, 255), 'responsable_id' => $responsable?->id ?? $actor->id,
                        'fecha_prevista' => $mantenimiento->fecha_programada->toDateString(),
                    ]);
                }
            }

            return $mantenimiento;
        });
    }

    /** Prioridad del SLA: solo para correctivos; vacía o de otro tipo, ninguna. */
    private function prioridad(TipoMantenimiento $tipo, array $datos): ?Prioridad
    {
        return $tipo === TipoMantenimiento::Correctivo ? Prioridad::tryFrom((string) ($datos['prioridad'] ?? '')) : null;
    }

    public function asignarResponsable(User $actor, Mantenimiento $mantenimiento, int $responsableId): Mantenimiento
    {
        Gate::forUser($actor)->authorize('update', $mantenimiento);

        return DB::transaction(function () use ($actor, $mantenimiento, $responsableId) {
            $actual = Mantenimiento::query()->with('activo.proceso')->lockForUpdate()->findOrFail($mantenimiento->id);
            if ($actual->estado->cerrado()) {
                throw ValidationException::withMessages(['responsable_id' => 'El mantenimiento ya está cerrado.']);
            }
            $operador = $this->operadorApto($responsableId, $actual->activo);
            if ((int) $actual->responsable_id === $operador->id) {
                return $actual;
            }
            $actual->forceFill(['responsable_id' => $operador->id])->save();
            EventoMantenimiento::registrar($actor, 'mantenimiento.responsable_asignado', 'Responsable: '.$operador->name, ['mantenimiento_id' => $actual->id]);

            return $actual;
        });
    }

    /**
     * Fase 2: corrige la programación mientras el mantenimiento está Programado. No cambia el activo, el tipo, el plan
     * ni el responsable (que tienen su propia acción); las tareas ya copiadas no se modifican retrospectivamente.
     */
    public function actualizar(User $actor, Mantenimiento $mantenimiento, array $datos): Mantenimiento
    {
        return DB::transaction(function () use ($actor, $mantenimiento, $datos) {
            $actual = Mantenimiento::query()->with('activo.proceso')->lockForUpdate()->findOrFail($mantenimiento->id);
            Gate::forUser($actor)->authorize('editar', $actual);
            $periodicidad = $actual->tipo === TipoMantenimiento::Preventivo
                ? PeriodicidadMantenimiento::from($datos['periodicidad'] ?? $actual->periodicidad->value) : PeriodicidadMantenimiento::Unica;
            $nuevos = [
                'nombre' => $datos['nombre'], 'descripcion' => $datos['descripcion'] ?? null, 'periodicidad' => $periodicidad,
                'fecha_programada' => $datos['fecha_programada'],
                'fecha_fin_programacion' => $periodicidad === PeriodicidadMantenimiento::Unica ? null : ($datos['fecha_fin_programacion'] ?? null),
                'recursos_utilizados' => $datos['recursos_utilizados'] ?? null,
                'prioridad' => $this->prioridad($actual->tipo, $datos),
            ];
            $actual->forceFill($nuevos);
            if ($actual->isDirty('prioridad')) {
                $actual->forceFill(['prioridad_fijada_at' => $actual->prioridad ? now() : null]);
            }
            $cambiados = array_keys($actual->getDirty());
            if ($cambiados === []) {
                return $actual;
            }
            $actual->save();
            $etiquetas = ['nombre' => 'nombre', 'descripcion' => 'descripción', 'periodicidad' => 'periodicidad', 'fecha_programada' => 'fecha programada',
                'fecha_fin_programacion' => 'fin de la programación', 'recursos_utilizados' => 'recursos previstos', 'prioridad' => 'prioridad', 'prioridad_fijada_at' => null];
            EventoMantenimiento::registrar($actor, 'mantenimiento.actualizado',
                'Cambios: '.implode(', ', array_filter(array_map(fn ($c) => array_key_exists($c, $etiquetas) ? $etiquetas[$c] : $c, $cambiados))).' · '.$actual->periodicidad->etiqueta()
                .' desde '.$actual->fecha_programada->format('d/m/Y'), ['mantenimiento_id' => $actual->id]);

            return $actual;
        });
    }

    public function cambiarEstado(User $actor, Mantenimiento $mantenimiento, string $estado, ?string $comentario): Mantenimiento
    {
        Gate::forUser($actor)->authorize('ejecutar', $mantenimiento);

        return DB::transaction(function () use ($actor, $mantenimiento, $estado, $comentario) {
            $actual = Mantenimiento::query()->lockForUpdate()->findOrFail($mantenimiento->id);
            $nuevo = EstadoMantenimiento::tryFrom($estado);
            if ($nuevo === $actual->estado) {
                return $actual;
            }
            if (! $nuevo || ! in_array($nuevo, $actual->estado->siguientes(), true)) {
                throw ValidationException::withMessages(['estado' => 'Transición no permitida desde «'.$actual->estado->etiqueta().'».']);
            }
            // Permiso de trabajo (D-36): sin inspección conforme vinculada, el mantenimiento no se inicia.
            if ($nuevo === EstadoMantenimiento::EnEjecucion) {
                PermisoTrabajo::exigir($actual);
            }
            if ($nuevo === EstadoMantenimiento::Cancelado && ! Gate::forUser($actor)->allows('update', $actual)) {
                throw ValidationException::withMessages(['estado' => 'Solo el Supervisor del mantenimiento lo cancela.']);
            }
            if ($nuevo === EstadoMantenimiento::Finalizado) {
                $pendientes = $actual->tareas()->where('estado', '!=', EstadoTareaTrabajo::Completada->value)->count();
                if ($pendientes > 0) {
                    throw ValidationException::withMessages(['estado' => "Hay {$pendientes} tarea(s) sin completar. Complétalas o elimínalas con motivo antes de finalizar."]);
                }
            }
            if (in_array($nuevo, [EstadoMantenimiento::Finalizado, EstadoMantenimiento::Cancelado], true) && trim((string) $comentario) === '') {
                throw ValidationException::withMessages(['comentario' => 'Indica el resultado o el motivo.']);
            }
            $actual->forceFill(['estado' => $nuevo]
                + ($nuevo === EstadoMantenimiento::EnEjecucion ? ['iniciado_at' => now()] : [])
                + ($nuevo === EstadoMantenimiento::Finalizado ? ['finalizado_at' => now(), 'resultado' => $comentario] : []))->save();
            EventoMantenimiento::registrar($actor, 'mantenimiento.'.$nuevo->value, $comentario, ['mantenimiento_id' => $actual->id]);

            return $actual;
        });
    }

    public function eliminar(User $actor, Mantenimiento $mantenimiento, string $motivo): void
    {
        DB::transaction(function () use ($actor, $mantenimiento, $motivo) {
            $actual = Mantenimiento::query()->lockForUpdate()->findOrFail($mantenimiento->id);
            Gate::forUser($actor)->authorize('delete', $actual);
            $actual->forceFill(['eliminado_por_id' => $actor->id, 'motivo_eliminacion' => $motivo])->save();
            $actual->delete();
            EventoMantenimiento::registrar($actor, 'mantenimiento.eliminado', $motivo, ['mantenimiento_id' => $actual->id]);
        });
    }

    public function restaurar(User $actor, Mantenimiento $mantenimiento): void
    {
        DB::transaction(function () use ($actor, $mantenimiento) {
            $actual = Mantenimiento::withTrashed()->lockForUpdate()->findOrFail($mantenimiento->id);
            Gate::forUser($actor)->authorize('restore', $actual);
            $actual->restore();
            $actual->forceFill(['eliminado_por_id' => null, 'motivo_eliminacion' => null])->save();
            EventoMantenimiento::registrar($actor, 'mantenimiento.restaurado', null, ['mantenimiento_id' => $actual->id]);
        });
    }

    /** Tarea dentro del mantenimiento (uso interno de crear y de GestionTareasTrabajo). */
    public function nuevaTarea(User $actor, Mantenimiento $mantenimiento, array $datos): TareaTrabajo
    {
        $tarea = new TareaTrabajo;
        $tarea->forceFill(['mantenimiento_id' => $mantenimiento->id, 'descripcion' => $datos['descripcion'],
            'responsable_id' => $datos['responsable_id'], 'fecha_prevista' => $datos['fecha_prevista'],
            'estado' => EstadoTareaTrabajo::Pendiente, 'creado_por_id' => $actor->id])->save();
        EventoMantenimiento::registrar($actor, 'tarea.creada', $tarea->descripcion, ['mantenimiento_id' => $mantenimiento->id, 'tarea_trabajo_id' => $tarea->id]);

        return $tarea;
    }

    /** Operador activo con el proceso del activo asignado (o el Supervisor que lo gestiona). */
    public function operadorApto(int $usuarioId, Activo $activo): User
    {
        $usuario = User::query()->where('activo', true)->find($usuarioId);
        // Versión reducida: un operador que trabaja en la infraestructura del activo (base o préstamo vigente) o su
        // Supervisor en funciones. Transición: también el criterio anterior por proceso asignado.
        $alcance = app(AlcanceInfraestructura::class);
        $enInfraestructura = $usuario && $activo->infraestructura_id !== null && match ($usuario->rolDefinido()) {
            Rol::Operador => in_array((int) $activo->infraestructura_id, $alcance->deTrabajo($usuario), true),
            Rol::Supervisor => $alcance->gestiona($usuario, (int) $activo->infraestructura_id),
            default => false,
        };
        $apto = $usuario && in_array($usuario->rolDefinido(), [Rol::Operador, Rol::Supervisor], true)
            && ($enInfraestructura || $usuario->tieneProcesoAsignado((int) $activo->proceso_id));
        if (! $apto) {
            throw ValidationException::withMessages(['responsable_id' => 'El responsable debe ser un operador de la infraestructura del activo o su Supervisor.']);
        }

        return $usuario;
    }
}
