<?php

namespace App\Queries\Tendencias;

use App\Enums\EstadoOcurrencia;
use App\Models\IntervencionMantenimiento;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\PlanMantenimiento;
use App\Models\User;
use App\Support\Tendencias\FiltrosTendencia;
use App\Support\Tendencias\GrupoTendencias;
use App\Support\Tendencias\Serie;
use Illuminate\Database\Eloquent\Builder;

/**
 * T4 — Mantenimiento. Distingue plan (definición), ocurrencia registrada (fecha programada con su estado), orden generada
 * (generada_at), orden correctiva (fecha_reporte) e intervención ejecutada (fin_real). Las fechas «previstas» calculadas
 * por CalendarioPreventivo no son hechos y no se grafican aquí (están en el calendario y en el reporte R3). Sin
 * mantenimiento por uso (D-08).
 */
class TendenciasMantenimiento extends GrupoTendencias
{
    public function clave(): string
    {
        return 'mantenimiento';
    }

    public function titulo(): string
    {
        return 'Mantenimiento preventivo y correctivo';
    }

    public function descripcion(): string
    {
        return 'Órdenes preventivas generadas, correctivas reportadas e intervenciones ejecutadas por intervalo; ocurrencias registradas por fecha programada.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', PlanMantenimiento::class) || $actor->can('viewAny', Operacion::class);
    }

    public function series(User $actor, FiltrosTendencia $filtros): array
    {
        $series = [];
        if ($actor->can('viewAny', PlanMantenimiento::class)) {
            $planes = PlanMantenimiento::query()->visiblePara($actor)
                ->when($filtros->proceso, fn (Builder $q) => $q->where('proceso_id', $filtros->proceso->id))
                ->when($filtros->area, fn (Builder $q) => $q->whereHas('proceso', fn (Builder $p) => $p->where('area_id', $filtros->area->id)));
            $ocurrencias = OcurrenciaMantenimiento::query()->whereIn('plan_mantenimiento_id', $planes->select('planes_mantenimiento.id'));
            $estados = collect(EstadoOcurrencia::cases())->mapWithKeys(fn (EstadoOcurrencia $e) => [$e->value => $e->etiqueta()])->all();
            $series[] = $this->hechosPorInstante('generadas', 'Órdenes preventivas generadas', (clone $ocurrencias)->whereNotNull('generada_at'),
                'ocurrencias_mantenimiento.generada_at', $filtros,
                'Ocurrencias que generaron su orden de trabajo en el intervalo (una orden por ocurrencia: sin duplicados).',
                'ocurrencias_mantenimiento', 'Instante de generación de la orden (generada_at)', 'órdenes');
            $series[] = $this->porFecha('programadas', 'Ocurrencias registradas por fecha programada', 'planificada', $ocurrencias,
                'ocurrencias_mantenimiento.fecha_programada', $filtros,
                'Ocurrencias YA REGISTRADAS cuya fecha programada cae en el intervalo, en cualquier estado. No incluye fechas previstas calculadas ni equivale a trabajo realizado.',
                'ocurrencias_mantenimiento', 'Fecha programada (fecha civil)', 'ocurrencias');
            $series[] = $this->estadoPorFechaProgramada($ocurrencias, $estados, $filtros);
        }
        if ($actor->can('viewAny', Operacion::class)) {
            $ordenes = TendenciasOperaciones::ordenes($actor, $filtros)->select('operaciones.id');
            $intervenciones = IntervencionMantenimiento::query()->whereIn('operacion_id', $ordenes);
            $series[] = $this->hechosPorInstante('correctivas', 'Órdenes correctivas reportadas', OrdenCorrectiva::query()->whereIn('operacion_id', clone $ordenes),
                'ordenes_correctivas.fecha_reporte', $filtros, 'Órdenes correctivas cuya falla se reportó en el intervalo (manuales o derivadas de un ticket).',
                'ordenes_correctivas', 'Instante del reporte de la falla (fecha_reporte)', 'órdenes');
            $series[] = $this->hechosPorInstante('intervenciones_preventivas', 'Intervenciones preventivas ejecutadas',
                (clone $intervenciones)->where('tipo', 'preventiva'), 'intervenciones_mantenimiento.fin_real', $filtros,
                'Intervenciones preventivas cuyo fin real registrado cae en el intervalo. Es el valor vigente del registro técnico (corregible mientras la orden está en ejecución).',
                'intervenciones_mantenimiento', 'Fin real de la intervención', 'intervenciones');
            $series[] = $this->hechosPorInstante('intervenciones_correctivas', 'Intervenciones correctivas ejecutadas',
                (clone $intervenciones)->where('tipo', 'correctiva'), 'intervenciones_mantenimiento.fin_real', $filtros,
                'Intervenciones correctivas cuyo fin real registrado cae en el intervalo (valor vigente del registro técnico).',
                'intervenciones_mantenimiento', 'Fin real de la intervención', 'intervenciones');
        }

        return $series;
    }

    /** Ocurrencias registradas por intervalo de fecha programada y estado ACTUAL. */
    private function estadoPorFechaProgramada(Builder $ocurrencias, array $estados, FiltrosTendencia $filtros): Serie
    {
        $filas = (clone $ocurrencias)->where('fecha_programada', '>=', $filtros->periodo->desde())
            ->where('fecha_programada', '<=', $filtros->periodo->hasta().' 23:59:59')->toBase()
            ->selectRaw('substr(fecha_programada, 1, 10) as dia, estado, count(*) as total')->groupByRaw('substr(fecha_programada, 1, 10), estado')->get();
        $desglose = array_fill_keys(array_values($estados), array_fill_keys($filtros->periodo->clavesActuales(), 0));
        foreach ($filas as $fila) {
            $intervalo = $filtros->periodo->claveDe($fila->dia);
            $estado = $estados[$fila->estado] ?? null;
            if ($intervalo !== null && $estado !== null && isset($desglose[$estado][$intervalo])) {
                $desglose[$estado][$intervalo] += (int) $fila->total;
            }
        }

        return new Serie('estado_ocurrencias', 'Estado actual de las ocurrencias, por intervalo de fecha programada', 'estado_actual',
            'Ocurrencias registradas con fecha programada en cada intervalo, por su estado ACTUAL. «Orden generada» no significa intervención ejecutada.',
            'ocurrencias_mantenimiento', 'Fecha programada (fecha civil)', desglose: $desglose);
    }

    public function notas(): array
    {
        return [
            'Plan preventivo, ocurrencia registrada, orden generada e intervención ejecutada son conceptos distintos y se cuentan por separado.',
            'Las fechas previstas calculadas (aún sin ocurrencia) no son hechos: se consultan en el calendario institucional y en el reporte R3.',
            'El mantenimiento por uso no está implementado (D-08).',
        ];
    }

    public function reportes(): array
    {
        return ['mantenimiento' => 'Reporte de mantenimiento (R3)'];
    }
}
