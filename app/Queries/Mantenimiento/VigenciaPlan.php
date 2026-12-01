<?php

namespace App\Queries\Mantenimiento;

use App\Enums\EstadoCicloMantenimiento;
use App\Enums\Periodicidad;
use App\Enums\Rol;
use App\Enums\TipoVariableMedicion;
use App\Models\Activo;
use App\Models\CatalogoActividad;
use App\Models\CicloMantenimiento;
use App\Models\Medidor;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use App\Queries\Catalogo\ActividadesAplicables;
use App\Support\Mantenimiento\CalendarioPreventivo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * M6.1: condiciones para que un plan esté activo (y, en M6.2, para que pueda programarse). Se evalúan al activar,
 * al guardar un plan activo y en la ficha, donde un plan activo cuyas referencias se desactivaron después muestra
 * el aviso: desactivar un proceso, activo, plantilla o cuenta no reescribe planes, pero impide programar con ellos.
 */
class VigenciaPlan
{
    public function __construct(private CalendarioPreventivo $calendario) {}

    /** @return array<string, string> campo => motivo; vacío si el plan puede estar activo. */
    public function impedimentos(PlanMantenimiento $plan): array
    {
        $proceso = Proceso::query()->find($plan->proceso_id);
        $subarea = $plan->subarea_id ? Subarea::query()->find($plan->subarea_id) : null;
        $activo = $plan->activo_id ? Activo::query()->find($plan->activo_id) : null;
        $plantilla = CatalogoActividad::query()->find($plan->catalogo_actividad_id);
        $responsable = User::query()->find($plan->responsable_id);
        $motivos = [];

        if (! $proceso?->activo) {
            $motivos['proceso_id'] = 'El proceso del plan está inactivo.';
        }
        if ($proceso?->area_id !== null && ! $proceso->area?->activo) {
            $motivos['area_id'] = 'El área del plan está inactiva.';
        }
        if ($subarea && (! $subarea->activo || (int) $subarea->proceso_id !== (int) $plan->proceso_id)) {
            $motivos['subarea_id'] = 'La subárea del plan está inactiva o no pertenece a su proceso.';
        }
        if ($activo && (! $activo->activo || (int) $activo->proceso_id !== (int) $plan->proceso_id
            || (int) $activo->subarea_id !== (int) $plan->subarea_id)) {
            $motivos['activo_id'] = 'El activo está inhabilitado o ya no corresponde al proceso y la subárea del plan.';
        }
        if ($activo?->subarea_id && ! Subarea::query()->whereKey($activo->subarea_id)->value('activo')) {
            $motivos['activo_id'] ??= 'La subárea del activo está inactiva.';
        }
        if (! $plantilla?->activo) {
            $motivos['catalogo_actividad_id'] = 'La plantilla del catálogo está inactiva.';
        } elseif ($proceso && ! $this->plantillaAplicable($plantilla, $proceso, $subarea, $activo)) {
            $motivos['catalogo_actividad_id'] = 'La plantilla no tiene una regla de aplicabilidad vigente para el alcance del plan (proceso, subárea o activo).';
        }
        if ($motivo = $this->motivoResponsable($responsable, (int) $plan->proceso_id)) {
            $motivos['responsable_id'] = $motivo;
        }
        if ($motivo = $this->calendario->impedimento($plan)) {
            $motivos['periodicidad'] = $motivo;
        } elseif ($plan->periodicidad?->usaUso()) {
            $motivos += $this->impedimentosUso($plan, $activo);
        }
        if (! isset($motivos['periodicidad']) && $this->calendario->seriePorFechas($plan) && $plan->proxima_fecha && $plan->proxima_fecha->format('Y-m-d') < CarbonImmutable::now(Operacion::ZONA)->format('Y-m-d')) {
            $motivos['fecha_inicio'] = 'La próxima fecha prevista ya pasó sin orden generada: queda pendiente de revisión y no se genera de forma retroactiva (D-08). Omite la ocurrencia vencida con motivo o, con el plan inactivo, ajusta la fecha de inicio.';
        }

        return $motivos;
    }

    /**
     * Fase 4 (D-08 §3.1–3.2): un plan por uso exige un activo concreto, un medidor de uso acumulado vigente de ese activo
     * con la misma variable y un ciclo abierto con referencia aprobada. Nunca se presume una referencia en cero.
     *
     * @return array<string, string>
     */
    public function impedimentosUso(PlanMantenimiento $plan, ?Activo $activo): array
    {
        if ($activo === null) {
            return ['activo_id' => 'El plan por uso necesita un activo concreto: el uso se mide en el medidor de un equipo.'];
        }
        $medidor = $plan->medidor_id ? Medidor::query()->with('variable')->find($plan->medidor_id) : null;
        if (! $medidor || ! $medidor->activo || (int) $medidor->activo_id !== (int) $activo->id
            || $medidor->variable->tipo !== TipoVariableMedicion::UsoAcumulado || $medidor->variable->codigo !== $plan->uso_unidad?->value) {
            return ['medidor_id' => 'Asigna un medidor vigente del activo que mida la misma variable de uso del plan.'];
        }
        $ciclo = CicloMantenimiento::query()->where('abierto_plan_id', $plan->id)->first();
        if ($ciclo === null) {
            return ['referencia' => 'Falta la lectura inicial aprobada por el Supervisor del proceso: sin referencia válida el plan no puede activarse ni generar trabajo (no se presume cero).'];
        }
        if ($ciclo->estado !== EstadoCicloMantenimiento::Abierto) {
            return ['referencia' => 'La intervención conforme cerró el ciclo anterior, pero su lectura todavía no es válida: el plan espera una referencia válida para continuar.'];
        }
        if ($this->calendario->porCiclos($plan) && $plan->periodicidad === Periodicidad::TiempoYUso && $ciclo->numero === 1 && $ciclo->fecha_base
            && $ciclo->fecha_base->format('Y-m-d') < CarbonImmutable::now(Operacion::ZONA)->format('Y-m-d')
            && ! $ciclo->ocurrencias()->exists()) {
            return ['fecha_inicio' => 'La primera fecha prevista del criterio de tiempo ya pasó: no se genera de forma retroactiva (D-08). Con el plan inactivo, ajusta la fecha de inicio y vuelve a aprobar la referencia.'];
        }

        return [];
    }

    /**
     * M6.2: configuración necesaria para generar la orden de una ocurrencia, sin deducir nada: área responsable del
     * proceso, supervisor a cargo, operador ejecutor (regla M5.3), prioridad y plazo. Vacío si está completa.
     * Es una consulta de presentación; GenerarOcurrencia vuelve a validarlo con filas bloqueadas.
     *
     * @return array<string, string> clave => motivo
     */
    public function faltantesGeneracion(PlanMantenimiento $plan): array
    {
        $areaId = Proceso::query()->whereKey($plan->proceso_id)->value('area_id');
        $areaActiva = $areaId !== null && (bool) DB::table('areas')->where('id', $areaId)->value('activo');
        $faltan = [];
        if (! $areaActiva) {
            $faltan['area_id'] = 'El proceso no tiene un área responsable activa: las órdenes necesitan área y no se deduce ninguna.';
        }
        $supervisor = $plan->supervisor_id ? User::query()->find($plan->supervisor_id) : null;
        if (! $supervisor || ! $supervisor->activo || $supervisor->rolDefinido() !== Rol::Supervisor
            || ! $areaActiva || ! $supervisor->supervisaArea((int) $areaId) || ! $supervisor->tieneProcesoAsignado((int) $plan->proceso_id)) {
            $faltan['supervisor_id'] = 'Indica un supervisor activo, a cargo del área del proceso y con acceso a él.';
        }
        $ejecutor = $plan->ejecutor_id ? User::query()->find($plan->ejecutor_id) : null;
        if (! $ejecutor || ! $ejecutor->activo || $ejecutor->rolDefinido() !== Rol::Operador
            || ! $areaActiva || (int) $ejecutor->area_id !== (int) $areaId || ! $ejecutor->tieneProcesoAsignado((int) $plan->proceso_id)) {
            $faltan['ejecutor_id'] = 'Indica un operador ejecutor activo del área del proceso y con acceso a él (regla de M5.3).';
        }
        if ($plan->prioridad === null) {
            $faltan['prioridad'] = 'Indica la prioridad de las órdenes generadas.';
        }
        if ($plan->plazo_dias === null) {
            $faltan['plazo_dias'] = 'Indica el plazo de ejecución en días.';
        }

        return $faltan;
    }

    public function plantillaAplicable(CatalogoActividad $plantilla, Proceso $proceso, ?Subarea $subarea, ?Activo $activo): bool
    {
        return ActividadesAplicables::reglasVigentes($plantilla->aplicaciones()->getQuery(), $proceso, $subarea, $activo)->exists();
    }

    /**
     * Responsable del plan (confirmado en la revisión de M6.1): cuenta activa con rol Supervisor u Operador y
     * asignación explícita vigente al proceso. Coordina el plan; no es el ejecutor de las actividades, que en M6.2
     * deberán tener un Operador válido según M5.3 (VerificarPlanificacion).
     */
    public function motivoResponsable(?User $responsable, int $procesoId): ?string
    {
        return match (true) {
            $responsable === null || ! $responsable->activo => 'El responsable no existe o su cuenta está inactiva.',
            ! in_array($responsable->rolDefinido(), [Rol::Supervisor, Rol::Operador], true) => 'El responsable debe ser un Supervisor u Operador.',
            ! $responsable->tieneProcesoAsignado($procesoId) => 'El responsable no tiene asignación vigente al proceso del plan.',
            default => null,
        };
    }
}
