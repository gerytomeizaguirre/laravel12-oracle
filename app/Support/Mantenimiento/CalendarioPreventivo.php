<?php

namespace App\Support\Mantenimiento;

use App\Enums\CombinacionPeriodicidad;
use App\Enums\Periodicidad;
use App\Enums\UnidadTiempo;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * M6.1/M6.2: reglas de periodicidad que un plan activo puede usar, serie de fechas del plan y fechas previstas para
 * consulta. No crea registros (lo hace ProgramarMantenimiento) ni interpreta casos que dependen de D-08:
 *
 * - Por tiempo (días, semanas, meses, años): admitida. Las fechas se calculan desde la fecha de inicio con
 *   aritmética de calendario real (inicio + k·N meses/años), nunca 30 o 365 días fijos.
 * - Meses o años desde un día 29, 30 o 31 (o 29 de febrero): no todos los meses/años tienen ese día y qué fecha
 *   corresponde es una decisión pendiente (D-08). El plan se guarda, pero no puede activarse.
 * - Fase 4 (D-08): por uso y combinada tiempo + uso. La forma de la periodicidad se comprueba aquí; el medidor y la
 *   referencia de uso aprobada (sin ella no hay activación) los comprueba VigenciaPlan. La serie por fechas se usa en
 *   «por tiempo» y en el criterio de tiempo de «independientes»; «por uso» y «lo que ocurra primero» se programan por
 *   ciclos (EvaluarPlanUso), con la fecha de cada hito calculada desde la base del ciclo (fechaHito).
 * - Bajo demanda: no es una periodicidad preventiva; se rechaza en el formulario.
 * - Inicio en el pasado: la recuperación de ocurrencias omitidas es D-08; un plan activo exige próxima fecha
 *   igual o posterior a hoy.
 */
class CalendarioPreventivo
{
    /** Serie de fechas desde el inicio: «por tiempo» y el criterio de tiempo de «independientes». */
    public function seriePorFechas(PlanMantenimiento $plan): bool
    {
        return $plan->periodicidad === Periodicidad::Tiempo
            || ($plan->periodicidad === Periodicidad::TiempoYUso && $plan->combinacion === CombinacionPeriodicidad::Independientes);
    }

    /** Programación por ciclos de uso: «por uso» y «lo que ocurra primero». */
    public function porCiclos(PlanMantenimiento $plan): bool
    {
        return $plan->periodicidad === Periodicidad::Uso
            || ($plan->periodicidad === Periodicidad::TiempoYUso && $plan->combinacion === CombinacionPeriodicidad::LoQueOcurraPrimero);
    }

    /** Fecha del hito k (k ≥ 1) por el criterio de tiempo de un ciclo: base + (k − 1)·N, en calendario real. */
    public function fechaHito(PlanMantenimiento $plan, CarbonImmutable $base, int $k): CarbonImmutable
    {
        return $this->enSerie($plan, $base->startOfDay(), $k - 1);
    }

    /** Base del ciclo siguiente a una intervención conforme: fecha de la intervención + N (calendario real). */
    public function baseTrasIntervencion(PlanMantenimiento $plan, CarbonImmutable $fecha): CarbonImmutable
    {
        return $this->enSerie($plan, $fecha->startOfDay(), 1);
    }

    /** Motivo por el que la periodicidad del plan no puede usarse en un plan activo; null si es admisible. */
    public function impedimento(PlanMantenimiento $plan): ?string
    {
        if ($plan->periodicidad === null || $plan->periodicidad === Periodicidad::BajoDemanda) {
            return 'Un plan preventivo necesita una periodicidad; «bajo demanda» no programa mantenimientos.';
        }
        if ($plan->periodicidad->usaUso() && ($plan->uso_unidad === null || ! $plan->uso_intervalo)) {
            return 'Indica la variable de uso y cada cuántas unidades se repite.';
        }
        if ($plan->periodicidad === Periodicidad::Uso) {
            return null;
        }
        if ($plan->periodicidad === Periodicidad::TiempoYUso && $plan->combinacion === null) {
            return 'Indica cómo se combinan tiempo y uso.';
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

    /**
     * Próxima fecha prevista (solo por tiempo): la primera fecha de la serie del plan (inicio + k·N) posterior a la
     * última ocurrencia resuelta (generada u omitida). Sin ocurrencias resueltas es la fecha de inicio. Así, editar
     * el plan nunca vuelve a programar fechas ya resueltas, y una ocurrencia pendiente (bloqueada o vencida) no se
     * salta: sigue siendo la próxima mientras su fecha pertenezca a la serie.
     */
    public function proximaFecha(PlanMantenimiento $plan, ?CarbonInterface $ultimaResuelta = null): ?CarbonImmutable
    {
        if (! $this->seriePorFechas($plan) || $plan->fecha_inicio === null) {
            return null;
        }
        $inicio = CarbonImmutable::parse($plan->fecha_inicio->format('Y-m-d'), Operacion::ZONA)->startOfDay();
        if ($ultimaResuelta === null || $ultimaResuelta->format('Y-m-d') < $inicio->toDateString()) {
            return $inicio;
        }

        return $this->siguienteDespuesDe($plan, CarbonImmutable::parse($ultimaResuelta->format('Y-m-d'), Operacion::ZONA)->startOfDay());
    }

    /** Primera fecha de la serie estrictamente posterior a $fecha; null si la periodicidad no es programable. */
    public function siguienteDespuesDe(PlanMantenimiento $plan, CarbonImmutable $fecha): ?CarbonImmutable
    {
        if ($this->impedimento($plan) !== null || ! $this->seriePorFechas($plan)) {
            return null;
        }
        $inicio = CarbonImmutable::parse($plan->fecha_inicio->format('Y-m-d'), Operacion::ZONA)->startOfDay();
        if ($fecha->lt($inicio)) {
            return $inicio;
        }
        $n = (int) $plan->tiempo_intervalo;
        // Estimación del índice k y ajuste exacto: la serie siempre se calcula desde el inicio, sin acumular.
        $estimado = match ($plan->tiempo_unidad) {
            UnidadTiempo::Dias => intdiv((int) $inicio->diffInDays($fecha), $n),
            UnidadTiempo::Semanas => intdiv((int) $inicio->diffInDays($fecha), 7 * $n),
            UnidadTiempo::Meses => intdiv((int) $inicio->diffInMonths($fecha), $n),
            UnidadTiempo::Anios => intdiv((int) $inicio->diffInYears($fecha), $n),
        };
        $k = max(0, $estimado - 1);
        while (! $this->enSerie($plan, $inicio, $k)->gt($fecha)) {
            $k++;
        }

        return $this->enSerie($plan, $inicio, $k);
    }

    private function enSerie(PlanMantenimiento $plan, CarbonImmutable $inicio, int $k): CarbonImmutable
    {
        $n = (int) $plan->tiempo_intervalo;

        return match ($plan->tiempo_unidad) {
            UnidadTiempo::Dias => $inicio->addDays($k * $n),
            UnidadTiempo::Semanas => $inicio->addWeeks($k * $n),
            UnidadTiempo::Meses => $inicio->addMonthsNoOverflow($k * $n),
            UnidadTiempo::Anios => $inicio->addYearsNoOverflow($k * $n),
        };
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
        if ($this->impedimento($plan) !== null || $base === null || ! $this->seriePorFechas($plan)) {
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
