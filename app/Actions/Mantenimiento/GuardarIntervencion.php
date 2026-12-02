<?php

namespace App\Actions\Mantenimiento;

use App\Actions\Medicion\ProcesarEfectosLectura;
use App\Actions\Medicion\RegistrarLectura;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\OrigenLectura;
use App\Enums\ResultadoIntervencion;
use App\Enums\TipoIntervencion;
use App\Models\Activo;
use App\Models\IntervencionMantenimiento;
use App\Models\LecturaMedidor;
use App\Models\Medidor;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\PeriodoIndisponibilidad;
use App\Models\PlanMantenimiento;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use App\Support\Medicion\Medida;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M6.3 (RF-051): registra o corrige la intervención técnica de una orden de trabajo.
 *
 * - Solo con la orden en ejecución y la autorización técnica vigente (M5.3): no hay registro técnico de un trabajo
 *   no autorizado, ni cambios durante la recepción (en revisión) o tras el cierre/cancelación.
 * - El activo, la ocurrencia y el plan se fijan desde la orden: con activo en la orden, la intervención es de ese
 *   activo; sin él, puede indicarse un activo del mismo proceso (y subárea, si la orden la tiene).
 * - El ejecutor es responsable de una actividad vigente de la orden.
 * - Un registro por orden (UNIQUE): un reenvío no duplica. Cada corrección exige motivo, parte de la revisión que
 *   se tenía a la vista (escritura condicional) y deja una revisión inmutable; la anterior se conserva.
 * - Avances, tareas y evidencias no se copian: siguen en las actividades. La revisión vigente entra en la huella de
 *   ejecución, por lo que corregir tras una conformidad exige una nueva recepción.
 * - B-26 (D-03 §2.5): la indisponibilidad se acredita vinculando un período B-25 del mismo activo; no se declaran
 *   minutos nuevos. Los minutos de intervenciones anteriores se conservan intactos como dato legado.
 */
class GuardarIntervencion
{
    public function __construct(
        private AutorizacionOrden $autorizacion,
        private RegistrarAuditoria $auditoria,
        private RegistrarLectura $lecturas,
        private ProcesarEfectosLectura $efectos,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  validados por GuardarIntervencionSolicitud
     * @param  bool  $correccion  false: registro inicial; true: corrección de la intervención existente
     */
    public function ejecutar(User $actor, Operacion $operacion, array $datos, bool $correccion): IntervencionMantenimiento
    {
        try {
            return DB::transaction(fn () => $this->guardar($actor, $operacion, $datos, $correccion));
        } catch (UniqueConstraintViolationException) {
            // Dos envíos simultáneos: el índice único conserva solo el primero.
            throw ValidationException::withMessages(['intervencion' => 'La intervención ya fue registrada o corregida por otra persona al mismo tiempo. Actualiza la página para ver la versión vigente.']);
        }
    }

    private function guardar(User $actor, Operacion $operacion, array $datos, bool $correccion): IntervencionMantenimiento
    {
        // Bloquear la orden serializa este registro con la solicitud de recepción y los cambios de estado.
        $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacion->getKey());
        Gate::forUser($actor)->authorize('participaEnIntervencion', $operacion);

        if ($operacion->estado !== EstadoOperacion::EnEjecucion) {
            throw ValidationException::withMessages(['intervencion' => match ($operacion->estado) {
                EstadoOperacion::EnRevision => 'La orden está en revisión: la intervención no se modifica mientras se decide la recepción técnica. Si la recepción se devuelve, podrás corregirla.',
                EstadoOperacion::Finalizada, EstadoOperacion::Cancelada => "La orden está «{$operacion->estado->etiqueta()}»: el registro técnico queda cerrado y se conserva sin cambios.",
                default => "La intervención se registra con la orden en ejecución. La orden está «{$operacion->estado->etiqueta()}».",
            }]);
        }
        if (($impedimento = $this->autorizacion->impedimentoParaContinuar($operacion, 'registrar la intervención')) !== null) {
            throw ValidationException::withMessages(['intervencion' => $impedimento]);
        }

        $actual = $operacion->intervencion()->lockForUpdate()->first();
        if (! $correccion && $actual !== null) {
            throw ValidationException::withMessages(['intervencion' => 'La orden ya tiene su intervención registrada. Para cambiarla, usa «Corregir intervención» e indica el motivo.']);
        }
        if ($correccion && $actual === null) {
            throw ValidationException::withMessages(['intervencion' => 'La orden todavía no tiene intervención registrada.']);
        }
        if ($correccion && (int) $datos['revision'] !== $actual->revision) {
            throw ValidationException::withMessages(['intervencion' => "Otra persona corrigió la intervención mientras la editabas (revisión vigente: {$actual->revision}). Revisa la versión actual antes de volver a corregirla."]);
        }

        $contenido = $this->contenido($operacion, $datos, $actual);

        if ($actual === null) {
            $ocurrencia = OcurrenciaMantenimiento::query()->where('operacion_id', $operacion->id)->first(['id', 'plan_mantenimiento_id']);
            $intervencion = (new IntervencionMantenimiento)->forceFill($contenido + [
                'operacion_id' => $operacion->id,
                'ocurrencia_mantenimiento_id' => $ocurrencia?->id,
                'plan_mantenimiento_id' => $ocurrencia?->plan_mantenimiento_id,
                'revision' => 1,
                'registrada_por_id' => $actor->id,
                'actualizada_por_id' => $actor->id,
            ]);
            $intervencion->save();
            $cambiados = IntervencionMantenimiento::CONTENIDO;
            $antes = [];
        } else {
            $antes = $this->comparable($actual->only(IntervencionMantenimiento::CONTENIDO));
            $cambiados = array_keys(array_diff_assoc($this->comparable($contenido), $antes));
            if ($cambiados === []) {
                throw ValidationException::withMessages(['intervencion' => 'No hay cambios respecto de la revisión vigente.']);
            }
            // Escritura condicional sobre la revisión leída: dos correcciones simultáneas no se pisan.
            $filas = IntervencionMantenimiento::query()->whereKey($actual->id)->where('revision', $actual->revision)
                ->update($this->paraBase($contenido) + ['revision' => $actual->revision + 1, 'actualizada_por_id' => $actor->id, 'updated_at' => now()]);
            if ($filas !== 1) {
                throw ValidationException::withMessages(['intervencion' => 'Otra persona corrigió la intervención al mismo tiempo. Actualiza la página.']);
            }
            $intervencion = $actual->refresh();
        }

        // Fase 4 (D-08 §3.2): una orden de un plan por uso registra la lectura del medidor del plan con la intervención.
        // Esa lectura será la referencia del ciclo siguiente cuando la recepción técnica sea conforme.
        $this->registrarLectura($actor, $operacion, $intervencion, $datos);

        $intervencion->revisiones()->forceCreate($contenido + [
            'numero' => $intervencion->revision,
            'motivo' => $correccion ? trim((string) $datos['motivo']) : null,
            'campos' => $correccion ? $cambiados : null,
            'autor_id' => $actor->id,
        ]);

        $this->auditar($actor, $operacion, $intervencion, $cambiados, $antes, $correccion);

        return $intervencion;
    }

    private function registrarLectura(User $actor, Operacion $operacion, IntervencionMantenimiento $intervencion, array $datos): void
    {
        $plan = $intervencion->plan_mantenimiento_id ? PlanMantenimiento::query()->find($intervencion->plan_mantenimiento_id) : null;
        if (! $plan || ! $plan->periodicidad?->usaUso() || $plan->medidor_id === null
            || LecturaMedidor::query()->where('intervencion_mantenimiento_id', $intervencion->id)->exists()) {
            return;
        }
        $medidor = Medidor::query()->with(['variable', 'activoMedido.proceso'])->lockForUpdate()->find($plan->medidor_id);
        if (! $medidor || ! $medidor->activo) {
            throw ValidationException::withMessages(['lectura_valor' => 'El medidor del plan no está vigente: el Supervisor debe registrar su sustitución antes de cerrar la intervención.']);
        }
        if (($datos['lectura_valor'] ?? null) === null || ($datos['lectura_medido_at'] ?? null) === null) {
            throw ValidationException::withMessages(['lectura_valor' => "La orden procede de un plan por uso: registra la lectura de {$medidor->variable->nombre} ({$medidor->variable->unidad}) y su fecha y hora de medición."]);
        }
        $medido = Medida::instante($datos['lectura_medido_at']);
        if ($medido !== null && $medido->lessThan(CarbonImmutable::instance($intervencion->inicio_real))) {
            throw ValidationException::withMessages(['lectura_medido_at' => 'La lectura debe medirse durante o después de la intervención.']);
        }
        try {
            $lectura = $this->lecturas->insertar($actor, $medidor, $datos['lectura_valor'], $datos['lectura_medido_at'], OrigenLectura::Intervencion,
                $operacion->id, $intervencion->id, null);
        } catch (ValidationException $error) {
            $claves = ['valor' => 'lectura_valor', 'medido_at' => 'lectura_medido_at'];
            throw ValidationException::withMessages(collect($error->errors())->mapWithKeys(fn ($m, $k) => [$claves[$k] ?? 'lectura_valor' => $m])->all());
        }
        $this->efectos->despuesDelCommit($lectura);
    }

    /** Valida las relaciones con filas bloqueadas y devuelve el contenido normalizado (instantes en UTC). */
    private function contenido(Operacion $operacion, array $datos, ?IntervencionMantenimiento $actual): array
    {
        $errores = [];

        // Activo: el de la orden; sin activo en la orden, uno del mismo alcance (o ninguno).
        $activoId = isset($datos['activo_id']) ? (int) $datos['activo_id'] : null;
        if ($operacion->activo_id !== null) {
            if ($activoId !== null && $activoId !== (int) $operacion->activo_id) {
                $errores['activo_id'] = 'La orden es de otro activo: la intervención solo puede registrarse sobre el activo de la orden.';
            }
            $activoId = (int) $operacion->activo_id;
        } elseif ($activoId !== null) {
            $activo = Activo::query()->lockForUpdate()->find($activoId, ['id', 'proceso_id', 'subarea_id', 'activo']);
            $conserva = $actual !== null && (int) $actual->activo_id === $activoId;
            $errores['activo_id'] = match (true) {
                $activo === null, $operacion->proceso_id === null, (int) $activo->proceso_id !== (int) $operacion->proceso_id,
                $operacion->subarea_id !== null && (int) $activo->subarea_id !== (int) $operacion->subarea_id => 'El activo no pertenece al alcance de la orden (su proceso y subárea).',
                ! $activo->activo && ! $conserva => 'El activo está inactivo: elige un activo habilitado del alcance de la orden.',
                default => null,
            };
        }

        // Tipo: preventiva si y solo si la orden procede de una ocurrencia preventiva (M6.2); correctiva si y solo si
        // procede de una necesidad correctiva (M6.4); en las órdenes generales, correctiva o inspección.
        $tipo = TipoIntervencion::from($datos['tipo']);
        $preventiva = OcurrenciaMantenimiento::query()->where('operacion_id', $operacion->id)->exists();
        $correctiva = OrdenCorrectiva::query()->where('operacion_id', $operacion->id)->exists();
        if ($preventiva && $tipo !== TipoIntervencion::Preventiva) {
            $errores['tipo'] = 'La orden procede de un plan preventivo: la intervención es preventiva. Una falla encontrada se describe en el diagnóstico y las recomendaciones.';
        } elseif ($correctiva && $tipo !== TipoIntervencion::Correctiva) {
            $errores['tipo'] = 'La orden procede de un reporte de falla: la intervención es correctiva.';
        } elseif (! $preventiva && $tipo === TipoIntervencion::Preventiva) {
            $errores['tipo'] = 'Solo las órdenes generadas por un plan preventivo registran intervenciones preventivas. Elige correctiva o inspección.';
        }
        // M6.4: en un correctivo, la falla detectada es obligatoria (puede diferir de la reportada).
        $fallaDetectada = isset($datos['falla_detectada']) && trim((string) $datos['falla_detectada']) !== '' ? trim((string) $datos['falla_detectada']) : null;
        if ($correctiva && $fallaDetectada === null) {
            $errores['falla_detectada'] = 'Describe la falla detectada: es obligatoria en las órdenes de mantenimiento correctivo.';
        }

        // Ejecutor: responsable de una actividad vigente; si cambia, con la cuenta activa.
        $ejecutorId = (int) $datos['ejecutor_id'];
        $responsable = $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)
            ->where('responsable_id', $ejecutorId)->exists();
        $ejecutorActivo = User::query()->whereKey($ejecutorId)->where('activo', true)->exists();
        if (! $responsable) {
            $errores['ejecutor_id'] = 'El responsable de ejecución debe ser responsable de una actividad vigente de la orden.';
        } elseif (! $ejecutorActivo && ($actual === null || (int) $actual->ejecutor_id !== $ejecutorId)) {
            $errores['ejecutor_id'] = 'La cuenta indicada como responsable de ejecución está desactivada.';
        }

        // Fechas reales en la zona de presentación; se guardan en UTC. No se registran trabajos futuros.
        // «!» evita que los segundos no indicados tomen la hora actual.
        $inicio = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $datos['inicio_real'], Operacion::ZONA)->utc();
        $fin = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $datos['fin_real'], Operacion::ZONA)->utc();
        if ($inicio->lessThan(CarbonImmutable::parse(Operacion::INSTANTE_MINIMO_UTC, 'UTC'))) {
            $errores['inicio_real'] = 'La fecha indicada está fuera del rango temporal admitido para este registro.';
        } elseif ($fin->lessThan($inicio)) {
            $errores['fin_real'] = 'La finalización real no puede ser anterior al inicio real.';
        } elseif ($fin->greaterThan(CarbonImmutable::now()->addMinute())) {
            $errores['fin_real'] = 'La finalización real no puede estar en el futuro: registra la intervención cuando haya terminado.';
        }

        $errores = array_filter($errores);
        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }

        // B-26 (D-03 §2.5): los minutos declarados con las reglas anteriores se conservan como dato legado; no se
        // aceptan minutos nuevos. El período vinculado se valida con su fila bloqueada.
        $legado = $actual?->indisponibilidad_minutos;
        $periodoId = $this->periodo($datos, $activoId, $inicio, $fin, $legado);

        $texto = fn (?string $valor) => $valor === null || trim($valor) === '' ? null : trim($valor);

        return [
            'activo_id' => $activoId,
            'tipo' => $tipo,
            'resultado' => ResultadoIntervencion::from($datos['resultado']),
            'inicio_real' => $inicio,
            'fin_real' => $fin,
            'ejecutor_id' => $ejecutorId,
            'indisponibilidad_minutos' => $legado,
            'falla_detectada' => $fallaDetectada,
            'diagnostico' => trim((string) $datos['diagnostico']),
            'trabajo_realizado' => trim((string) $datos['trabajo_realizado']),
            'observaciones' => $texto($datos['observaciones'] ?? null),
            'recomendaciones' => $texto($datos['recomendaciones'] ?? null),
            'periodo_indisponibilidad_id' => $periodoId,
        ];
    }

    /**
     * B-26: período B-25 del mismo activo cuyo intervalo coincide con el de la intervención (puede seguir abierto si
     * comenzó antes de que terminara el trabajo). Un período de otro activo, inexistente o fuera del intervalo se
     * rechaza sin revelar su contenido. Una intervención con minutos legados no se vincula: convertirlos requiere
     * una regla institucional.
     */
    private function periodo(array $datos, ?int $activoId, CarbonImmutable $inicio, CarbonImmutable $fin, ?int $legado): ?int
    {
        $periodoId = isset($datos['periodo_indisponibilidad_id']) ? (int) $datos['periodo_indisponibilidad_id'] : null;
        if ($periodoId === null) {
            return null;
        }
        if ($legado !== null) {
            throw ValidationException::withMessages(['periodo_indisponibilidad_id' => "La intervención conserva {$legado} minutos de indisponibilidad declarados con las reglas anteriores (dato legado). No se vincula a un período mientras no exista una regla aprobada para convertirlos."]);
        }
        if ($activoId === null) {
            throw ValidationException::withMessages(['periodo_indisponibilidad_id' => 'Indica el activo intervenido para vincular uno de sus períodos de indisponibilidad.']);
        }
        $periodo = PeriodoIndisponibilidad::query()->lockForUpdate()->find($periodoId, ['id', 'activo_id', 'inicio_real_at', 'fin_real_at']);
        if ($periodo === null || (int) $periodo->activo_id !== $activoId) {
            throw ValidationException::withMessages(['periodo_indisponibilidad_id' => 'El período indicado no pertenece al activo intervenido.']);
        }
        if ($periodo->inicio_real_at->greaterThan($fin) || ($periodo->fin_real_at !== null && $periodo->fin_real_at->lessThan($inicio))) {
            throw ValidationException::withMessages(['periodo_indisponibilidad_id' => 'El período no coincide en el tiempo con la intervención: debe haber comenzado antes de que terminara el trabajo y no haber terminado antes de que empezara.']);
        }

        return (int) $periodo->id;
    }

    /** Representación escalar estable para comparar el contenido. @return array<string, string|null> */
    private function comparable(array $contenido): array
    {
        return array_map(fn ($v) => match (true) {
            $v === null => null,
            $v instanceof \BackedEnum => $v->value,
            $v instanceof \DateTimeInterface => CarbonImmutable::instance($v)->utc()->format('Y-m-d H:i'),
            default => (string) $v,
        }, $contenido);
    }

    private function paraBase(array $contenido): array
    {
        return array_map(fn ($v) => match (true) {
            $v instanceof \BackedEnum => $v->value,
            $v instanceof \DateTimeInterface => CarbonImmutable::instance($v)->utc()->format('Y-m-d H:i:s'),
            default => $v,
        }, $contenido);
    }

    /** Bitácora de la orden: identificadores, claves y fechas; nunca falla, diagnóstico, trabajo, observaciones ni motivo. */
    private function auditar(User $actor, Operacion $operacion, IntervencionMantenimiento $intervencion, array $cambiados, array $antes, bool $correccion): void
    {
        $despues = $this->comparable($intervencion->only(IntervencionMantenimiento::CONTENIDO));
        $claves = ['tipo' => 'tipo_intervencion', 'resultado' => 'resultado_intervencion', 'inicio_real' => 'inicio_real', 'fin_real' => 'fin_real',
            'ejecutor_id' => 'ejecutor_id', 'indisponibilidad_minutos' => 'indisponibilidad_minutos', 'activo_id' => 'activo_intervenido_id',
            'periodo_indisponibilidad_id' => 'periodo_indisponibilidad_id'];
        $enteros = ['ejecutor_id', 'indisponibilidad_minutos', 'activo_id', 'periodo_indisponibilidad_id'];
        $valor = fn (string $campo, ?string $v) => $v !== null && in_array($campo, $enteros, true) ? (int) $v : $v;

        $valores = [
            'intervencion_id' => $intervencion->id,
            'intervencion_revision' => ['antes' => $correccion ? $intervencion->revision - 1 : null, 'despues' => $intervencion->revision],
        ];
        foreach ($claves as $campo => $clave) {
            if (in_array($campo, $cambiados, true)) {
                $valores[$clave] = ['antes' => $correccion ? $valor($campo, $antes[$campo] ?? null) : null, 'despues' => $valor($campo, $despues[$campo] ?? null)];
            }
        }

        $this->auditoria->registrarOperacion($correccion ? 'operacion.intervencion_corregida' : 'operacion.intervencion_registrada',
            $operacion, $actor, ['intervencion', ...$cambiados], $valores);
    }
}
