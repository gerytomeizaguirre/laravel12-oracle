<?php

namespace App\Actions\Mantenimiento;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\CriterioOcurrencia;
use App\Enums\EstadoCicloMantenimiento;
use App\Enums\EstadoLectura;
use App\Enums\Periodicidad;
use App\Models\CicloMantenimiento;
use App\Models\IntervencionMantenimiento;
use App\Models\LecturaMedidor;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\User;
use App\Support\Mantenimiento\CalendarioPreventivo;
use Carbon\CarbonImmutable;

/**
 * Fase 4 (D-08 §3.2): la recepción técnica CONFORME (M5.4) de una orden preventiva por uso cierra el ciclo abierto
 * del plan y abre el siguiente con la lectura registrada en la intervención. «Intervención conforme» se interpreta
 * como recepción técnica conforme: crear o ejecutar la orden no reinicia nada.
 *
 * - Lectura válida: el ciclo nuevo queda abierto con esa referencia.
 * - Lectura en revisión o rechazada (o ausente): el ciclo nuevo queda «pendiente de referencia» y el plan no genera
 *   trabajo por uso hasta que la lectura se valide o el Supervisor apruebe otra (AprobarReferenciaUso).
 * - «Independientes»: solo la ocurrencia del criterio de uso reinicia el ciclo; el criterio de tiempo sigue su serie.
 * - Solo la orden del ciclo abierto lo cierra; la conformidad tardía de una orden de un ciclo anterior no lo hace.
 * Se ejecuta dentro de la transacción de DecidirRecepcion, con la orden bloqueada.
 */
class CerrarCicloUso
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private CalendarioPreventivo $calendario,
    ) {}

    public function porRecepcionConforme(Operacion $operacion, User $actor): ?CicloMantenimiento
    {
        $ocurrencia = OcurrenciaMantenimiento::query()->where('operacion_id', $operacion->id)->first();
        if (! $ocurrencia || $ocurrencia->criterio !== CriterioOcurrencia::Uso || $ocurrencia->ciclo_mantenimiento_id === null) {
            return null;
        }
        $plan = PlanMantenimiento::query()->lockForUpdate()->find($ocurrencia->plan_mantenimiento_id);
        $ciclo = CicloMantenimiento::query()->lockForUpdate()->find($ocurrencia->ciclo_mantenimiento_id);
        if (! $plan || ! $ciclo || $ciclo->estado !== EstadoCicloMantenimiento::Abierto || (int) $ciclo->abierto_plan_id !== $plan->id) {
            return null;
        }
        $intervencion = IntervencionMantenimiento::query()->where('operacion_id', $operacion->id)->first();
        $lectura = $intervencion ? LecturaMedidor::query()->where('intervencion_mantenimiento_id', $intervencion->id)->first() : null;
        $ahora = now();

        CicloMantenimiento::query()->whereKey($ciclo->id)->update(['estado' => EstadoCicloMantenimiento::Cerrado->value, 'abierto_plan_id' => null,
            'motivo_cierre' => 'intervencion_conforme', 'cerrado_por_intervencion_id' => $intervencion?->id, 'cerrado_at' => $ahora, 'updated_at' => $ahora]);

        $valida = $lectura && $lectura->estado === EstadoLectura::Valida && $lectura->valor_equivalente !== null;
        $combinado = $this->calendario->porCiclos($plan) && $plan->periodicidad === Periodicidad::TiempoYUso;
        $fin = $intervencion?->fin_real ? CarbonImmutable::instance($intervencion->fin_real)->setTimezone(Operacion::ZONA) : CarbonImmutable::now(Operacion::ZONA);
        $nuevo = (new CicloMantenimiento)->forceFill([
            'plan_mantenimiento_id' => $plan->id, 'numero' => $ciclo->numero + 1, 'medidor_id' => $plan->medidor_id ?? $ciclo->medidor_id,
            'origen' => 'intervencion', 'lectura_referencia_id' => $lectura?->id,
            'referencia_equivalente' => $valida ? $lectura->getAttributes()['valor_equivalente'] : null,
            'fecha_base' => $combinado ? $this->calendario->baseTrasIntervencion($plan, $fin)->toDateString() : null,
            'intervencion_mantenimiento_id' => $intervencion?->id,
            'aprobada_por_id' => $valida ? $actor->id : null, 'aprobada_at' => $valida ? $ahora : null,
            'estado' => $valida ? EstadoCicloMantenimiento::Abierto : EstadoCicloMantenimiento::PendienteReferencia,
            'abierto_plan_id' => $plan->id,
        ]);
        $nuevo->save();

        $this->auditoria->registrarPlan('plan_mantenimiento.ciclo_renovado', $plan, $actor, ['ciclo', 'referencia'], [
            'ciclo_id' => $nuevo->id, 'ciclo_numero' => $nuevo->numero, 'estado_ciclo' => $nuevo->estado->value,
            'lectura_id' => $lectura?->id, 'operacion_id' => $operacion->id, 'ocurrencia_id' => $ocurrencia->id,
        ]);

        return $nuevo;
    }
}
