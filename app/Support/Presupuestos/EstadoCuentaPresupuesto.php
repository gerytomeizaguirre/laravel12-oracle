<?php

namespace App\Support\Presupuestos;

use App\Enums\TipoMovimientoPresupuesto;
use App\Models\MovimientoPresupuesto;
use App\Models\PresupuestoAnual;
use Illuminate\Support\Collection;

/**
 * Fase 1 (G): estado de cuenta del presupuesto anual con entrada, salida y saldo disponible acumulado por movimiento.
 * Usa la misma regla que PresupuestoAnual::balanceArea, sin tocar M10:
 * - asignación, reasignación e ingreso real suman disponible (con su signo);
 * - un compromiso reserva (resta disponible) sin ser gasto;
 * - un gasto resta disponible; si liquida un compromiso, primero libera la reserva pendiente de ese compromiso, de
 *   modo que el monto no se descuenta dos veces;
 * - una liberación (adquisiciones) solo devuelve al disponible el saldo pendiente de su compromiso.
 * El saldo se calcula sobre la secuencia completa (orden fecha, id) y después se filtran las filas por tipo.
 */
class EstadoCuentaPresupuesto
{
    /**
     * @param  Collection<int, MovimientoPresupuesto>  $movimientos  ordenados por fecha e id
     * @return Collection<int, array{mov: MovimientoPresupuesto, entrada: int, salida: int, monto: int, saldo: int, libera: int}>
     */
    public static function filas(Collection $movimientos): Collection
    {
        $saldo = 0;
        $pendienteCompromiso = [];

        return $movimientos->map(function (MovimientoPresupuesto $m) use (&$saldo, &$pendienteCompromiso) {
            $monto = PresupuestoAnual::centavos($m->monto);
            $libera = 0;
            $efecto = match ($m->tipo) {
                TipoMovimientoPresupuesto::Asignacion, TipoMovimientoPresupuesto::Reasignacion, TipoMovimientoPresupuesto::Ingreso => $monto,
                TipoMovimientoPresupuesto::Compromiso => -$monto,
                TipoMovimientoPresupuesto::Gasto => -$monto,
                TipoMovimientoPresupuesto::Liberacion => 0,
            };
            if ($m->tipo === TipoMovimientoPresupuesto::Compromiso) {
                $pendienteCompromiso[$m->id] = $monto;
            }
            if (in_array($m->tipo, [TipoMovimientoPresupuesto::Gasto, TipoMovimientoPresupuesto::Liberacion], true) && $m->compromiso_origen_id !== null) {
                $libera = min($monto, (int) ($pendienteCompromiso[$m->compromiso_origen_id] ?? 0));
                $pendienteCompromiso[$m->compromiso_origen_id] = (int) ($pendienteCompromiso[$m->compromiso_origen_id] ?? 0) - $libera;
                $efecto += $libera;
            }
            $saldo += $efecto;

            return ['mov' => $m, 'entrada' => max(0, $efecto), 'salida' => max(0, -$efecto), 'monto' => $monto, 'saldo' => $saldo, 'libera' => $libera];
        });
    }

    /**
     * Áreas cuyo saldo por movimientos no coincide con el balance calculado (p. ej. asignaciones históricas sin su
     * movimiento). No se inventa un ajuste: se informa para revisión.
     *
     * @param  Collection<int, MovimientoPresupuesto>  $movimientos
     * @param  iterable<array{asignacion: mixed, disponible: int}>  $balances
     * @return list<string>
     */
    public static function areasSinConciliar(Collection $movimientos, iterable $balances): array
    {
        $sinConciliar = [];
        foreach ($balances as $b) {
            $areaId = (int) $b['asignacion']->area_id;
            $filas = self::filas($movimientos->where('area_id', $areaId)->values());
            $saldo = (int) ($filas->last()['saldo'] ?? 0);
            if ($saldo !== (int) $b['disponible']) {
                $sinConciliar[] = $b['asignacion']->area->nombre;
            }
        }

        return $sinConciliar;
    }
}
