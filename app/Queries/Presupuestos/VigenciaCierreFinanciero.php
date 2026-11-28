<?php

namespace App\Queries\Presupuestos;

use App\Enums\EstadoCierreFinanciero;
use App\Models\CierreFinanciero;
use App\Models\Operacion;
use App\Support\Concurrencia\LecturaConsistente;
use Illuminate\Support\Collection;

/**
 * E2.3C (P5): vigencia de las solicitudes de cierre financiero pendientes.
 *
 * M10.5 desactualiza una solicitud pendiente de forma explícita y auditada solo al registrar una nueva evaluación
 * (GestionCierreFinanciero::fotografiar). Entre un cambio económico y esa evaluación, la fila conserva el estado
 * «pendiente_autorizacion». Esta consulta evita presentarla como vigente: compara su huella con la huella actual
 * de ConciliacionEconomica (mismos datos y mismo cálculo que la evaluación). Solo lee; no cambia estados (una
 * consulta GET no escribe ni audita) y no decide ningún cierre: RF-086 sigue sin facultad institucional.
 *
 * E2.3C.2: las órdenes y sus datos financieros se leen por lotes (ConciliacionEconomica::evaluarVarias) y bajo una
 * sola fotografía de lectura (LecturaConsistente), de modo que ninguna huella mezcla datos de dos instantes. El
 * requisito técnico de cada orden se sigue consultando por orden.
 */
class VigenciaCierreFinanciero
{
    public function __construct(private ConciliacionEconomica $conciliacion) {}

    /**
     * Para que la selección de las solicitudes y su comparación compartan fotografía, el llamador debe seleccionarlas
     * dentro de la misma LecturaConsistente (contarPendientes y el reporte económico lo hacen).
     *
     * @param  Collection<int, CierreFinanciero>  $cierres
     * @return array<int, bool> id de solicitud → vigente (solo pendiente con la huella actual de su orden)
     */
    public function vigencias(Collection $cierres): array
    {
        return LecturaConsistente::ejecutar(function () use ($cierres) {
            $pendientes = $cierres->filter(fn (CierreFinanciero $c) => $c->estado === EstadoCierreFinanciero::PendienteAutorizacion);
            if ($pendientes->isEmpty()) {
                return $cierres->mapWithKeys(fn (CierreFinanciero $c) => [$c->id => false])->all();
            }
            // En la misma fotografía (p. ej., totales y filas de un reporte) cada huella se calcula una sola vez.
            $huellas = LecturaConsistente::recordarVarios('huella_financiera', $pendientes->pluck('operacion_id')->unique()->sort()->values()->all(),
                fn (array $ids) => array_map(fn (array $e) => $e['huella'],
                    $this->conciliacion->evaluarVarias(Operacion::query()->whereIn('id', $ids)->orderBy('id')->get())));
            $vigencias = [];
            foreach ($cierres as $cierre) {
                $huella = $huellas[$cierre->operacion_id] ?? null;
                $vigencias[$cierre->id] = $cierre->estado === EstadoCierreFinanciero::PendienteAutorizacion
                    && $huella !== null && hash_equals($cierre->huella, $huella);
            }

            return $vigencias;
        });
    }

    /**
     * Solicitudes pendientes de las órdenes de la subconsulta, separadas en vigentes y desactualizadas. La selección y
     * el cálculo de las huellas ocurren en la misma fotografía de lectura.
     *
     * @return array{vigentes: int, desactualizadas: int}
     */
    public function contarPendientes($operacionIds): array
    {
        return LecturaConsistente::ejecutar(function () use ($operacionIds) {
            $pendientes = CierreFinanciero::query()->where('estado', EstadoCierreFinanciero::PendienteAutorizacion->value)
                ->whereIn('operacion_id', $operacionIds)->get(['id', 'operacion_id', 'estado', 'huella']);
            $vigentes = count(array_filter($this->vigencias($pendientes)));

            return ['vigentes' => $vigentes, 'desactualizadas' => $pendientes->count() - $vigentes];
        });
    }
}
