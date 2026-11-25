<?php

namespace App\Queries\Mantenimiento;

use App\Enums\Rol;
use App\Models\Activo;
use App\Models\CatalogoActividad;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use App\Queries\Catalogo\ActividadesAplicables;
use App\Support\Mantenimiento\CalendarioPreventivo;
use Carbon\CarbonImmutable;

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
        } elseif ($plan->proxima_fecha && $plan->proxima_fecha->format('Y-m-d') < CarbonImmutable::now(Operacion::ZONA)->format('Y-m-d')) {
            $motivos['fecha_inicio'] = 'La próxima fecha prevista ya pasó. Ajusta la fecha de inicio: la recuperación de mantenimientos omitidos está pendiente de decisión (D-08).';
        }

        return $motivos;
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
