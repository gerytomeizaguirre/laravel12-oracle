<?php

namespace App\Queries\Dashboard;

use App\Enums\EstadoCompromiso;
use App\Enums\EstadoGasto;
use App\Enums\EstadoPago;
use App\Enums\EstadoVersionPresupuesto;
use App\Models\CompromisoPresupuestario;
use App\Models\Gasto;
use App\Models\Moneda;
use App\Models\Pago;
use App\Models\Presupuesto;
use App\Models\ReintegroPago;
use App\Models\VersionPresupuesto;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\Eloquent\Builder;

/** Agregado de solo lectura: una fila económica se cuenta una vez y siempre en su moneda original. */
class IndicadoresEconomicos
{
    public function consultar(Builder $ordenes): array
    {
        $idsOrden = (clone $ordenes)->select('operaciones.id');
        $presupuestos = Presupuesto::query()->whereIn('operacion_id', $idsOrden)->get(['id', 'moneda_id']);
        $codigos = Moneda::query()->pluck('codigo', 'id');
        $monedaPresupuesto = $presupuestos->pluck('moneda_id', 'id');
        $versiones = VersionPresupuesto::query()->whereIn('presupuesto_id', $presupuestos->modelKeys())
            ->orderByDesc('numero')->get(['presupuesto_id', 'numero', 'estado', 'total_estimado'])->groupBy('presupuesto_id');
        $acumulado = [];
        $sumar = function (int $monedaId, string $campo, string $importe) use (&$acumulado, $codigos): void {
            $codigo = $codigos[$monedaId] ?? 'Moneda #'.$monedaId.' sin catálogo';
            $acumulado[$codigo][$campo][] = $importe;
        };
        foreach ($versiones as $presupuestoId => $filas) {
            $monedaId = (int) $monedaPresupuesto[$presupuestoId];
            $sumar($monedaId, 'estimado', $filas->first()->total_estimado);
            $aprobada = $filas->first(fn ($v) => $v->estado === EstadoVersionPresupuesto::Aprobada);
            if ($aprobada) {
                $sumar($monedaId, 'autorizado', $aprobada->total_estimado);
            }
        }
        foreach (CompromisoPresupuestario::query()->whereIn('presupuesto_id', $presupuestos->modelKeys())
            ->whereIn('estado', [EstadoCompromiso::Activo->value, EstadoCompromiso::Cumplido->value])
            ->get(['presupuesto_id', 'importe_vigente']) as $compromiso) {
            $sumar((int) $monedaPresupuesto[$compromiso->presupuesto_id], 'comprometido', $compromiso->importe_vigente);
        }
        foreach (Gasto::query()->whereIn('operacion_id', (clone $ordenes)->select('operaciones.id'))
            ->where('estado', EstadoGasto::Confirmado->value)->get(['moneda_id', 'importe']) as $gasto) {
            $sumar((int) $gasto->moneda_id, 'gastado', $gasto->importe);
        }
        // B-06: pagado neto = pagos registrados − reintegros autorizados (los anulados no cuentan; sin importes negativos).
        $pagos = Pago::query()->whereIn('operacion_id', (clone $ordenes)->select('operaciones.id'))
            ->where('estado', EstadoPago::Registrado->value)->get(['id', 'moneda_id', 'importe']);
        $reintegrado = ReintegroPago::query()->whereIn('pago_id', $pagos->modelKeys())->where('estado', ReintegroPago::AUTORIZADO)
            ->get(['pago_id', 'importe'])->groupBy('pago_id')->map(fn ($r) => Dinero::sumar($r->pluck('importe')));
        foreach ($pagos as $pago) {
            $sumar((int) $pago->moneda_id, 'pagado', Dinero::restar($pago->importe, $reintegrado->get($pago->id, '0')));
        }
        ksort($acumulado);
        $resultado = [];
        foreach ($acumulado as $codigo => $montos) {
            $autorizado = isset($montos['autorizado']) ? Dinero::sumar($montos['autorizado']) : null;
            $comprometido = Dinero::sumar($montos['comprometido'] ?? []);
            $gastado = Dinero::sumar($montos['gastado'] ?? []);
            $pagado = Dinero::sumar($montos['pagado'] ?? []);
            $resultado[$codigo] = [
                'estimado' => Dinero::sumar($montos['estimado'] ?? []),
                'autorizado' => $autorizado,
                'comprometido' => $comprometido,
                'gastado' => $gastado,
                'pagado' => $pagado,
                'pendiente' => Dinero::mayorQue($pagado, $gastado) ? null : Dinero::restar($gastado, $pagado),
                'disponible' => $autorizado === null ? null : Dinero::restar($autorizado, $comprometido),
                'desviacion' => $autorizado === null ? null : Dinero::restar($gastado, $autorizado),
            ];
        }

        return $resultado;
    }
}
