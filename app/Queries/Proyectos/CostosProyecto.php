<?php

namespace App\Queries\Proyectos;

use App\Enums\EstadoCompromiso;
use App\Enums\EstadoGasto;
use App\Models\Proyecto;
use App\Support\Presupuestos\Dinero;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fase 2: costos registrados de un proyecto separados por parte ejecutora, leídos de M10 sin alterar sus reglas.
 *
 * - Gasto efectivo: gastos «confirmado» de la orden central (el borrador no es costo; el anulado no cuenta).
 * - Compromiso pendiente: por compromiso «activo» o «cumplido», max(0, importe vigente − gastos confirmados imputados)
 *   (mismo «remanente comprometido sin gasto» de ConciliacionEconomica). Así un compromiso ya gastado no se suma dos veces.
 * - Total atribuible = gasto efectivo + compromiso pendiente, por moneda (nunca se suman monedas distintas).
 * - Contratación externa: filas con contrato; trabajo sin contrato: el resto. No es «costo de personal interno»: SIGO
 *   no registra horas ni salarios; solo gastos y compromisos sin contrato (materiales, servicios menores, etc.).
 *
 * Un concepto sin filas devuelve null («No hay costos registrados»), distinto de un importe cero. Los pagos no se suman:
 * pagar un gasto no crea otro costo. La consulta no autoriza: el llamador exige OperacionPolicy::verDetalleEconomico.
 */
class CostosProyecto
{
    /**
     * @return array{externo: array{gasto: ?array<string, string>, pendiente: ?array<string, string>},
     *               sin_contrato: array{gasto: ?array<string, string>, pendiente: ?array<string, string>},
     *               total: ?array<string, string>}
     */
    public function para(Proyecto $proyecto): array
    {
        $operacionId = $proyecto->operacion_id;
        // Un gasto es de contratación externa si lleva contrato o si se imputa a un compromiso contractual.
        $gastos = DB::table('gastos')->join('monedas', 'monedas.id', '=', 'gastos.moneda_id')
            ->leftJoin('compromisos_presupuestarios as cp', 'cp.id', '=', 'gastos.compromiso_presupuestario_id')
            ->where('gastos.operacion_id', $operacionId)->where('gastos.estado', EstadoGasto::Confirmado->value)
            ->get([DB::raw('coalesce(gastos.contrato_id, cp.contrato_id) as contrato_id'), 'gastos.compromiso_presupuestario_id', 'gastos.importe', 'monedas.codigo']);
        $compromisos = DB::table('compromisos_presupuestarios')->join('monedas', 'monedas.id', '=', 'compromisos_presupuestarios.moneda_id')
            ->where('compromisos_presupuestarios.operacion_id', $operacionId)
            ->whereIn('compromisos_presupuestarios.estado', [EstadoCompromiso::Activo->value, EstadoCompromiso::Cumplido->value])
            ->get(['compromisos_presupuestarios.id', 'compromisos_presupuestarios.contrato_id', 'compromisos_presupuestarios.importe_vigente', 'monedas.codigo']);

        $gastadoPorCompromiso = $gastos->whereNotNull('compromiso_presupuestario_id')->groupBy('compromiso_presupuestario_id')
            ->map(fn (Collection $filas) => Dinero::sumar($filas->pluck('importe')));
        $pendientes = $compromisos->map(function ($c) use ($gastadoPorCompromiso) {
            $resto = Dinero::restar($c->importe_vigente, $gastadoPorCompromiso->get($c->id, '0'));

            return (object) ['contrato_id' => $c->contrato_id, 'codigo' => $c->codigo, 'importe' => Dinero::esPositivo($resto) ? $resto : '0.00'];
        });

        $porMoneda = fn (Collection $filas) => $filas->isEmpty() ? null
            : $filas->groupBy('codigo')->sortKeys()->map(fn (Collection $g) => Dinero::sumar($g->pluck('importe')))->all();
        $externo = ['gasto' => $porMoneda($gastos->whereNotNull('contrato_id')), 'pendiente' => $porMoneda($pendientes->whereNotNull('contrato_id'))];
        $sinContrato = ['gasto' => $porMoneda($gastos->whereNull('contrato_id')), 'pendiente' => $porMoneda($pendientes->whereNull('contrato_id'))];

        return ['externo' => $externo, 'sin_contrato' => $sinContrato, 'total' => $porMoneda($gastos->concat($pendientes))];
    }
}
