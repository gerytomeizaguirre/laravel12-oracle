<?php

namespace App\Queries\Indicadores;

use App\Enums\EstadoOcurrencia;
use App\Enums\EstadoRecepcion;
use App\Enums\EstadoTicket;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\Ticket;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * B-16 (D-11 §2.1 y §2.2): única fuente de las fórmulas oficiales de indicadores operativos. Recibe poblaciones ya
 * acotadas por el llamador (scope visiblePara de la entidad + filtros de área, proceso y período validados), de modo
 * que el panel, el centro de mando y los informes PDF/XLSX producen la misma cifra con el mismo alcance.
 *
 * Reglas comunes: cada registro se cuenta una vez; los porcentajes son null sin denominador y quedan en [0, 100]; los
 * períodos civiles (America/Tegucigalpa) se convierten a UTC antes de filtrar instantes; los estados se evalúan al
 * momento de la consulta (vigente), salvo que el indicador diga que es histórico.
 *
 * No calcula (pendiente de ratificación, D-11 §4): el tiempo de cierre técnico (falta el «inicio» de la orden) ni los
 * tiempos de primera atención y resolución verificada de tickets (faltan las marcas oficiales). Importes económicos:
 * IndicadoresEconomicos, sin cambios.
 */
class IndicadoresOficiales
{
    /** Etiquetas de las categorías de origen, en el orden de precedencia (mismas categorías que ReporteOperaciones). */
    public const ORIGENES = ['preventiva' => 'Mantenimiento preventivo', 'correctiva' => 'Mantenimiento correctivo', 'proyecto' => 'Proyecto', 'general' => 'Ordinaria (general)'];

    /**
     * «Trabajo pendiente» al corte: pendientes = órdenes no terminales; vencidas ⊂ pendientes (fecha límite anterior a
     * hoy en Tegucigalpa); en plazo = pendientes − vencidas. Finalizadas y canceladas nunca son pendientes.
     *
     * @param  Builder<Operacion>  $ordenes
     * @return array{pendientes: int, vencidas: int, en_plazo: int}
     */
    public function trabajoPendiente(Builder $ordenes): array
    {
        $pendientes = (clone $ordenes)->reorder()->noTerminales()->count();
        $vencidas = (clone $ordenes)->reorder()->atrasadas()->count();

        return ['pendientes' => $pendientes, 'vencidas' => $vencidas, 'en_plazo' => $pendientes - $vencidas];
    }

    /**
     * «Origen de órdenes»: categorías excluyentes con la misma precedencia que el informe de órdenes (preventiva >
     * correctiva > proyecto > general). La suma de categorías es igual al total. El período lo aplica el llamador
     * (fecha de creación, D-11 §2.2).
     *
     * @param  Builder<Operacion>  $ordenes
     * @return array{preventiva: int, correctiva: int, proyecto: int, general: int, total: int}
     */
    public function origenOrdenes(Builder $ordenes): array
    {
        $base = fn () => (clone $ordenes)->reorder();
        $preventiva = $base()->whereHas('ocurrenciaPreventiva')->count();
        $correctiva = $base()->whereDoesntHave('ocurrenciaPreventiva')->whereHas('ordenCorrectiva')->count();
        $proyecto = $base()->whereDoesntHave('ocurrenciaPreventiva')->whereDoesntHave('ordenCorrectiva')->whereHas('proyecto')->count();
        $general = $base()->whereDoesntHave('ocurrenciaPreventiva')->whereDoesntHave('ordenCorrectiva')->whereDoesntHave('proyecto')->count();

        return ['preventiva' => $preventiva, 'correctiva' => $correctiva, 'proyecto' => $proyecto, 'general' => $general,
            'total' => $preventiva + $correctiva + $proyecto + $general];
    }

    /**
     * «Cierre técnico»: órdenes con recepción técnica conforme vigente decidida en el período (una devuelta, rechazada
     * o anulada no cuenta; no espera al cierre financiero). El tiempo de cierre queda null hasta ratificar el inicio.
     *
     * @param  Builder<Operacion>  $ordenes
     * @return array{cerradas_tecnicamente: int, tiempo_cierre: null}
     */
    public function cierreTecnico(Builder $ordenes, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        [$inicio, $fin] = self::limitesUtc($desde, $hasta);

        return [
            'cerradas_tecnicamente' => (clone $ordenes)->reorder()->whereHas('recepciones', fn (Builder $r) => $r
                ->where('estado', EstadoRecepcion::Conforme->value)->where('decidida_at', '>=', $inicio)->where('decidida_at', '<', $fin))->count(),
            'tiempo_cierre' => null,
        ];
    }

    /**
     * «Tickets»: registrados por fecha de creación en el período; resueltos = cerrados tras verificación conforme
     * vigente (estado Cerrado) con cierre en el período. Al corte: abiertos (no cerrados) y pendientes de verificación
     * (subconjunto de abiertos). Una resolución propuesta no es resuelta; una reapertura deja de contar como resuelta.
     *
     * @param  Builder<Ticket>  $tickets
     * @return array{registrados: int, resueltos_verificados: int, abiertos: int, pendientes_verificacion: int}
     */
    public function tickets(Builder $tickets, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        [$inicio, $fin] = self::limitesUtc($desde, $hasta);
        $base = fn () => (clone $tickets)->reorder();

        return [
            'registrados' => $base()->where('tickets.created_at', '>=', $inicio)->where('tickets.created_at', '<', $fin)->count(),
            'resueltos_verificados' => $base()->where('tickets.estado', EstadoTicket::Resuelto->value)
                ->where('tickets.cerrado_at', '>=', $inicio)->where('tickets.cerrado_at', '<', $fin)->count(),
            'abiertos' => $base()->whereNotIn('tickets.estado', [EstadoTicket::Resuelto->value, EstadoTicket::Descartado->value])->count(),
            'pendientes_verificacion' => $base()->whereIn('tickets.estado', [EstadoTicket::Registrado->value, EstadoTicket::EnEvaluacion->value])->count(),
        ];
    }

    /**
     * «Cumplimiento preventivo» sobre ocurrencias cuya fecha exigible (fecha programada) pertenece al período, ya
     * acotadas por el llamador. Exigibles = todas salvo las descartadas por cambio del plan (único descarte autorizado);
     * vencidas, omitidas, bloqueadas, fallidas y las de órdenes canceladas permanecen en el denominador. Cumplida a
     * tiempo = orden generada con recepción conforme vigente decidida a más tardar el día de su fecha límite
     * (Tegucigalpa); una recepción posterior no cuenta para ningún período.
     *
     * @param  Builder<OcurrenciaMantenimiento>  $ocurrencias
     * @return array{exigibles: int, cumplidas_a_tiempo: int, cumplidas_tarde: int, vencidas: int, omitidas: int, descartadas: int, porcentaje: ?string}
     */
    public function cumplimientoPreventivo(Builder $ocurrencias): array
    {
        $conteos = (clone $ocurrencias)->reorder()->toBase()->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado');
        $descartadas = (int) ($conteos[EstadoOcurrencia::Descartada->value] ?? 0);
        $exigibles = (int) $conteos->sum() - $descartadas;

        $aTiempo = 0;
        $tarde = 0;
        (clone $ocurrencias)->reorder()->where('ocurrencias_mantenimiento.estado', EstadoOcurrencia::Generada->value)
            ->join('operaciones', 'operaciones.id', '=', 'ocurrencias_mantenimiento.operacion_id')
            ->join('recepciones_orden', fn ($j) => $j->on('recepciones_orden.operacion_id', '=', 'operaciones.id')
                ->where('recepciones_orden.estado', EstadoRecepcion::Conforme->value))
            ->toBase()->selectRaw('ocurrencias_mantenimiento.id, operaciones.fecha_limite, min(recepciones_orden.decidida_at) as conforme_at')
            ->groupBy('ocurrencias_mantenimiento.id', 'operaciones.fecha_limite')->orderBy('ocurrencias_mantenimiento.id')
            ->each(function (object $fila) use (&$aTiempo, &$tarde): void {
                $limite = CarbonImmutable::createFromFormat('!Y-m-d', substr((string) $fila->fecha_limite, 0, 10), Operacion::ZONA)->addDay()->utc();
                CarbonImmutable::parse($fila->conforme_at, 'UTC')->lessThan($limite) ? $aTiempo++ : $tarde++;
            });

        return [
            'exigibles' => $exigibles, 'cumplidas_a_tiempo' => $aTiempo, 'cumplidas_tarde' => $tarde,
            'vencidas' => (int) ($conteos[EstadoOcurrencia::Vencida->value] ?? 0),
            'omitidas' => (int) ($conteos[EstadoOcurrencia::Omitida->value] ?? 0),
            'descartadas' => $descartadas,
            'porcentaje' => self::porcentaje($aTiempo, $exigibles),
        ];
    }

    /**
     * Porcentaje exacto con dos decimales (redondeo half-up con enteros, sin flotantes): null sin denominador y acotado
     * a [0, 100]. Formato decimal del tipo «porcentaje» de los informes («66.67»).
     */
    public static function porcentaje(int $numerador, int $denominador): ?string
    {
        if ($denominador <= 0) {
            return null;
        }
        $numerador = max(0, min($numerador, $denominador));
        $centesimas = intdiv(2 * $numerador * 10000 + $denominador, 2 * $denominador);

        return intdiv($centesimas, 100).'.'.str_pad((string) ($centesimas % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} límites civiles [desde 00:00, hasta+1 00:00) en UTC */
    public static function limitesUtc(CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        return [
            CarbonImmutable::createFromFormat('!Y-m-d', $desde->format('Y-m-d'), Operacion::ZONA)->utc(),
            CarbonImmutable::createFromFormat('!Y-m-d', $hasta->format('Y-m-d'), Operacion::ZONA)->addDay()->utc(),
        ];
    }
}
