<?php

namespace App\Actions\Mantenimiento;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\CriterioOcurrencia;
use App\Enums\EstadoOcurrencia;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\User;
use App\Support\Mantenimiento\CalendarioPreventivo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M6.2: decisión explícita de no ejecutar una ocurrencia pendiente (vencida, bloqueada o fallida), con motivo.
 * Es la única forma de dejar atrás una ocurrencia vencida: el programador nunca la salta ni la genera de forma
 * retroactiva (D-08 provisional). Si era la próxima del plan, la fecha avanza a la siguiente de la serie.
 * El motivo queda en la ocurrencia; la bitácora solo registra IDs y estados.
 */
class OmitirOcurrencia
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private CalendarioPreventivo $calendario,
    ) {}

    public function ejecutar(User $actor, PlanMantenimiento $plan, OcurrenciaMantenimiento $ocurrencia, string $motivo): OcurrenciaMantenimiento
    {
        return DB::transaction(function () use ($actor, $plan, $ocurrencia, $motivo) {
            $plan = PlanMantenimiento::query()->lockForUpdate()->findOrFail($plan->id);
            Gate::forUser($actor)->authorize('omitirOcurrencia', $plan);
            $ocurrencia = OcurrenciaMantenimiento::query()->where('plan_mantenimiento_id', $plan->id)->lockForUpdate()->findOrFail($ocurrencia->id);
            if (! $ocurrencia->estado->pendiente() || $ocurrencia->operacion_id !== null) {
                throw ValidationException::withMessages(['ocurrencia' => 'Solo se puede omitir una ocurrencia pendiente y sin orden generada.']);
            }

            $omitida = OcurrenciaMantenimiento::query()->whereKey($ocurrencia->id)->whereNull('operacion_id')
                ->whereIn('estado', [EstadoOcurrencia::Vencida->value, EstadoOcurrencia::Bloqueada->value, EstadoOcurrencia::Fallida->value])
                ->update(['estado' => EstadoOcurrencia::Omitida->value, 'revisada_por_id' => $actor->id, 'revisada_at' => now(),
                    'motivo_revision' => $motivo, 'updated_at' => now()]);
            if ($omitida !== 1) {
                throw ValidationException::withMessages(['ocurrencia' => 'La ocurrencia cambió mientras la revisabas. Actualiza la página.']);
            }
            $ocurrencia->refresh();

            $fecha = $ocurrencia->fecha_programada->toDateString();
            $antes = $plan->proxima_fecha?->format('Y-m-d');
            $despues = $antes;
            // Fase 4: un hito de uso no pertenece a la serie por fechas; omitirlo no mueve la próxima fecha.
            if ($antes === $fecha && $ocurrencia->criterio === CriterioOcurrencia::Tiempo) {
                $siguiente = $this->calendario->siguienteDespuesDe($plan, CarbonImmutable::parse($fecha, Operacion::ZONA));
                $plan->forceFill(['proxima_fecha' => $siguiente?->toDateString()])->save();
                $despues = $siguiente?->toDateString();
            }

            $this->auditoria->registrarPlan('plan_mantenimiento.ocurrencia_omitida', $plan, $actor, ['ocurrencia', 'motivo_revision', 'proxima_fecha'], [
                'ocurrencia_id' => $ocurrencia->id, 'fecha_programada' => $fecha, 'estado_ocurrencia' => EstadoOcurrencia::Omitida->value,
                'origen' => 'manual', 'proxima_fecha' => ['antes' => $antes, 'despues' => $despues],
            ]);

            return $ocurrencia;
        });
    }
}
