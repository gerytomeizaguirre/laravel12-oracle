<?php

namespace App\Actions\Mantenimientos;

use App\Actions\Tickets\GestionTickets;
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
use App\Models\RevisionMantenimiento;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use Carbon\CarbonImmutable;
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

    /**
     * Cambio de estado del ciclo: el Supervisor aprueba y cancela; quien ejecuta inicia y envía a revisión cuando
     * todas las tareas están completas. Cerrar o devolver a ejecución se hace con revisar().
     */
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
                throw ValidationException::withMessages(['estado' => 'Transición no permitida desde «'.$actual->estado->etiqueta().'».'
                    .($actual->estado === EstadoMantenimiento::EnRevision ? ' Registra la revisión de calidad para cerrarlo o devolverlo a ejecución.' : '')]);
            }
            if (in_array($nuevo, [EstadoMantenimiento::Aprobado, EstadoMantenimiento::Cancelado], true) && ! Gate::forUser($actor)->allows('update', $actual)) {
                throw ValidationException::withMessages(['estado' => 'Solo el Supervisor del mantenimiento lo aprueba o lo cancela.']);
            }
            if ($nuevo === EstadoMantenimiento::EnRevision) {
                $pendientes = $actual->tareas()->where('estado', '!=', EstadoTareaTrabajo::Completada->value)->count();
                if ($pendientes > 0) {
                    throw ValidationException::withMessages(['estado' => "Hay {$pendientes} tarea(s) sin completar. Complétalas o elimínalas con motivo antes de enviar a revisión."]);
                }
            }
            if ($nuevo === EstadoMantenimiento::Cancelado && trim((string) $comentario) === '') {
                throw ValidationException::withMessages(['comentario' => 'Indica el motivo.']);
            }
            $actual->forceFill(['estado' => $nuevo]
                + ($nuevo === EstadoMantenimiento::Aprobado ? ['aprobado_at' => now(), 'aprobado_por_id' => $actor->id] : [])
                + ($nuevo === EstadoMantenimiento::EnEjecucion ? ['iniciado_at' => $actual->iniciado_at ?? now()] : [])
                + ($nuevo === EstadoMantenimiento::EnRevision ? ['revision_solicitada_at' => now()] : []))->save();
            EventoMantenimiento::registrar($actor, 'mantenimiento.'.$nuevo->value, $comentario, ['mantenimiento_id' => $actual->id]);
            if ($nuevo === EstadoMantenimiento::Cancelado) {
                // Su ticket, si lo tiene, vuelve a evaluación para decidir de nuevo.
                app(GestionTickets::class)->alTerminarCorrectivo($actor, $actual, false);
            }

            return $actual;
        });
    }

    /** Inicio automático: el primer avance de una tarea en un mantenimiento aprobado lo pone en ejecución. */
    public function iniciarPorAvance(User $actor, Mantenimiento $actual): void
    {
        if ($actual->estado !== EstadoMantenimiento::Aprobado) {
            return;
        }
        $actual->forceFill(['estado' => EstadoMantenimiento::EnEjecucion, 'iniciado_at' => $actual->iniciado_at ?? now()])->save();
        EventoMantenimiento::registrar($actor, 'mantenimiento.en_ejecucion', 'Inicio con el primer avance de una tarea.', ['mantenimiento_id' => $actual->id]);
    }

    /**
     * Revisión de calidad del Supervisor (mantenimiento En revisión). Conforme, con toda la lista de verificación
     * marcada, cierra el mantenimiento y, si es preventivo periódico, programa la siguiente ocurrencia. No conforme
     * exige observaciones, reabre las tareas elegidas y devuelve el mantenimiento a ejecución.
     *
     * @param  list<string>  $lista  Puntos marcados de RevisionMantenimiento::LISTA.
     * @param  list<int>  $reabrir  Tareas completadas que se reabren (no conforme).
     */
    public function revisar(User $actor, Mantenimiento $mantenimiento, bool $conforme, array $lista, ?string $observaciones, array $reabrir = []): RevisionMantenimiento
    {
        Gate::forUser($actor)->authorize('update', $mantenimiento);

        return DB::transaction(function () use ($actor, $mantenimiento, $conforme, $lista, $observaciones, $reabrir) {
            $actual = Mantenimiento::query()->lockForUpdate()->findOrFail($mantenimiento->id);
            if ($actual->estado !== EstadoMantenimiento::EnRevision) {
                throw ValidationException::withMessages(['revision' => 'Solo se revisa un mantenimiento enviado a revisión.']);
            }
            $lista = array_values(array_intersect(array_keys(RevisionMantenimiento::LISTA), $lista));
            $observaciones = trim((string) $observaciones) === '' ? null : trim((string) $observaciones);
            if ($conforme && count($lista) !== count(RevisionMantenimiento::LISTA)) {
                throw ValidationException::withMessages(['lista' => 'Para cerrarlo como conforme marca todos los puntos de la lista de verificación.']);
            }
            $tareas = collect();
            if (! $conforme) {
                if ($observaciones === null) {
                    throw ValidationException::withMessages(['observaciones' => 'Indica qué debe corregirse.']);
                }
                $tareas = $actual->tareas()->whereIn('id', $reabrir)->lockForUpdate()->get();
                if ($tareas->isEmpty() && $actual->tareas()->exists()) {
                    throw ValidationException::withMessages(['reabrir' => 'Elige al menos una tarea para reabrir.']);
                }
            }
            $revision = new RevisionMantenimiento;
            $revision->forceFill(['mantenimiento_id' => $actual->id, 'revisor_id' => $actor->id, 'conforme' => $conforme,
                'lista' => $lista, 'observaciones' => $observaciones])->save();

            if ($conforme) {
                $actual->forceFill(['estado' => EstadoMantenimiento::Finalizado, 'finalizado_at' => now(),
                    'resultado' => $observaciones ?? 'Revisión de calidad conforme.'])->save();
                EventoMantenimiento::registrar($actor, 'mantenimiento.finalizado', 'Revisión conforme'.($observaciones ? ' — '.$observaciones : ''), ['mantenimiento_id' => $actual->id]);
                $this->programarSiguiente($actor, $actual);
                // Correctivo generado desde un ticket: el cierre lo resuelve.
                app(GestionTickets::class)->alTerminarCorrectivo($actor, $actual, true);
            } else {
                foreach ($tareas as $tarea) {
                    $tarea->forceFill(['estado' => EstadoTareaTrabajo::Reabierta, 'completada_at' => null, 'reabierta_at' => now()])->save();
                    EventoMantenimiento::registrar($actor, 'tarea.reabierta', $tarea->descripcion.' — '.$observaciones,
                        ['mantenimiento_id' => $actual->id, 'tarea_trabajo_id' => $tarea->id]);
                }
                $actual->forceFill(['estado' => EstadoMantenimiento::EnEjecucion, 'revision_solicitada_at' => null])->save();
                EventoMantenimiento::registrar($actor, 'mantenimiento.revision_no_conforme', $observaciones, ['mantenimiento_id' => $actual->id]);
            }

            return $revision;
        });
    }

    /**
     * Preventivo periódico cerrado: programa la siguiente fecha (dentro del fin de programación, si lo hay) con sus
     * tareas como pendientes, desplazadas lo mismo que la fecha. Una sola siguiente ocurrencia por origen.
     */
    private function programarSiguiente(User $actor, Mantenimiento $cerrado): ?Mantenimiento
    {
        if ($cerrado->tipo !== TipoMantenimiento::Preventivo || $cerrado->periodicidad === PeriodicidadMantenimiento::Unica
            || Mantenimiento::withTrashed()->where('mantenimiento_origen_id', $cerrado->id)->exists()) {
            return null;
        }
        $base = CarbonImmutable::parse($cerrado->fecha_programada->toDateString());
        $fecha = $cerrado->periodicidad->fechas($base, $base->addYears(2), 2)[1] ?? null;
        if ($fecha === null || ($cerrado->fecha_fin_programacion && $fecha->gt(CarbonImmutable::parse($cerrado->fecha_fin_programacion->toDateString())))) {
            return null;
        }
        $siguiente = new Mantenimiento;
        $siguiente->forceFill([
            'activo_id' => $cerrado->activo_id, 'tipo' => $cerrado->tipo, 'nombre' => $cerrado->nombre, 'descripcion' => $cerrado->descripcion,
            'catalogo_actividad_id' => $cerrado->catalogo_actividad_id, 'periodicidad' => $cerrado->periodicidad,
            'fecha_programada' => $fecha->toDateString(), 'fecha_fin_programacion' => $cerrado->fecha_fin_programacion?->toDateString(),
            'supervisor_id' => $cerrado->supervisor_id, 'responsable_id' => $cerrado->responsable_id, 'estado' => EstadoMantenimiento::Programado,
            'creado_por_id' => $actor->id, 'mantenimiento_origen_id' => $cerrado->id,
        ])->save();
        $siguiente->forceFill(['codigo' => sprintf('MNT-%06d', $siguiente->id)])->save();
        $dias = (int) $base->diffInDays($fecha);
        foreach ($cerrado->tareas()->orderBy('id')->get() as $tarea) {
            $this->nuevaTarea($actor, $siguiente, ['descripcion' => $tarea->descripcion, 'responsable_id' => $tarea->responsable_id,
                'fecha_prevista' => CarbonImmutable::parse($tarea->fecha_prevista->toDateString())->addDays($dias)->toDateString()]);
        }
        EventoMantenimiento::registrar($actor, 'mantenimiento.programado', 'Siguiente ocurrencia de '.$cerrado->codigo.' para el '.$fecha->format('d/m/Y'),
            ['mantenimiento_id' => $siguiente->id]);
        EventoMantenimiento::registrar($actor, 'mantenimiento.siguiente_programado', $siguiente->codigo.' · '.$fecha->format('d/m/Y'), ['mantenimiento_id' => $cerrado->id]);

        return $siguiente;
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
