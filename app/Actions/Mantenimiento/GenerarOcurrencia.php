<?php

namespace App\Actions\Mantenimiento;

use App\Actions\Actividades\ValidarAsignacionActividad;
use App\Actions\Operaciones\VerificarResponsablesOperacion;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\CriterioOcurrencia;
use App\Enums\EstadoActividad;
use App\Enums\EstadoCicloMantenimiento;
use App\Enums\EstadoOcurrencia;
use App\Enums\EstadoOperacion;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\CatalogoActividad;
use App\Models\CicloMantenimiento;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\VersionCatalogoActividad;
use App\Queries\Mantenimiento\VigenciaPlan;
use App\Support\Mantenimiento\CalendarioPreventivo;
use Carbon\CarbonImmutable;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PDOException;
use Throwable;

/**
 * M6.2: procesa la próxima ocurrencia de UN plan en una transacción propia.
 *
 * Resultados: generada · existente (otra ejecución ya la resolvió o la está resolviendo) · bloqueada · vencida ·
 * fallida · conflicto · sin_pendientes · inactivo.
 *
 * Idempotencia sin depender de bloqueos de fila (SQLite y Percona se comportan distinto):
 * 1. UNIQUE (plan, clave_hito) (Fase 4; antes plan + fecha): dos procesos no pueden insertar la misma ocurrencia; el perdedor recibe una
 *    violación de unicidad, se revierte entero y cuenta como «existente».
 * 2. Reclamación condicional de una ocurrencia pendiente (UPDATE … WHERE estado NO resuelto).
 * 3. Avance condicional del plan (UPDATE … WHERE proxima_fecha = fecha procesada): si otro proceso ya avanzó, se
 *    revierte todo. lockForUpdate serializa además en InnoDB.
 *
 * Ocurrencia, orden, actividad, transiciones, auditoría y avance del plan se confirman juntos o no se confirma nada:
 * nunca queda una orden huérfana. Si falta configuración, no se crea una orden incompleta y la fecha no avanza.
 * Nunca se crean solicitudes de autorización: la orden nace en borrador (M5.3 intacto).
 */
class GenerarOcurrencia
{
    use DetectsConcurrencyErrors;

    public function __construct(
        private RegistrarAuditoria $auditoria,
        private VigenciaPlan $vigencia,
        private CalendarioPreventivo $calendario,
        private VerificarResponsablesOperacion $responsables,
        private ValidarAsignacionActividad $asignacion,
    ) {}

    /** @return array{resultado: string, fecha: ?string, ocurrencia_id: ?int, operacion_id: ?int} */
    public function ejecutar(int $planId, CarbonImmutable $hoy, CarbonImmutable $limite, string $lote, string $origen = 'programador'): array
    {
        $fecha = null;
        try {
            return DB::transaction(function () use ($planId, $hoy, $limite, $lote, $origen, &$fecha) {
                return $this->paso($planId, $hoy, $limite, $lote, $origen, $fecha);
            });
        } catch (UniqueConstraintViolationException) {
            return $this->resultado('existente', $fecha);
        } catch (ValidationException $error) {
            // Detectado con filas bloqueadas durante la creación: se revirtió todo y se registra el bloqueo.
            $motivos = array_values(array_unique(array_map(fn ($clave) => $clave === 'responsable_id' ? 'ejecutor_id' : $clave, array_keys($error->errors()))));

            return $this->registrarSinOrden($planId, $fecha, EstadoOcurrencia::Bloqueada, $motivos, $lote, $origen);
        } catch (ConflictoProgramacion) {
            return $this->resultado('existente', $fecha);
        } catch (QueryException|PDOException $error) {
            if ($this->causedByConcurrencyError($error)) {
                return $this->resultado('conflicto', $fecha);
            }
            Log::warning('Programación preventiva: error de base de datos al generar.', ['plan_id' => $planId, 'error' => class_basename($error)]);

            return $this->registrarSinOrden($planId, $fecha, EstadoOcurrencia::Fallida, ['error'], $lote, $origen);
        } catch (Throwable $error) {
            Log::warning('Programación preventiva: error inesperado al generar.', ['plan_id' => $planId, 'error' => class_basename($error)]);

            return $this->registrarSinOrden($planId, $fecha, EstadoOcurrencia::Fallida, ['error'], $lote, $origen);
        }
    }

    private function paso(int $planId, CarbonImmutable $hoy, CarbonImmutable $limite, string $lote, string $origen, ?string &$fecha): array
    {
        $plan = PlanMantenimiento::query()->lockForUpdate()->find($planId);
        if (! $plan || ! $plan->activo) {
            return $this->resultado('inactivo', null);
        }
        if ($plan->proxima_fecha === null || $plan->proxima_fecha->format('Y-m-d') > $limite->toDateString()) {
            return $this->resultado('sin_pendientes', null);
        }
        $fecha = $plan->proxima_fecha->format('Y-m-d');
        $ocurrencia = $this->ocurrencia($plan->id, $fecha);

        if ($ocurrencia?->estado->resuelta()) {
            // Ya resuelta (p. ej., omitida en paralelo): solo se recoloca la próxima fecha, sin generar nada.
            $this->avanzarPlan($plan, $fecha);

            return $this->resultado('existente', $fecha, $ocurrencia);
        }
        if ($fecha < $hoy->toDateString()) {
            // D-08 provisional: nada retroactivo. Queda pendiente de revisión y la fecha NO avanza.
            $ocurrencia = $this->marcar($plan, $ocurrencia, $fecha, EstadoOcurrencia::Vencida, [], $lote, $origen, false);

            return $this->resultado('vencida', $fecha, $ocurrencia);
        }
        $impedimentos = $this->vigencia->impedimentos($plan);
        unset($impedimentos['fecha_inicio']);
        $motivos = array_keys($impedimentos + $this->vigencia->faltantesGeneracion($plan));
        if ($motivos !== []) {
            $ocurrencia = $this->marcar($plan, $ocurrencia, $fecha, EstadoOcurrencia::Bloqueada, $motivos, $lote, $origen, true);

            return $this->resultado('bloqueada', $fecha, $ocurrencia);
        }

        $ocurrencia = $this->reclamar($plan, $ocurrencia, $fecha, $lote, $origen);
        [$operacion, $actividad] = $this->crearOrden($plan, CarbonImmutable::parse($fecha, Operacion::ZONA));

        $ocurrencia->forceFill(['operacion_id' => $operacion->id, 'version_catalogo_actividad_id' => $plan->version_catalogo_actividad_id,
            'generada_at' => now(), 'motivos' => null])->save();
        $siguiente = $this->avanzarPlan($plan, $fecha);

        $this->auditoria->registrarPlan('plan_mantenimiento.ocurrencia_generada', $plan, null, ['ocurrencia', 'operacion_id', 'proxima_fecha'], [
            'ocurrencia_id' => $ocurrencia->id, 'fecha_programada' => $fecha, 'estado_ocurrencia' => EstadoOcurrencia::Generada->value,
            'operacion_id' => $operacion->id, 'actividad_id' => $actividad->id, 'origen' => $origen, 'lote' => $lote,
            'proxima_fecha' => ['antes' => $fecha, 'despues' => $siguiente],
        ]);

        return $this->resultado('generada', $fecha, $ocurrencia, $operacion->id);
    }

    /**
     * E2.3A: sin FOR UPDATE sobre una ocurrencia inexistente. En InnoDB esa lectura bloqueaba el hueco de
     * (plan, fecha) hasta el supremum y dos planes distintos se interbloqueaban al insertar su ocurrencia (el perdedor
     * acababa en «conflicto» sin generar). Toda escritura de ocurrencias bloquea antes su plan (aquí, OmitirOcurrencia y
     * GuardarPlanMantenimiento), y esta lectura simple es la primera de la transacción tras ese bloqueo: su instantánea
     * ve todo lo confirmado. La UNIQUE (plan, fecha) sigue decidiendo cualquier otra carrera. Una fila existente se
     * bloquea por su clave primaria y se relee en su última versión confirmada, como antes.
     */
    private function ocurrencia(int $planId, string $fecha): ?OcurrenciaMantenimiento
    {
        $previa = OcurrenciaMantenimiento::query()->where('plan_mantenimiento_id', $planId)->where('clave_hito', self::claveTiempo($fecha))->first();

        return $previa === null ? null : OcurrenciaMantenimiento::query()->lockForUpdate()->find($previa->id);
    }

    /** Inserta la ocurrencia (UNIQUE la protege) o reclama una pendiente con una escritura condicional. */
    private function reclamar(PlanMantenimiento $plan, ?OcurrenciaMantenimiento $ocurrencia, string $fecha, string $lote, string $origen): OcurrenciaMantenimiento
    {
        $ahora = now();
        if ($ocurrencia === null) {
            $ocurrencia = (new OcurrenciaMantenimiento)->forceFill(['plan_mantenimiento_id' => $plan->id, 'fecha_programada' => $fecha,
                'criterio' => CriterioOcurrencia::Tiempo, 'clave_hito' => self::claveTiempo($fecha), 'estado' => EstadoOcurrencia::Generada, 'origen' => $origen, 'lote' => $lote, 'intentos' => 1,
                'primer_intento_at' => $ahora, 'ultimo_intento_at' => $ahora]);
            $ocurrencia->save();

            return $ocurrencia;
        }
        $reclamada = OcurrenciaMantenimiento::query()->whereKey($ocurrencia->id)->whereNull('operacion_id')
            ->whereNotIn('estado', EstadoOcurrencia::valoresResueltos())
            ->update(['estado' => EstadoOcurrencia::Generada->value, 'origen' => $origen, 'lote' => $lote, 'intentos' => $ocurrencia->intentos + 1,
                'primer_intento_at' => $ocurrencia->primer_intento_at ?? $ahora, 'ultimo_intento_at' => $ahora, 'updated_at' => $ahora]);
        if ($reclamada !== 1) {
            throw new ConflictoProgramacion;
        }

        return $ocurrencia->refresh();
    }

    /**
     * Orden M5 en borrador con una actividad de la versión FIJADA en el plan. Todo se revalida con filas bloqueadas
     * (sin actor: las reglas de alcance del actor no aplican al sistema; las de la orden sí).
     *
     * @return array{0: Operacion, 1: Actividad}
     */
    private function crearOrden(PlanMantenimiento $plan, CarbonImmutable $fecha): array
    {
        $proceso = Proceso::query()->lockForUpdate()->find($plan->proceso_id);
        $subarea = $plan->subarea_id ? Subarea::query()->lockForUpdate()->find($plan->subarea_id) : null;
        $activo = $plan->activo_id ? Activo::query()->lockForUpdate()->find($plan->activo_id) : null;
        $plantilla = CatalogoActividad::query()->lockForUpdate()->find($plan->catalogo_actividad_id);
        $version = VersionCatalogoActividad::query()->whereKey($plan->version_catalogo_actividad_id)
            ->where('catalogo_actividad_id', $plan->catalogo_actividad_id)->first();
        $falla = fn (string $campo) => throw ValidationException::withMessages([$campo => OcurrenciaMantenimiento::MOTIVOS[$campo]]);

        if (! $proceso?->activo) {
            $falla('proceso_id');
        }
        if ($subarea && (! $subarea->activo || (int) $subarea->proceso_id !== (int) $proceso->id)) {
            $falla('subarea_id');
        }
        if ($activo && (! $activo->activo || (int) $activo->proceso_id !== (int) $proceso->id || (int) $activo->subarea_id !== (int) $plan->subarea_id)) {
            $falla('activo_id');
        }
        if (! $plantilla?->activo || ! $this->vigencia->plantillaAplicable($plantilla, $proceso, $subarea, $activo)) {
            $falla('catalogo_actividad_id');
        }
        if (! $version) {
            $falla('version_catalogo_actividad_id');
        }
        if ($proceso->area_id === null) {
            $falla('area_id');
        }
        $this->responsables->areaActiva((int) $proceso->area_id);
        $this->responsables->supervisorDelArea((int) $proceso->area_id, (int) $plan->supervisor_id);
        $this->responsables->supervisorDelProceso((int) $plan->supervisor_id, (int) $proceso->id);

        $limite = $fecha->addDays((int) $plan->plazo_dias);
        $nombre = mb_substr($plan->nombre, 0, 135).' · '.$fecha->format('d/m/Y');
        $operacion = (new Operacion)->forceFill([
            'proceso_id' => $proceso->id, 'subarea_id' => $plan->subarea_id, 'activo_id' => $plan->activo_id,
            'nombre' => $nombre,
            'objetivo' => "Mantenimiento preventivo programado por el plan {$plan->codigo} para el {$fecha->format('d/m/Y')}.",
            'descripcion' => null,
            'area_id' => $proceso->area_id, 'supervisor_id' => $plan->supervisor_id, 'prioridad' => $plan->prioridad,
            'fecha_inicio' => $fecha->toDateString(), 'fecha_limite' => $limite->toDateString(),
            'estado' => EstadoOperacion::Borrador, 'creado_por_id' => null,
        ]);
        $operacion->save();
        $operacion->forceFill(['codigo' => sprintf('OP-%d-%05d', now(Operacion::ZONA)->year, $operacion->id)])->save();
        $operacion->transiciones()->forceCreate(['estado_anterior' => null, 'estado_nuevo' => EstadoOperacion::Borrador, 'user_id' => null]);
        $valores = [];
        foreach (['codigo', 'area_id', 'supervisor_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado', 'proceso_id', 'subarea_id', 'activo_id'] as $campo) {
            if ($operacion->getAttributes()[$campo] !== null) {
                $valores[$campo] = ['antes' => null, 'despues' => $operacion->getAttributes()[$campo]];
            }
        }
        $this->auditoria->registrarOperacion('operacion.creada', $operacion, null,
            ['codigo', 'nombre', 'objetivo', 'area_id', 'supervisor_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado', ...array_keys(array_intersect_key($valores, array_flip(['proceso_id', 'subarea_id', 'activo_id'])))], $valores);

        // Ejecutor: mismas reglas que una actividad creada a mano (Operador activo del área con el proceso asignado).
        $this->asignacion->responsable($operacion, (int) $plan->ejecutor_id);
        $actividad = (new Actividad)->forceFill([
            'operacion_id' => $operacion->id,
            'catalogo_actividad_id' => $plan->catalogo_actividad_id,
            'version_catalogo_actividad_id' => $version->id,
            'nombre' => $version->nombre,
            'descripcion' => $version->descripcion ?: ($version->objetivo ?: "Actividad preventiva según la plantilla {$plantilla->codigo}, versión {$version->numero}."),
            'responsable_id' => $plan->ejecutor_id, 'prioridad' => $plan->prioridad, 'estado' => EstadoActividad::Pendiente, 'avance_manual' => 0,
            'fecha_inicio' => $fecha->toDateString(), 'fecha_limite' => $limite->toDateString(), 'creado_por_id' => null,
        ]);
        $actividad->save();
        $actividad->forceFill(['codigo' => sprintf('ACT-%d-%05d', now(Operacion::ZONA)->year, $actividad->id)])->save();
        $actividad->transiciones()->forceCreate(['estado_anterior' => null, 'estado_nuevo' => EstadoActividad::Pendiente, 'user_id' => null]);
        $valoresActividad = ['tareas' => ['antes' => null, 'despues' => 0]];
        foreach (['codigo', 'operacion_id', 'responsable_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado', 'catalogo_actividad_id', 'version_catalogo_actividad_id'] as $campo) {
            $valoresActividad[$campo] = ['antes' => null, 'despues' => $actividad->getAttributes()[$campo]];
        }
        $this->auditoria->registrarActividad('actividad.creada', $actividad, null,
            ['codigo', 'operacion_id', 'nombre', 'descripcion', 'responsable_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado', 'tareas',
                'catalogo_actividad_id', 'version_catalogo_actividad_id'], $valoresActividad);

        return [$operacion, $actividad];
    }

    /** Avance condicional de la próxima fecha: solo si sigue siendo la fecha procesada. */
    private function avanzarPlan(PlanMantenimiento $plan, string $fecha): ?string
    {
        $siguiente = $this->calendario->siguienteDespuesDe($plan, CarbonImmutable::parse($fecha, Operacion::ZONA));
        $plan->proxima_fecha = $siguiente?->toDateString();
        $nuevo = $plan->getAttributes()['proxima_fecha'];
        $avanzado = PlanMantenimiento::query()->whereKey($plan->id)->where('proxima_fecha', $plan->getRawOriginal('proxima_fecha'))
            ->update(['proxima_fecha' => $nuevo, 'updated_at' => now()]);
        if ($avanzado !== 1) {
            throw new ConflictoProgramacion;
        }
        $plan->syncOriginalAttribute('proxima_fecha');

        return $siguiente?->toDateString();
    }

    /** Registra una ocurrencia sin orden (bloqueada o vencida) dentro de la transacción en curso; no avanza la fecha. */
    private function marcar(PlanMantenimiento $plan, ?OcurrenciaMantenimiento $ocurrencia, string $fecha, EstadoOcurrencia $estado,
        array $motivos, string $lote, string $origen, bool $intento): OcurrenciaMantenimiento
    {
        sort($motivos);
        $ahora = now();
        $cambia = $ocurrencia === null || $ocurrencia->estado !== $estado || ($ocurrencia->motivos ?? []) !== ($motivos ?: []);
        $ocurrencia ??= (new OcurrenciaMantenimiento)->forceFill(['plan_mantenimiento_id' => $plan->id, 'fecha_programada' => $fecha,
            'criterio' => CriterioOcurrencia::Tiempo, 'clave_hito' => self::claveTiempo($fecha), 'origen' => $origen, 'intentos' => 0, 'primer_intento_at' => $intento ? $ahora : null]);
        $ocurrencia->forceFill(['estado' => $estado, 'motivos' => $motivos ?: null, 'lote' => $lote,
            'intentos' => $ocurrencia->intentos + ($intento ? 1 : 0), 'ultimo_intento_at' => $intento ? $ahora : $ocurrencia->ultimo_intento_at]);
        $ocurrencia->primer_intento_at ??= $intento ? $ahora : null;
        $ocurrencia->save();
        if ($cambia) {
            $this->auditarSinOrden($plan, $ocurrencia, $origen, $lote);
        }

        return $ocurrencia;
    }

    /** Tras una transacción revertida: registra el bloqueo o el fallo en otra transacción, sin crear nada más. */
    private function registrarSinOrden(int $planId, ?string $fecha, EstadoOcurrencia $estado, array $motivos, string $lote, string $origen): array
    {
        if ($fecha === null) {
            return $this->resultado($estado === EstadoOcurrencia::Fallida ? 'fallida' : 'bloqueada', null);
        }
        try {
            return DB::transaction(function () use ($planId, $fecha, $estado, $motivos, $lote, $origen) {
                $plan = PlanMantenimiento::query()->lockForUpdate()->find($planId);
                if (! $plan || $plan->proxima_fecha?->format('Y-m-d') !== $fecha) {
                    return $this->resultado('existente', $fecha);
                }
                $ocurrencia = $this->ocurrencia($planId, $fecha);
                if ($ocurrencia?->estado->resuelta()) {
                    return $this->resultado('existente', $fecha, $ocurrencia);
                }
                $ocurrencia = $this->marcar($plan, $ocurrencia, $fecha, $estado, $motivos, $lote, $origen, true);

                return $this->resultado($estado === EstadoOcurrencia::Fallida ? 'fallida' : 'bloqueada', $fecha, $ocurrencia);
            });
        } catch (Throwable $error) {
            Log::warning('Programación preventiva: no se pudo registrar el resultado de la ocurrencia.', ['plan_id' => $planId, 'error' => class_basename($error)]);

            return $this->resultado('fallida', $fecha);
        }
    }

    private function auditarSinOrden(PlanMantenimiento $plan, OcurrenciaMantenimiento $ocurrencia, string $origen, string $lote): void
    {
        $this->auditoria->registrarPlan('plan_mantenimiento.ocurrencia_'.$ocurrencia->estado->value, $plan, null, ['ocurrencia', 'motivos'], [
            'ocurrencia_id' => $ocurrencia->id, 'fecha_programada' => $ocurrencia->fecha_programada->toDateString(),
            'estado_ocurrencia' => $ocurrencia->estado->value, 'motivos' => $ocurrencia->motivos, 'origen' => $origen, 'lote' => $lote,
        ]);
    }

    public static function claveTiempo(string $fecha): string
    {
        return 'tiempo:'.$fecha;
    }

    /**
     * Fase 4 (D-08 §3.1): procesa UN hito de un ciclo de uso en su propia transacción, con las mismas garantías que la
     * serie por fechas: UNIQUE (plan, clave_hito), reclamación condicional de una ocurrencia pendiente y orden, actividad
     * y auditoría confirmadas juntas. El ciclo debe seguir abierto (una intervención conforme concurrente lo cierra).
     * Un hito superado por una lectura posterior, o con fecha anterior a hoy, queda «vencido» sin orden: nada retroactivo.
     *
     * @param  array{clave: string, ciclo_id: int, hito: int, fecha: string, alcanzado: string, umbral: ?string, lectura_id: ?int, vencida: bool}  $hito
     * @return array{resultado: string, fecha: ?string, ocurrencia_id: ?int, operacion_id: ?int}
     */
    public function generarHito(int $planId, array $hito, string $lote, string $origen = 'programador'): array
    {
        $fecha = $hito['fecha'];
        try {
            return DB::transaction(fn () => $this->pasoHito($planId, $hito, $lote, $origen));
        } catch (UniqueConstraintViolationException|ConflictoProgramacion) {
            return $this->resultado('existente', $fecha);
        } catch (ValidationException $error) {
            $motivos = array_values(array_unique(array_map(fn ($clave) => $clave === 'responsable_id' ? 'ejecutor_id' : $clave, array_keys($error->errors()))));

            return $this->registrarHitoSinOrden($planId, $hito, EstadoOcurrencia::Bloqueada, $motivos, $lote, $origen);
        } catch (QueryException|PDOException $error) {
            if ($this->causedByConcurrencyError($error)) {
                return $this->resultado('conflicto', $fecha);
            }
            Log::warning('Programación por uso: error de base de datos al generar.', ['plan_id' => $planId, 'error' => class_basename($error)]);

            return $this->registrarHitoSinOrden($planId, $hito, EstadoOcurrencia::Fallida, ['error'], $lote, $origen);
        } catch (Throwable $error) {
            Log::warning('Programación por uso: error inesperado al generar.', ['plan_id' => $planId, 'error' => class_basename($error)]);

            return $this->registrarHitoSinOrden($planId, $hito, EstadoOcurrencia::Fallida, ['error'], $lote, $origen);
        }
    }

    private function pasoHito(int $planId, array $hito, string $lote, string $origen): array
    {
        $plan = PlanMantenimiento::query()->lockForUpdate()->find($planId);
        if (! $plan || ! $plan->activo) {
            return $this->resultado('inactivo', null);
        }
        if (! $this->cicloAbierto($plan, $hito['ciclo_id'])) {
            return $this->resultado('sin_pendientes', null);
        }
        $fecha = $hito['fecha'];
        $ocurrencia = $this->ocurrenciaHito($plan->id, $hito['clave']);
        if ($ocurrencia !== null && ($ocurrencia->estado->resuelta() || $ocurrencia->operacion_id !== null
            || $ocurrencia->estado === EstadoOcurrencia::Vencida)) {
            return $this->resultado('existente', $fecha, $ocurrencia);
        }
        if ($hito['vencida']) {
            $ocurrencia = $this->marcarHito($plan, $ocurrencia, $hito, EstadoOcurrencia::Vencida, ['superado'], $lote, $origen, false);

            return $this->resultado('vencida', $fecha, $ocurrencia);
        }
        $impedimentos = $this->vigencia->impedimentos($plan);
        unset($impedimentos['fecha_inicio']);
        $motivos = array_keys($impedimentos + $this->vigencia->faltantesGeneracion($plan));
        if ($motivos !== []) {
            $ocurrencia = $this->marcarHito($plan, $ocurrencia, $hito, EstadoOcurrencia::Bloqueada, $motivos, $lote, $origen, true);

            return $this->resultado('bloqueada', $fecha, $ocurrencia);
        }

        $ahora = now();
        if ($ocurrencia === null) {
            $ocurrencia = (new OcurrenciaMantenimiento)->forceFill($this->atributosHito($plan, $hito) + [
                'estado' => EstadoOcurrencia::Generada, 'origen' => $origen, 'lote' => $lote, 'intentos' => 1,
                'primer_intento_at' => $ahora, 'ultimo_intento_at' => $ahora]);
            $ocurrencia->save();
        } else {
            $reclamada = OcurrenciaMantenimiento::query()->whereKey($ocurrencia->id)->whereNull('operacion_id')
                ->whereNotIn('estado', EstadoOcurrencia::valoresResueltos())
                ->update(['estado' => EstadoOcurrencia::Generada->value, 'origen' => $origen, 'lote' => $lote, 'intentos' => $ocurrencia->intentos + 1,
                    'primer_intento_at' => $ocurrencia->primer_intento_at ?? $ahora, 'ultimo_intento_at' => $ahora, 'updated_at' => $ahora,
                    'lectura_medidor_id' => $hito['lectura_id'], 'criterio_alcanzado' => $hito['alcanzado'], 'fecha_programada' => $fecha]);
            if ($reclamada !== 1) {
                throw new ConflictoProgramacion;
            }
            $ocurrencia->refresh();
        }
        [$operacion, $actividad] = $this->crearOrden($plan, CarbonImmutable::parse($fecha, Operacion::ZONA));
        $ocurrencia->forceFill(['operacion_id' => $operacion->id, 'version_catalogo_actividad_id' => $plan->version_catalogo_actividad_id,
            'generada_at' => now(), 'motivos' => null])->save();

        $this->auditoria->registrarPlan('plan_mantenimiento.ocurrencia_generada', $plan, null, ['ocurrencia', 'operacion_id'], [
            'ocurrencia_id' => $ocurrencia->id, 'fecha_programada' => $fecha, 'estado_ocurrencia' => EstadoOcurrencia::Generada->value,
            'operacion_id' => $operacion->id, 'actividad_id' => $actividad->id, 'origen' => $origen, 'lote' => $lote,
            'clave_hito' => $hito['clave'], 'criterio' => $hito['alcanzado'], 'ciclo_id' => $hito['ciclo_id'], 'hito' => $hito['hito'],
            'lectura_id' => $hito['lectura_id'],
        ]);

        return $this->resultado('generada', $fecha, $ocurrencia, $operacion->id);
    }

    private function cicloAbierto(PlanMantenimiento $plan, int $cicloId): bool
    {
        $ciclo = CicloMantenimiento::query()->lockForUpdate()->find($cicloId);

        return $ciclo !== null && (int) $ciclo->plan_mantenimiento_id === $plan->id && $ciclo->estado === EstadoCicloMantenimiento::Abierto;
    }

    private function ocurrenciaHito(int $planId, string $clave): ?OcurrenciaMantenimiento
    {
        $previa = OcurrenciaMantenimiento::query()->where('plan_mantenimiento_id', $planId)->where('clave_hito', $clave)->first();

        return $previa === null ? null : OcurrenciaMantenimiento::query()->lockForUpdate()->find($previa->id);
    }

    private function atributosHito(PlanMantenimiento $plan, array $hito): array
    {
        return ['plan_mantenimiento_id' => $plan->id, 'fecha_programada' => $hito['fecha'], 'criterio' => CriterioOcurrencia::Uso,
            'clave_hito' => $hito['clave'], 'ciclo_mantenimiento_id' => $hito['ciclo_id'], 'hito' => $hito['hito'],
            'criterio_alcanzado' => $hito['alcanzado'], 'umbral_uso' => $hito['umbral'], 'lectura_medidor_id' => $hito['lectura_id']];
    }

    private function marcarHito(PlanMantenimiento $plan, ?OcurrenciaMantenimiento $ocurrencia, array $hito, EstadoOcurrencia $estado,
        array $motivos, string $lote, string $origen, bool $intento): OcurrenciaMantenimiento
    {
        sort($motivos);
        $ahora = now();
        $cambia = $ocurrencia === null || $ocurrencia->estado !== $estado || ($ocurrencia->motivos ?? []) !== $motivos;
        $ocurrencia ??= (new OcurrenciaMantenimiento)->forceFill($this->atributosHito($plan, $hito) + ['origen' => $origen, 'intentos' => 0]);
        $ocurrencia->forceFill(['estado' => $estado, 'motivos' => $motivos ?: null, 'lote' => $lote,
            'intentos' => $ocurrencia->intentos + ($intento ? 1 : 0), 'ultimo_intento_at' => $intento ? $ahora : $ocurrencia->ultimo_intento_at]);
        $ocurrencia->primer_intento_at ??= $intento ? $ahora : null;
        $ocurrencia->save();
        if ($cambia) {
            $this->auditoria->registrarPlan('plan_mantenimiento.ocurrencia_'.$estado->value, $plan, null, ['ocurrencia', 'motivos'], [
                'ocurrencia_id' => $ocurrencia->id, 'fecha_programada' => $hito['fecha'], 'estado_ocurrencia' => $estado->value,
                'motivos' => $ocurrencia->motivos, 'origen' => $origen, 'lote' => $lote, 'clave_hito' => $hito['clave'],
                'ciclo_id' => $hito['ciclo_id'], 'hito' => $hito['hito'],
            ]);
        }

        return $ocurrencia;
    }

    private function registrarHitoSinOrden(int $planId, array $hito, EstadoOcurrencia $estado, array $motivos, string $lote, string $origen): array
    {
        $resultado = $estado === EstadoOcurrencia::Fallida ? 'fallida' : 'bloqueada';
        try {
            return DB::transaction(function () use ($planId, $hito, $estado, $motivos, $lote, $origen, $resultado) {
                $plan = PlanMantenimiento::query()->lockForUpdate()->find($planId);
                if (! $plan || ! $this->cicloAbierto($plan, $hito['ciclo_id'])) {
                    return $this->resultado('existente', $hito['fecha']);
                }
                $ocurrencia = $this->ocurrenciaHito($planId, $hito['clave']);
                if ($ocurrencia !== null && ($ocurrencia->estado->resuelta() || $ocurrencia->operacion_id !== null)) {
                    return $this->resultado('existente', $hito['fecha'], $ocurrencia);
                }

                return $this->resultado($resultado, $hito['fecha'], $this->marcarHito($plan, $ocurrencia, $hito, $estado, $motivos, $lote, $origen, true));
            });
        } catch (Throwable $error) {
            Log::warning('Programación por uso: no se pudo registrar el resultado del hito.', ['plan_id' => $planId, 'error' => class_basename($error)]);

            return $this->resultado('fallida', $hito['fecha']);
        }
    }

    private function resultado(string $resultado, ?string $fecha, ?OcurrenciaMantenimiento $ocurrencia = null, ?int $operacionId = null): array
    {
        return ['resultado' => $resultado, 'fecha' => $fecha, 'ocurrencia_id' => $ocurrencia?->id, 'operacion_id' => $operacionId];
    }
}
