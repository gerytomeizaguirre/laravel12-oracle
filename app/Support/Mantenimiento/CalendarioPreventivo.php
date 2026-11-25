<?php

namespace App\Support\Mantenimiento;

use App\Enums\Periodicidad;
use App\Enums\UnidadTiempo;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use Carbon\CarbonImmutable;

/**
 * M6.1: reglas de periodicidad que un plan activo puede usar y fechas previstas para consulta. No programa nada
 * (M6.2) ni interpreta casos que dependen de D-08:
 *
 * - Por tiempo (días, semanas, meses, años): admitida. Las fechas se calculan desde la fecha de inicio con
 *   aritmética de calendario real (inicio + k·N meses/años), nunca 30 o 365 días fijos.
 * - Meses o años desde un día 29, 30 o 31 (o 29 de febrero): no todos los meses/años tienen ese día y qué fecha
 *   corresponde es una decisión pendiente (D-08). El plan se guarda, pero no puede activarse.
 * - Por uso o combinada tiempo + uso: SIGO no registra lecturas de horómetro (RF-019/RF-054). El plan se guarda,
 *   pero no puede activarse. Los kilómetros no son una unidad definida en el catálogo.
 * - Bajo demanda: no es una periodicidad preventiva; se rechaza en el formulario.
 * - Inicio en el pasado: la recuperación de ocurrencias omitidas es D-08; un plan activo exige próxima fecha
 *   igual o posterior a hoy.
 */
class CalendarioPreventivo
{
    /** Motivo por el que la periodicidad del plan no puede usarse en un plan activo; null si es admisible. */
    public function impedimento(PlanMantenimiento $plan): ?string
    {
        if ($plan->periodicidad === null || $plan->periodicidad === Periodicidad::BajoDemanda) {
            return 'Un plan preventivo necesita una periodicidad; «bajo demanda» no programa mantenimientos.';
        }
        if ($plan->periodicidad->usaUso()) {
            return 'La periodicidad por uso (horas de funcionamiento) requiere lecturas de horómetro, que SIGO todavía no registra (RF-054), y las reglas pendientes de D-08. El plan puede guardarse inactivo.';
        }
        if ($plan->tiempo_unidad === null || ! $plan->tiempo_intervalo) {
            return 'Indica cada cuántos días, semanas, meses o años se repite.';
        }
        $inicio = $plan->fecha_inicio;
        if ($inicio !== null && in_array($plan->tiempo_unidad, [UnidadTiempo::Meses, UnidadTiempo::Anios], true) && $inicio->day > 28) {
            return 'Con repetición mensual o anual, la fecha de inicio no puede ser un día 29, 30 o 31: no todos los meses tienen ese día y qué fecha corresponde está pendiente de decisión (D-08). Elige un día del 1 al 28.';
        }

        return null;
    }

    /** Próxima fecha prevista: en M6.1, sin ocurrencias generadas, es la fecha de inicio (solo por tiempo). */
    public function proximaFecha(PlanMantenimiento $plan): ?CarbonImmutable
    {
        return $plan->periodicidad === Periodicidad::Tiempo && $plan->fecha_inicio !== null
            ? CarbonImmutable::parse($plan->fecha_inicio->format('Y-m-d'), Operacion::ZONA)->startOfDay()
            : null;
    }

    /**
     * Las primeras fechas previstas desde la próxima fecha, solo para consulta. Vacío si la periodicidad no es
     * admisible.
     *
     * @return list<CarbonImmutable>
     */
    public function fechasPrevistas(PlanMantenimiento $plan, int $cantidad = 4): array
    {
        $base = $plan->proxima_fecha ?? $plan->fecha_inicio;
        if ($this->impedimento($plan) !== null || $base === null) {
            return [];
        }
        $base = CarbonImmutable::parse($base->format('Y-m-d'), Operacion::ZONA)->startOfDay();
        $n = (int) $plan->tiempo_intervalo;

        return array_map(fn (int $k) => match ($plan->tiempo_unidad) {
            UnidadTiempo::Dias => $base->addDays($k * $n),
            UnidadTiempo::Semanas => $base->addWeeks($k * $n),
            // Siempre desde la base (no acumulando), con día ≤ 28: sin desbordes ni deriva.
            UnidadTiempo::Meses => $base->addMonthsNoOverflow($k * $n),
            UnidadTiempo::Anios => $base->addYearsNoOverflow($k * $n),
        }, range(0, $cantidad - 1));
    }
}
