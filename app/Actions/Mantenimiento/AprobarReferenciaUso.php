<?php

namespace App\Actions\Mantenimiento;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoCicloMantenimiento;
use App\Enums\EstadoLectura;
use App\Models\CicloMantenimiento;
use App\Models\LecturaMedidor;
use App\Models\PlanMantenimiento;
use App\Models\User;
use App\Queries\Medicion\FacultadesMedicion;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fase 4 (D-08 §3.2): el Supervisor del proceso aprueba la referencia de uso de un plan:
 * - lectura inicial (ciclo 1) cuando el plan todavía no tiene ciclos; o
 * - nueva referencia de un ciclo «pendiente de referencia» (la lectura de la intervención fue rechazada).
 * Solo una lectura VÁLIDA del medidor del plan. Nunca se presume cero ni se inventa un valor. La referencia queda
 * registrada con quien la aprobó; la lectura conserva a quien la registró. El Administrador no la aprueba.
 */
class AprobarReferenciaUso
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private FacultadesMedicion $facultades,
    ) {}

    public function ejecutar(User $actor, PlanMantenimiento $plan, int $lecturaId): CicloMantenimiento
    {
        try {
            return DB::transaction(function () use ($actor, $plan, $lecturaId) {
                $plan = PlanMantenimiento::query()->with('proceso')->lockForUpdate()->findOrFail($plan->id);
                if (! $this->facultades->supervisorDelProceso($actor, $plan->proceso)) {
                    throw new AuthorizationException('Solo el Supervisor del proceso aprueba la referencia de uso.');
                }
                if (! $plan->periodicidad?->usaUso() || $plan->medidor_id === null) {
                    throw ValidationException::withMessages(['lectura_id' => 'El plan no es por uso o no tiene un medidor asignado.']);
                }
                $lectura = LecturaMedidor::query()->whereKey($lecturaId)->where('medidor_id', $plan->medidor_id)->lockForUpdate()->first();
                if (! $lectura || $lectura->estado !== EstadoLectura::Valida || $lectura->valor_equivalente === null) {
                    throw ValidationException::withMessages(['lectura_id' => 'Elige una lectura válida del medidor del plan.']);
                }
                $vigente = CicloMantenimiento::query()->where('abierto_plan_id', $plan->id)->lockForUpdate()->first();
                $ahora = now();
                if ($vigente === null) {
                    if (CicloMantenimiento::query()->where('plan_mantenimiento_id', $plan->id)->exists()) {
                        throw ValidationException::withMessages(['lectura_id' => 'El plan ya tiene historial de ciclos: la referencia se renueva con la intervención conforme.']);
                    }
                    $ciclo = (new CicloMantenimiento)->forceFill([
                        'plan_mantenimiento_id' => $plan->id, 'numero' => 1, 'medidor_id' => $plan->medidor_id, 'origen' => 'lectura_inicial',
                        'lectura_referencia_id' => $lectura->id, 'referencia_equivalente' => $lectura->valor_equivalente,
                        'fecha_base' => $plan->fecha_inicio?->format('Y-m-d'), 'aprobada_por_id' => $actor->id, 'aprobada_at' => $ahora,
                        'estado' => EstadoCicloMantenimiento::Abierto, 'abierto_plan_id' => $plan->id,
                    ]);
                    $ciclo->save();
                    $accion = 'plan_mantenimiento.referencia_inicial_aprobada';
                } elseif ($vigente->estado === EstadoCicloMantenimiento::PendienteReferencia) {
                    $minimo = $vigente->intervencion_mantenimiento_id
                        ? DB::table('intervenciones_mantenimiento')->where('id', $vigente->intervencion_mantenimiento_id)->value('inicio_real') : null;
                    if ($minimo !== null && $lectura->medido_at->lt(CarbonImmutable::parse($minimo, 'UTC'))) {
                        throw ValidationException::withMessages(['lectura_id' => 'La nueva referencia debe medirse durante o después de la intervención conforme.']);
                    }
                    $afectadas = CicloMantenimiento::query()->whereKey($vigente->id)->where('estado', EstadoCicloMantenimiento::PendienteReferencia->value)
                        ->update(['lectura_referencia_id' => $lectura->id, 'referencia_equivalente' => $lectura->getAttributes()['valor_equivalente'],
                            'aprobada_por_id' => $actor->id, 'aprobada_at' => $ahora, 'estado' => EstadoCicloMantenimiento::Abierto->value, 'updated_at' => $ahora]);
                    if ($afectadas !== 1) {
                        throw ValidationException::withMessages(['lectura_id' => 'El ciclo cambió mientras lo revisabas. Actualiza la página.']);
                    }
                    $ciclo = $vigente->refresh();
                    $accion = 'plan_mantenimiento.referencia_aprobada';
                } else {
                    throw ValidationException::withMessages(['lectura_id' => 'El plan ya tiene una referencia vigente: se renueva con la próxima intervención conforme.']);
                }
                $this->auditoria->registrarPlan($accion, $plan, $actor, ['ciclo', 'referencia'], [
                    'ciclo_id' => $ciclo->id, 'ciclo_numero' => $ciclo->numero, 'estado_ciclo' => $ciclo->estado->value,
                    'lectura_id' => $lectura->id, 'medidor_id' => $plan->medidor_id,
                ]);

                return $ciclo;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['lectura_id' => 'Otra persona aprobó la referencia al mismo tiempo. Actualiza la página.']);
        }
    }
}
