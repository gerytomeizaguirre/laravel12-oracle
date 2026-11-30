<?php

namespace App\Actions\Mantenimiento;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoOcurrencia;
use App\Enums\Rol;
use App\Enums\TipoVariableMedicion;
use App\Models\Activo;
use App\Models\CatalogoActividad;
use App\Models\CicloMantenimiento;
use App\Models\Medidor;
use App\Models\OcurrenciaMantenimiento;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use App\Queries\Mantenimiento\VigenciaPlan;
use App\Support\Mantenimiento\CalendarioPreventivo;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * M6.1: alta y edición atómica de un plan preventivo.
 *
 * - Bloqueos: plan → procesos por id → subárea → activo → plantilla → responsable.
 * - Una referencia nueva o cambiada debe estar vigente; una que el plan ya tenía puede conservarse aunque luego se
 *   desactivara (historia), pero un plan activo exige todas vigentes (VigenciaPlan).
 * - La versión de la plantilla queda fijada; cambia solo al elegir otra plantilla o al pedir la vigente.
 * - Editar un plan no toca órdenes ni actividades ya generadas (M6.2): son filas independientes de M5.
 */
class GuardarPlanMantenimiento
{
    private const VALORES_AUDITABLES = ['codigo', 'activo', 'proceso_id', 'subarea_id', 'activo_id', 'catalogo_actividad_id',
        'version_catalogo_actividad_id', 'responsable_id', 'periodicidad', 'tiempo_intervalo', 'tiempo_unidad', 'uso_intervalo',
        'uso_unidad', 'combinacion', 'fecha_inicio', 'proxima_fecha', 'supervisor_id', 'ejecutor_id', 'prioridad', 'plazo_dias', 'medidor_id'];

    public function __construct(
        private RegistrarAuditoria $auditoria,
        private VigenciaPlan $vigencia,
        private CalendarioPreventivo $calendario,
    ) {}

    public function ejecutar(User $actor, array $datos, ?PlanMantenimiento $actual = null): PlanMantenimiento
    {
        try {
            return DB::transaction(fn () => $this->guardar($actor, $datos, $actual));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['codigo' => 'El código ya está registrado en otro plan.']);
        }
    }

    private function guardar(User $actor, array $datos, ?PlanMantenimiento $actual): PlanMantenimiento
    {
        Gate::forUser($actor)->authorize('create', PlanMantenimiento::class);
        if ($actual) {
            $actual = PlanMantenimiento::query()->lockForUpdate()->findOrFail($actual->id);
            Gate::forUser($actor)->authorize('update', $actual);
        }
        $v = Validator::make(ValidarPlanMantenimiento::normalizar($datos), ValidarPlanMantenimiento::reglas($actual, $datos),
            ValidarPlanMantenimiento::mensajes())->validate();
        $cambia = fn (string $campo, $valor) => ! $actual || (string) $actual->getAttribute($campo) !== (string) $valor;

        // Proceso: debe poder administrarlo quien guarda (también al mover el plan desde otro proceso).
        $procesoId = (int) $v['proceso_id'];
        $ids = collect([$procesoId, $actual?->proceso_id])->filter()->unique()->sort()->values();
        $proceso = Proceso::query()->whereKey($ids->all())->orderBy('id')->lockForUpdate()->get()->firstWhere('id', $procesoId);
        if (! $proceso || ! Gate::forUser($actor)->check('gestionaProceso', [PlanMantenimiento::class, $proceso])) {
            throw ValidationException::withMessages(['proceso_id' => 'Selecciona un proceso que puedas administrar.']);
        }
        if ($cambia('proceso_id', $procesoId) && ! $proceso->activo) {
            throw ValidationException::withMessages(['proceso_id' => 'Selecciona un proceso activo.']);
        }

        // Activo y subárea: del mismo proceso; con activo, la subárea es la del activo.
        $activo = isset($v['activo_id']) ? Activo::query()->lockForUpdate()->find((int) $v['activo_id']) : null;
        if (isset($v['activo_id']) && (! $activo || (int) $activo->proceso_id !== $procesoId)) {
            throw ValidationException::withMessages(['activo_id' => 'El activo seleccionado no pertenece al proceso elegido.']);
        }
        $subareaId = isset($v['subarea_id']) ? (int) $v['subarea_id'] : null;
        if ($activo) {
            if ($subareaId !== null && $subareaId !== (int) $activo->subarea_id) {
                throw ValidationException::withMessages(['subarea_id' => 'La subárea no coincide con la del activo seleccionado.']);
            }
            $subareaId = $activo->subarea_id ? (int) $activo->subarea_id : null;
        }
        $subarea = $subareaId ? Subarea::query()->lockForUpdate()->find($subareaId) : null;
        if ($subareaId && (! $subarea || (int) $subarea->proceso_id !== $procesoId)) {
            throw ValidationException::withMessages(['subarea_id' => 'La subárea seleccionada no pertenece al proceso elegido.']);
        }
        if ($subarea && $cambia('subarea_id', $subareaId) && ! $subarea->activo) {
            throw ValidationException::withMessages(['subarea_id' => 'Selecciona una subárea activa, o deja el plan sin subárea.']);
        }
        if ($activo && $cambia('activo_id', $activo->id) && ! $activo->activo) {
            throw ValidationException::withMessages(['activo_id' => 'Selecciona un activo habilitado.']);
        }

        // Plantilla aplicable al alcance; versión fijada.
        $plantilla = CatalogoActividad::query()->lockForUpdate()->find((int) $v['catalogo_actividad_id']);
        $cambiaPlantilla = $cambia('catalogo_actividad_id', $v['catalogo_actividad_id']);
        if (! $plantilla || ($cambiaPlantilla && ! $plantilla->activo)) {
            throw ValidationException::withMessages(['catalogo_actividad_id' => 'Selecciona una plantilla activa del catálogo.']);
        }
        $cambiaAlcance = $cambia('proceso_id', $procesoId) || $cambia('subarea_id', $subareaId) || $cambia('activo_id', $activo?->id);
        if (($cambiaPlantilla || $cambiaAlcance) && ! $this->vigencia->plantillaAplicable($plantilla, $proceso, $subarea, $activo)) {
            throw ValidationException::withMessages(['catalogo_actividad_id' => "La plantilla {$plantilla->codigo} no es aplicable al alcance elegido: no tiene una regla vigente para ese proceso, subárea, tipo de activo o activo."]);
        }
        $versionId = ($cambiaPlantilla || ! empty($v['actualizar_version']))
            ? (int) $plantilla->versionActual()->value('id') : (int) $actual->version_catalogo_actividad_id;

        // Responsable autorizado (nuevo o cambiado, o al cambiar de proceso).
        $responsable = User::query()->lockForUpdate()->find((int) $v['responsable_id']);
        if (($cambia('responsable_id', $v['responsable_id']) || $cambia('proceso_id', $procesoId))
            && ($motivo = $this->vigencia->motivoResponsable($responsable, $procesoId))) {
            throw ValidationException::withMessages(['responsable_id' => $motivo]);
        }

        // M6.2: configuración de generación (opcional; sin ella el plan no genera órdenes). Se valida al asignarla o
        // al cambiar de proceso, con las mismas reglas que las órdenes de M5 (área del proceso, M5.3).
        $supervisorId = isset($v['supervisor_id']) ? (int) $v['supervisor_id'] : null;
        $ejecutorId = isset($v['ejecutor_id']) ? (int) $v['ejecutor_id'] : null;
        if ($supervisorId !== null && ($cambia('supervisor_id', $supervisorId) || $cambia('proceso_id', $procesoId))
            && ($motivo = $this->motivoGeneracion('supervisor_id', $supervisorId, $proceso))) {
            throw ValidationException::withMessages(['supervisor_id' => $motivo]);
        }
        if ($ejecutorId !== null && ($cambia('ejecutor_id', $ejecutorId) || $cambia('proceso_id', $procesoId))
            && ($motivo = $this->motivoGeneracion('ejecutor_id', $ejecutorId, $proceso))) {
            throw ValidationException::withMessages(['ejecutor_id' => $motivo]);
        }

        // Fase 4 (D-08): medidor de uso del activo, de la misma variable. Con ciclos de uso ya iniciados, la base de la
        // programación (periodicidad, variable, intervalos, activo y medidor) no cambia: un cambio de medidor se registra
        // como sustitución formal y otra periodicidad requiere un plan nuevo, para no perder la trazabilidad.
        $usaUso = in_array($v['periodicidad'], ['uso', 'tiempo_y_uso'], true);
        $medidorId = $usaUso && isset($v['medidor_id']) ? (int) $v['medidor_id'] : null;
        if ($medidorId !== null && $cambia('medidor_id', $medidorId)) {
            $medidor = Medidor::query()->with('variable')->lockForUpdate()->find($medidorId);
            if (! $medidor || ! $activo || (int) $medidor->activo_id !== (int) $activo->id || ! $medidor->activo
                || $medidor->variable->tipo !== TipoVariableMedicion::UsoAcumulado || $medidor->variable->codigo !== ($v['uso_unidad'] ?? null)) {
                throw ValidationException::withMessages(['medidor_id' => 'Elige un medidor vigente del activo del plan que mida la variable de uso indicada.']);
            }
        }
        if ($actual && CicloMantenimiento::query()->where('plan_mantenimiento_id', $actual->id)->exists()) {
            $base = ['periodicidad' => $v['periodicidad'], 'combinacion' => $v['combinacion'] ?? null, 'uso_unidad' => $v['uso_unidad'] ?? null,
                'uso_intervalo' => $v['uso_intervalo'] ?? null, 'activo_id' => $activo?->id, 'medidor_id' => $medidorId,
                'tiempo_intervalo' => $v['tiempo_intervalo'] ?? null, 'tiempo_unidad' => $v['tiempo_unidad'] ?? null];
            $actualBase = ['periodicidad' => $actual->periodicidad?->value, 'combinacion' => $actual->combinacion?->value,
                'uso_unidad' => $actual->uso_unidad?->value, 'uso_intervalo' => $actual->uso_intervalo, 'activo_id' => $actual->activo_id,
                'medidor_id' => $actual->medidor_id, 'tiempo_intervalo' => $actual->tiempo_intervalo, 'tiempo_unidad' => $actual->tiempo_unidad?->value];
            foreach ($base as $campo => $valor) {
                if ((string) $valor !== (string) $actualBase[$campo]) {
                    throw ValidationException::withMessages([$campo => 'El plan ya tiene ciclos de uso: su periodicidad, variable, intervalos, activo y medidor no se modifican. Para otra periodicidad crea un plan nuevo; un cambio de medidor se registra como sustitución en el activo.']);
                }
            }
        }

        $plan = $actual ?? new PlanMantenimiento;
        $antes = $plan->getAttributes();
        $plan->medidor_id = $medidorId;
        $proximaAnterior = $actual?->proxima_fecha?->format('Y-m-d');
        $plan->forceFill([
            'nombre' => $v['nombre'], 'descripcion' => $v['descripcion'] ?? null,
            'proceso_id' => $procesoId, 'subarea_id' => $subareaId, 'activo_id' => $activo?->id,
            'catalogo_actividad_id' => $plantilla->id, 'version_catalogo_actividad_id' => $versionId,
            'responsable_id' => $responsable->id,
            'periodicidad' => $v['periodicidad'],
            'tiempo_intervalo' => isset($v['tiempo_intervalo']) ? (int) $v['tiempo_intervalo'] : null, 'tiempo_unidad' => $v['tiempo_unidad'] ?? null,
            'uso_intervalo' => isset($v['uso_intervalo']) ? (int) $v['uso_intervalo'] : null, 'uso_unidad' => $v['uso_unidad'] ?? null, 'combinacion' => $v['combinacion'] ?? null,
            'fecha_inicio' => $v['fecha_inicio'],
            'supervisor_id' => $supervisorId, 'ejecutor_id' => $ejecutorId,
            'prioridad' => $v['prioridad'] ?? null, 'plazo_dias' => isset($v['plazo_dias']) ? (int) $v['plazo_dias'] : null,
        ]);
        if (! $actual) {
            $plan->forceFill(['codigo' => $v['codigo'], 'activo' => (bool) $v['activo'], 'creado_por_id' => $actor->id]);
        }
        // M6.2: primera fecha de la serie posterior a la última ocurrencia resuelta (generada u omitida). Editar el plan
        // nunca vuelve a programar fechas ya resueltas ni toca las órdenes generadas.
        $ultimaResuelta = $actual ? OcurrenciaMantenimiento::query()->where('plan_mantenimiento_id', $actual->id)
            ->whereIn('estado', EstadoOcurrencia::valoresResueltos())->max('fecha_programada') : null;
        $plan->proxima_fecha = $this->calendario->proximaFecha($plan, $ultimaResuelta ? CarbonImmutable::parse($ultimaResuelta) : null)?->format('Y-m-d');

        // Un plan activo (nuevo o existente) nunca queda con periodicidad inválida ni referencias no vigentes.
        if ($plan->activo && ($impedimentos = $this->vigencia->impedimentos($plan)) !== []) {
            throw ValidationException::withMessages(array_map(fn ($m) => $m.($actual ? ' Corrígelo o desactiva el plan antes de guardar.' : ' Corrígelo o guarda el plan como inactivo.'), $impedimentos));
        }

        // Al crear, solo los campos con valor; al editar, todo lo que cambió (incluido lo que quedó vacío).
        $cambios = array_keys($actual ? $plan->getDirty() : array_filter($plan->getDirty(), fn ($valor) => $valor !== null));
        $plan->save();
        if ($cambios !== []) {
            $valores = [];
            foreach (array_intersect($cambios, self::VALORES_AUDITABLES) as $campo) {
                $valores[$campo] = ['antes' => $antes[$campo] ?? null, 'despues' => $plan->getAttributes()[$campo] ?? null];
            }
            $this->auditoria->registrarPlan($actual ? 'plan_mantenimiento.actualizado' : 'plan_mantenimiento.creado', $plan, $actor, $cambios, $valores);
        }
        if ($actual && $proximaAnterior !== $plan->proxima_fecha?->format('Y-m-d')) {
            $this->descartarFueraDeSerie($plan, $actor);
        }

        return $plan;
    }

    /**
     * Una ocurrencia bloqueada o fallida (sin orden) cuya fecha ya no es la próxima del plan tras un cambio de su
     * serie queda descartada, con auditoría. Las vencidas no se tocan: siguen pendientes de revisión explícita.
     */
    private function descartarFueraDeSerie(PlanMantenimiento $plan, User $actor): void
    {
        $proxima = $plan->proxima_fecha?->format('Y-m-d');
        $pendientes = OcurrenciaMantenimiento::query()->where('plan_mantenimiento_id', $plan->id)->whereNull('operacion_id')
            ->whereIn('estado', [EstadoOcurrencia::Bloqueada->value, EstadoOcurrencia::Fallida->value])->lockForUpdate()->get();
        foreach ($pendientes as $ocurrencia) {
            if ($ocurrencia->fecha_programada->toDateString() === $proxima) {
                continue;
            }
            $ocurrencia->forceFill(['estado' => EstadoOcurrencia::Descartada, 'motivos' => ['plan_modificado']])->save();
            $this->auditoria->registrarPlan('plan_mantenimiento.ocurrencia_descartada', $plan, $actor, ['ocurrencia', 'motivos'], [
                'ocurrencia_id' => $ocurrencia->id, 'fecha_programada' => $ocurrencia->fecha_programada->toDateString(),
                'estado_ocurrencia' => EstadoOcurrencia::Descartada->value, 'motivos' => ['plan_modificado'], 'origen' => 'manual',
            ]);
        }
    }

    /** Supervisor a cargo del área del proceso con acceso a él, u Operador del área con acceso (M5.3). */
    private function motivoGeneracion(string $campo, int $usuarioId, Proceso $proceso): ?string
    {
        if ($proceso->area_id === null) {
            return 'El proceso no tiene un área responsable: las órdenes generadas la necesitan. Asígnala en Procesos antes de configurar la generación.';
        }
        $usuario = User::query()->lockForUpdate()->find($usuarioId);
        $valido = $usuario && $usuario->activo && $usuario->tieneProcesoAsignado((int) $proceso->id) && ($campo === 'supervisor_id'
            ? $usuario->rolDefinido() === Rol::Supervisor && $usuario->supervisaArea((int) $proceso->area_id)
            : $usuario->rolDefinido() === Rol::Operador && (int) $usuario->area_id === (int) $proceso->area_id);

        return $valido ? null : ($campo === 'supervisor_id'
            ? 'El supervisor debe ser una cuenta activa con rol Supervisor, a cargo del área del proceso y con acceso a él.'
            : 'El ejecutor debe ser un operador activo del área del proceso con acceso a él (regla de M5.3).');
    }
}
