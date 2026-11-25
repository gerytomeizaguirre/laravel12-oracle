<?php

namespace App\Actions\Mantenimiento;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Activo;
use App\Models\CatalogoActividad;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use App\Queries\Mantenimiento\VigenciaPlan;
use App\Support\Mantenimiento\CalendarioPreventivo;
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
 * - Editar un plan no toca órdenes ni actividades: M6.1 no las genera y M6.2 no deberá reescribir las existentes.
 */
class GuardarPlanMantenimiento
{
    private const VALORES_AUDITABLES = ['codigo', 'activo', 'proceso_id', 'subarea_id', 'activo_id', 'catalogo_actividad_id',
        'version_catalogo_actividad_id', 'responsable_id', 'periodicidad', 'tiempo_intervalo', 'tiempo_unidad', 'uso_intervalo',
        'uso_unidad', 'combinacion', 'fecha_inicio', 'proxima_fecha'];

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

        $plan = $actual ?? new PlanMantenimiento;
        $antes = $plan->getAttributes();
        $plan->forceFill([
            'nombre' => $v['nombre'], 'descripcion' => $v['descripcion'] ?? null,
            'proceso_id' => $procesoId, 'subarea_id' => $subareaId, 'activo_id' => $activo?->id,
            'catalogo_actividad_id' => $plantilla->id, 'version_catalogo_actividad_id' => $versionId,
            'responsable_id' => $responsable->id,
            'periodicidad' => $v['periodicidad'],
            'tiempo_intervalo' => isset($v['tiempo_intervalo']) ? (int) $v['tiempo_intervalo'] : null, 'tiempo_unidad' => $v['tiempo_unidad'] ?? null,
            'uso_intervalo' => isset($v['uso_intervalo']) ? (int) $v['uso_intervalo'] : null, 'uso_unidad' => $v['uso_unidad'] ?? null, 'combinacion' => $v['combinacion'] ?? null,
            'fecha_inicio' => $v['fecha_inicio'],
        ]);
        if (! $actual) {
            $plan->forceFill(['codigo' => $v['codigo'], 'activo' => (bool) $v['activo'], 'creado_por_id' => $actor->id]);
        }
        // M6.1 no genera ocurrencias: la próxima fecha es la de inicio (por tiempo). M6.2 la mantendrá.
        $plan->proxima_fecha = $this->calendario->proximaFecha($plan)?->format('Y-m-d');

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

        return $plan;
    }
}
