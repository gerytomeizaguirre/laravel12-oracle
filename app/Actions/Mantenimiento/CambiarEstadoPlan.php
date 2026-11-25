<?php

namespace App\Actions\Mantenimiento;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\PlanMantenimiento;
use App\Models\User;
use App\Queries\Mantenimiento\VigenciaPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M6.1: activa o desactiva un plan. Nunca lo borra. Activar exige periodicidad admisible y referencias vigentes
 * (VigenciaPlan); desactivar siempre es posible y conserva el plan, su versión fijada y su historial.
 */
class CambiarEstadoPlan
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private VigenciaPlan $vigencia,
    ) {}

    public function ejecutar(User $actor, PlanMantenimiento $plan, bool $activo): PlanMantenimiento
    {
        return DB::transaction(function () use ($actor, $plan, $activo) {
            $plan = PlanMantenimiento::query()->lockForUpdate()->findOrFail($plan->id);
            Gate::forUser($actor)->authorize('cambiarEstado', $plan);
            if ($plan->activo === $activo) {
                return $plan;
            }
            if ($activo && ($impedimentos = $this->vigencia->impedimentos($plan)) !== []) {
                throw ValidationException::withMessages([
                    'estado' => 'No se puede activar el plan: '.implode(' ', $impedimentos),
                ]);
            }
            $plan->forceFill(['activo' => $activo])->save();
            $this->auditoria->registrarPlan($activo ? 'plan_mantenimiento.activado' : 'plan_mantenimiento.desactivado', $plan, $actor,
                ['activo'], ['activo' => ['antes' => ! $activo, 'despues' => $activo]]);

            return $plan;
        });
    }
}
