<?php

namespace App\Actions\Mantenimientos;

use App\Actions\Inventario\GestionSolicitudesMaterial;
use App\Actions\Tickets\GestionTickets;
use App\Enums\DisparadorMantenimiento;
use App\Enums\EjecucionMantenimiento;
use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\PeriodicidadMantenimiento;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Enums\TipoMantenimiento;
use App\Models\Activo;
use App\Models\EventoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\Medidor;
use App\Models\RevisionMantenimiento;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\Mantenimientos\UsoMedidor;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Zona;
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
            $activo = Activo::query()->lockForUpdate()->find($datos['activo_id']);
            if (! $activo || ! Gate::forUser($actor)->allows('gestionaActivo', [Mantenimiento::class, $activo])) {
                throw ValidationException::withMessages(['activo_id' => 'Selecciona un activo habilitado de una infraestructura a tu cargo.']);
            }
            // Ajuste del asesor: el encargado es un Supervisor de la infraestructura (por defecto, quien lo programa).
            $responsable = $this->supervisorApto(isset($datos['responsable_id']) && $datos['responsable_id'] !== '' ? (int) $datos['responsable_id'] : $actor->id, $activo);
            // «sin_validar_fecha» solo lo usan las cargas de historial (seeders): no está en las reglas de ningún formulario.
            if (empty($datos['sin_validar_fecha'])) {
                self::exigirFechaFutura($datos['fecha_programada'] ?? null, 'fecha_programada');
            }
            $tipo = TipoMantenimiento::from($datos['tipo']);
            $plan = $this->planPreventivo($tipo, $activo, $datos);
            $periodicidad = $plan['periodicidad'];

            $mantenimiento = new Mantenimiento;
            $mantenimiento->forceFill([
                'activo_id' => $activo->id, 'tipo' => $tipo, 'nombre' => $datos['nombre'], 'descripcion' => $datos['descripcion'] ?? null,
                'fecha_programada' => $datos['fecha_programada'],
                'fecha_fin_programacion' => ! $periodicidad->periodica() ? null : ($datos['fecha_fin_programacion'] ?? null),
                ...$plan,
                // Ajuste del asesor: lo que programa el Supervisor queda aprobado de una vez; el operador solo ejecuta.
                'supervisor_id' => $actor->id, 'responsable_id' => $responsable->id, 'estado' => EstadoMantenimiento::Aprobado,
                'aprobado_at' => now(), 'aprobado_por_id' => $actor->id,
                'recursos_utilizados' => $datos['recursos_utilizados'] ?? null, 'reporte_publico_id' => $datos['reporte_publico_id'] ?? null,
                'creado_por_id' => $actor->id,
                // SLA (docs/SLA_MANTENIMIENTOS.md): prioridad opcional, solo en correctivos.
                'prioridad' => $prioridad = $this->prioridad($tipo, $datos), 'prioridad_fijada_at' => $prioridad ? now() : null,
            ])->save();
            $mantenimiento->forceFill(['codigo' => sprintf('MNT-%06d', $mantenimiento->id)])->save();
            EventoMantenimiento::registrar($actor, 'mantenimiento.programado',
                $tipo->etiqueta().' · '.$periodicidad->etiqueta().' desde '.$mantenimiento->fecha_programada->format('d/m/Y'), ['mantenimiento_id' => $mantenimiento->id]);

            return $mantenimiento;
        });
    }

    /**
     * Plan v4: programación de un preventivo. Tiempo: periodicidad (también días concretos de la semana o «Pendiente
     * información»). Uso: cada N unidades de un medidor de uso acumulado del mismo activo (horas, km, ciclos…), con el
     * uso actual como referencia. Tiempo o uso: ambos, lo que ocurra primero. Otros tipos: única vez, sin disparador.
     *
     * @return array<string, mixed>
     */
    private function planPreventivo(TipoMantenimiento $tipo, Activo $activo, array $datos, ?Mantenimiento $actual = null): array
    {
        if ($tipo !== TipoMantenimiento::Preventivo) {
            return ['periodicidad' => PeriodicidadMantenimiento::Unica, 'dias_semana' => null, 'disparador' => DisparadorMantenimiento::Tiempo,
                'medidor_id' => null, 'intervalo_uso' => null, 'uso_referencia' => null];
        }
        $disparador = DisparadorMantenimiento::tryFrom((string) ($datos['disparador'] ?? '')) ?? $actual?->disparador ?? DisparadorMantenimiento::Tiempo;
        $periodicidad = $disparador === DisparadorMantenimiento::Uso
            ? PeriodicidadMantenimiento::Unica : PeriodicidadMantenimiento::from($datos['periodicidad'] ?? 'unica');
        $dias = null;
        if ($periodicidad === PeriodicidadMantenimiento::DiasSemana) {
            $lista = array_values(array_unique(array_filter(array_map('intval', (array) ($datos['dias_semana'] ?? [])), fn ($d) => $d >= 1 && $d <= 7)));
            sort($lista);
            if ($lista === []) {
                throw ValidationException::withMessages(['dias_semana' => 'Elige al menos un día de la semana.']);
            }
            $dias = implode(',', $lista);
        }
        $plan = ['periodicidad' => $periodicidad, 'dias_semana' => $dias, 'disparador' => $disparador, 'medidor_id' => null, 'intervalo_uso' => null, 'uso_referencia' => null];
        if (array_key_exists('periodo_texto', $datos)) {
            $plan['periodo_texto'] = is_string($datos['periodo_texto']) && trim($datos['periodo_texto']) !== '' ? trim($datos['periodo_texto']) : null;
        }
        if (! $disparador->usaMedidor()) {
            return $plan;
        }
        $medidor = Medidor::query()->with('variable')->whereKey((int) ($datos['medidor_id'] ?? 0))->where('activo_id', $activo->id)
            ->where('activo', true)->whereNull('retirado_at')->first();
        if ($medidor === null || ! $medidor->esUso()) {
            throw ValidationException::withMessages(['medidor_id' => 'Elige un medidor de uso acumulado activo de este mismo activo (horómetro, odómetro u otro).']);
        }
        $intervalo = (string) ($datos['intervalo_uso'] ?? '');
        if (! is_numeric($intervalo) || (float) $intervalo <= 0) {
            throw ValidationException::withMessages(['intervalo_uso' => 'El intervalo de uso debe ser mayor que cero.']);
        }
        $mismoMedidor = $actual !== null && (int) $actual->medidor_id === $medidor->id;

        return ['medidor_id' => $medidor->id, 'intervalo_uso' => number_format((float) $intervalo, 3, '.', ''),
            'uso_referencia' => $mismoMedidor ? $actual->uso_referencia : (UsoMedidor::acumulado($medidor->id) ?? (string) $medidor->base_acumulado)] + $plan;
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
            $actual = Mantenimiento::query()->with('activo.infraestructura')->lockForUpdate()->findOrFail($mantenimiento->id);
            if ($actual->estado->cerrado()) {
                throw ValidationException::withMessages(['responsable_id' => 'El mantenimiento ya está cerrado.']);
            }
            $operador = $this->supervisorApto($responsableId, $actual->activo);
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
            $actual = Mantenimiento::query()->with('activo.infraestructura')->lockForUpdate()->findOrFail($mantenimiento->id);
            Gate::forUser($actor)->authorize('editar', $actual);
            $plan = $this->planPreventivo($actual->tipo, $actual->activo, array_filter($datos, fn ($v) => $v !== null) + ['periodicidad' => $actual->periodicidad->value,
                'medidor_id' => $actual->medidor_id, 'intervalo_uso' => $actual->intervalo_uso, 'dias_semana' => $actual->diasSemana()], $actual);
            $periodicidad = $plan['periodicidad'];
            // Si cambia la periodicidad (o los días, el disparador o el intervalo de uso) y el texto de la matriz no se
            // cambió a mano, ese texto ya no es cierto: se quita del mantenimiento y de sus tareas que lo copiaban, para que
            // la matriz, los reportes y las pantallas muestren la periodicidad nueva.
            $textoAnterior = $actual->periodo_texto;
            $etiquetaAnterior = $actual->periodicidad->etiqueta();
            $planCambio = $plan['periodicidad'] !== $actual->periodicidad || $plan['dias_semana'] !== $actual->dias_semana
                || $plan['disparador'] !== $actual->disparador || (string) $plan['intervalo_uso'] !== (string) $actual->intervalo_uso;
            $textoQuitado = $planCambio && ($plan['periodo_texto'] ?? $textoAnterior) === $textoAnterior;
            if ($textoQuitado) {
                $plan['periodo_texto'] = null;
            }
            if (($datos['fecha_programada'] ?? null) !== $actual->fecha_programada?->format('Y-m-d')) {
                self::exigirFechaFutura($datos['fecha_programada'] ?? null, 'fecha_programada');
            }
            $nuevos = [
                'nombre' => $datos['nombre'], 'descripcion' => $datos['descripcion'] ?? null, ...$plan,
                'fecha_programada' => $datos['fecha_programada'],
                'fecha_fin_programacion' => ! $periodicidad->periodica() ? null : ($datos['fecha_fin_programacion'] ?? null),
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
            if ($textoQuitado) {
                $actual->tareas()->whereIn('periodo_texto', array_values(array_filter([$textoAnterior, $etiquetaAnterior])))->update(['periodo_texto' => null]);
            }
            $etiquetas = ['nombre' => 'nombre', 'descripcion' => 'descripción', 'periodicidad' => 'periodicidad', 'periodo_texto' => 'período de la matriz', 'fecha_programada' => 'fecha programada',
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
        Gate::forUser($actor)->authorize($estado === EstadoMantenimiento::Cancelado->value ? 'cancelar' : 'ejecutar', $mantenimiento);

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
            if ($nuevo === EstadoMantenimiento::Aprobado && ! Gate::forUser($actor)->allows('update', $actual)) {
                throw ValidationException::withMessages(['estado' => 'Solo el Supervisor del mantenimiento lo aprueba.']);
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
                    'resultado' => $observaciones ?? 'Revisión de calidad conforme.',
                    // Plan v4: quién lo ejecutó (interno, externo o mixto), fijado al cerrar para la comparación de costos.
                    'ejecucion' => EjecucionMantenimiento::desdeEjecutores($actual->tareas()->pluck('ejecutor'))])->save();
                EventoMantenimiento::registrar($actor, 'mantenimiento.finalizado', 'Revisión conforme'.($observaciones ? ' — '.$observaciones : ''), ['mantenimiento_id' => $actual->id]);
                // C-2: lo entregado y no usado vuelve al inventario; lo pedido sin entregar se cierra.
                app(GestionSolicitudesMaterial::class)->cerrarAlFinalizar($actor, $actual);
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
        if ($cerrado->tipo !== TipoMantenimiento::Preventivo || ! $cerrado->periodicidad->periodica()
            || Mantenimiento::withTrashed()->where('mantenimiento_origen_id', $cerrado->id)->exists()) {
            return null;
        }
        $base = CarbonImmutable::parse($cerrado->fecha_programada->toDateString());
        // La siguiente fecha del plan posterior a la programada (en «días específicos», el próximo día elegido).
        $fecha = collect($cerrado->periodicidad->fechas($base, $base->addYears(2), 3, $cerrado->diasSemana()))->first(fn ($f) => $f->gt($base));
        if ($fecha === null || ($cerrado->fecha_fin_programacion && $fecha->gt(CarbonImmutable::parse($cerrado->fecha_fin_programacion->toDateString())))) {
            return null;
        }
        $siguiente = new Mantenimiento;
        $siguiente->forceFill([
            'activo_id' => $cerrado->activo_id, 'tipo' => $cerrado->tipo, 'nombre' => $cerrado->nombre, 'descripcion' => $cerrado->descripcion,
            'periodicidad' => $cerrado->periodicidad,
            // Plan v4: el plan conserva su período de la matriz, días, disparador y medidor; el uso de referencia es el del cierre.
            'periodo_texto' => $cerrado->periodo_texto, 'dias_semana' => $cerrado->dias_semana, 'disparador' => $cerrado->disparador,
            'medidor_id' => $cerrado->medidor_id, 'intervalo_uso' => $cerrado->intervalo_uso,
            'uso_referencia' => $cerrado->medidor_id ? (UsoMedidor::acumulado((int) $cerrado->medidor_id) ?? $cerrado->uso_referencia) : null,
            'fecha_programada' => $fecha->toDateString(), 'fecha_fin_programacion' => $cerrado->fecha_fin_programacion?->toDateString(),
            // La ocurrencia siguiente continúa el plan ya aprobado por el Supervisor (ajuste del asesor, punto 20).
            'supervisor_id' => $cerrado->supervisor_id, 'responsable_id' => $cerrado->responsable_id, 'estado' => EstadoMantenimiento::Aprobado,
            'aprobado_at' => now(), 'aprobado_por_id' => $cerrado->aprobado_por_id ?? $actor->id,
            'creado_por_id' => $actor->id, 'mantenimiento_origen_id' => $cerrado->id,
        ])->save();
        $siguiente->forceFill(['codigo' => sprintf('MNT-%06d', $siguiente->id)])->save();
        $dias = (int) $base->diffInDays($fecha);
        foreach ($cerrado->tareas()->orderBy('id')->get() as $tarea) {
            // Plan v4: se conservan quién la ejecuta, la empresa y el período; el monto de contratación es de cada ocurrencia.
            $this->nuevaTarea($actor, $siguiente, ['descripcion' => $tarea->descripcion, 'responsable_id' => $tarea->responsable_id,
                'ejecutor' => $tarea->ejecutor, 'contratista_id' => $tarea->contratista_id, 'periodo_texto' => $tarea->periodo_texto,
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
        if (empty($datos['sin_validar_fecha'])) {
            self::exigirFechaFutura($datos['fecha_prevista'] ?? null, 'fecha_prevista');
        }
        $tarea->forceFill(['mantenimiento_id' => $mantenimiento->id, 'descripcion' => $datos['descripcion'],
            'responsable_id' => $datos['responsable_id'] ?? null, 'fecha_prevista' => $datos['fecha_prevista'],
            'estado' => EstadoTareaTrabajo::Pendiente, 'creado_por_id' => $actor->id,
            // Plan v4: personal interno o empresa externa, monto de contratación y período de la matriz.
            'ejecutor' => ($datos['ejecutor'] ?? 'propio') === 'contratista' ? 'contratista' : 'propio',
            'contratista_id' => $datos['contratista_id'] ?? null, 'costo_contratacion' => $datos['costo_contratacion'] ?? null,
            'periodo_texto' => isset($datos['periodo_texto']) && $datos['periodo_texto'] !== '' ? $datos['periodo_texto'] : null])->save();
        EventoMantenimiento::registrar($actor, 'tarea.creada', $tarea->descripcion, ['mantenimiento_id' => $mantenimiento->id, 'tarea_trabajo_id' => $tarea->id]);

        return $tarea;
    }

    /** Ajuste del asesor: la tarea la ejecuta un operador que trabaja en la infraestructura del activo. */
    public function operadorApto(int $usuarioId, Activo $activo): User
    {
        $usuario = User::query()->where('activo', true)->where('rol', Rol::Operador->value)->find($usuarioId);
        if (! $usuario || $activo->infraestructura_id === null
            || ! in_array((int) $activo->infraestructura_id, app(AlcanceInfraestructura::class)->deTrabajo($usuario), true)) {
            throw ValidationException::withMessages(['responsable_id' => 'El responsable de la tarea debe ser un operador de la infraestructura del activo.']);
        }

        return $usuario;
    }

    /** Ajuste del asesor: el encargado de un mantenimiento es un Supervisor de la infraestructura del activo. */
    public function supervisorApto(int $usuarioId, Activo $activo): User
    {
        $usuario = User::query()->where('activo', true)->where('rol', Rol::Supervisor->value)->find($usuarioId);
        if (! $usuario || $activo->infraestructura_id === null || ! app(AlcanceInfraestructura::class)->gestiona($usuario, (int) $activo->infraestructura_id)) {
            throw ValidationException::withMessages(['responsable_id' => 'El encargado del mantenimiento debe ser un Supervisor de la infraestructura.']);
        }

        return $usuario;
    }

    /** Ajuste del asesor: no se programan fechas que ya pasaron (fecha civil de la organización). */
    public static function exigirFechaFutura(mixed $fecha, string $campo): void
    {
        if (is_string($fecha) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) && $fecha < Zona::hoy()) {
            throw ValidationException::withMessages([$campo => 'La fecha no puede ser anterior a hoy.']);
        }
    }
}
