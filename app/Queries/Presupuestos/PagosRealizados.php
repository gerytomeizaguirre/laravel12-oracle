<?php

namespace App\Queries\Presupuestos;

use App\Enums\EstadoGasto;
use App\Enums\EstadoPago;
use App\Models\Gasto;
use App\Models\Pago;
use App\Models\ReintegroPago;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use LogicException;

/**
 * M10.4 §24: pagado neto = Σ importes de pagos «registrado» (cada pago es un movimiento único ligado a un gasto, así
 * que nunca se cuenta dos veces aunque el gasto pertenezca a orden, compromiso y contrato). Borradores y cancelados no
 * cuentan. Pendiente = gasto confirmado − pagado, nunca negativo (un pago solo se registra sobre un gasto confirmado y
 * hasta su saldo; la anulación del gasto con pagado neto positivo está bloqueada). No convierte ni suma monedas distintas.
 * B-06 (P4): los pagos «anulado» no cuentan (D-01) y los reintegros autorizados se restan del pago al que corresponden
 * (D-05): pagado neto = Σ registrados − Σ reintegros autorizados de esos pagos. Nunca hay importes negativos.
 */
class PagosRealizados
{
    public function __construct(private GastosReales $gastos) {}

    public function pagadoGasto(int $gastoId, bool $bloquear = false): string
    {
        $q = $this->registrados()->where('gasto_id', $gastoId)->orderBy('id');
        if ($bloquear) {
            $q->lockForUpdate();
        }

        return $this->neto($q, $bloquear);
    }

    /** Saldo pendiente de pago del gasto: 0 si no está confirmado (borrador o anulado no son obligación liquidable). */
    public function pendienteGasto(Gasto $gasto, bool $bloquear = false): string
    {
        if ($gasto->estado !== EstadoGasto::Confirmado) {
            return '0.00';
        }

        return $this->noNegativo(Dinero::restar($gasto->importe, $this->pagadoGasto($gasto->id, $bloquear)));
    }

    public function totalOrden(int $operacionId): string
    {
        return $this->neto($this->registrados()->where('operacion_id', $operacionId));
    }

    /**
     * B-06: desglose de un pago: importe bruto, reintegrado (autorizado) y neto; un pago no registrado tiene neto cero.
     *
     * @return array{bruto: string, reintegrado: string, neto: string}
     */
    public function resumenPago(Pago $pago, bool $bloquear = false): array
    {
        $bruto = (string) Dinero::normalizar($pago->importe);
        $q = ReintegroPago::query()->where('pago_id', $pago->id)->where('estado', ReintegroPago::AUTORIZADO)->orderBy('id');
        if ($bloquear) {
            $q->lockForUpdate();
        }
        $reintegrado = Dinero::sumar($q->toBase()->pluck('importe'));

        return ['bruto' => $bruto, 'reintegrado' => $reintegrado,
            'neto' => $pago->estado === EstadoPago::Registrado ? Dinero::restar($bruto, $reintegrado) : '0.00'];
    }

    /**
     * B-06: desglose de la orden para informes: bruto registrado, anulado, reintegrado y neto (una moneda por orden).
     *
     * @return array{registrado: string, anulado: string, reintegrado: string, neto: string}
     */
    public function desgloseOrden(int $operacionId): array
    {
        $registrado = $this->sumar($this->registrados()->where('operacion_id', $operacionId));
        $anulado = $this->sumar(Pago::query()->where('operacion_id', $operacionId)->where('estado', EstadoPago::Anulado->value));
        $reintegrado = $this->reintegrado($this->registrados()->where('operacion_id', $operacionId));

        return ['registrado' => $registrado, 'anulado' => $anulado, 'reintegrado' => $reintegrado, 'neto' => Dinero::restar($registrado, $reintegrado)];
    }

    public function pendienteOrden(int $operacionId): string
    {
        return $this->noNegativo(Dinero::restar($this->gastos->totalOrden($operacionId), $this->totalOrden($operacionId)));
    }

    public function totalCompromiso(int $compromisoId): string
    {
        return $this->neto($this->registrados()->where('compromiso_presupuestario_id', $compromisoId));
    }

    public function totalContrato(int $contratoId): string
    {
        return $this->neto($this->registrados()->where('contrato_id', $contratoId));
    }

    /** @return array{gastado: string, pagado: string, pendiente: string} sobre gastos confirmados del contrato (una sola moneda) */
    public function resumenContrato(int $contratoId): array
    {
        $gastado = $this->gastos->totalContrato($contratoId);
        $pagado = $this->totalContrato($contratoId);

        return ['gastado' => $gastado, 'pagado' => $pagado, 'pendiente' => $this->noNegativo(Dinero::restar($gastado, $pagado))];
    }

    /** Pagos del período por fecha de pago, menos los reintegros autorizados con ingreso en el período (no negativo). */
    public function totalPeriodo(int $operacionId, string $inicio, string $fin): string
    {
        $pagado = $this->sumar($this->registrados()->where('operacion_id', $operacionId)
            ->whereDate('fecha_pago', '>=', $inicio)->whereDate('fecha_pago', '<=', $fin));
        $reintegrado = Dinero::sumar(ReintegroPago::query()->where('estado', ReintegroPago::AUTORIZADO)
            ->whereIn('pago_id', $this->registrados()->where('operacion_id', $operacionId)->select('pagos.id'))
            ->whereDate('fecha_ingreso', '>=', $inicio)->whereDate('fecha_ingreso', '<=', $fin)->toBase()->pluck('importe'));
        $neto = Dinero::restar($pagado, $reintegrado);

        return Dinero::esPositivo($neto) ? $neto : '0.00';
    }

    /** @return array<string, string> pagado neto por código de moneda (nunca se suman monedas distintas) */
    public function totalesProyecto(int $proyectoId): array
    {
        $pagos = $this->registrados()->whereHas('operacion.proyecto', fn ($q) => $q->whereKey($proyectoId));
        $reintegros = ReintegroPago::query()->where('reintegros_pago.estado', ReintegroPago::AUTORIZADO)
            ->whereIn('reintegros_pago.pago_id', (clone $pagos)->select('pagos.id'))
            ->join('pagos', 'pagos.id', '=', 'reintegros_pago.pago_id')->join('monedas', 'monedas.id', '=', 'pagos.moneda_id')
            ->toBase()->get(['monedas.codigo', 'reintegros_pago.importe'])->groupBy('codigo')
            ->map(fn ($filas) => Dinero::sumar($filas->pluck('importe')));

        return $pagos->join('monedas', 'monedas.id', '=', 'pagos.moneda_id')->orderBy('monedas.codigo')
            ->toBase()->get(['monedas.codigo', 'pagos.importe'])->groupBy('codigo')
            ->map(fn ($filas, $codigo) => Dinero::restar(Dinero::sumar($filas->pluck('importe')), $reintegros->get($codigo, '0.00')))->all();
    }

    public function totalProyecto(int $proyectoId): string
    {
        $totales = $this->totalesProyecto($proyectoId);
        if (count($totales) > 1) {
            throw new LogicException('El proyecto tiene pagos en varias monedas: usa totalesProyecto().');
        }

        return $totales === [] ? '0.00' : reset($totales);
    }

    /**
     * Gastos confirmados de la orden con su pagado y pendiente (para elegir qué liquidar y ver los cubiertos).
     *
     * @return Collection<int, array{gasto: Gasto, pagado: string, pendiente: string, cubierto: bool}>
     */
    public function saldosOrden(int $operacionId): Collection
    {
        $gastos = Gasto::query()->where('operacion_id', $operacionId)->where('estado', EstadoGasto::Confirmado->value)
            ->with(['compromiso:id,codigo', 'contrato:id,codigo', 'moneda:id,codigo'])->orderBy('id')->get();
        $reintegrados = ReintegroPago::query()->where('reintegros_pago.estado', ReintegroPago::AUTORIZADO)
            ->join('pagos', 'pagos.id', '=', 'reintegros_pago.pago_id')->where('pagos.estado', EstadoPago::Registrado->value)
            ->whereIn('pagos.gasto_id', $gastos->modelKeys())->toBase()->get(['pagos.gasto_id', 'reintegros_pago.importe'])
            ->groupBy('gasto_id')->map(fn ($filas) => Dinero::sumar($filas->pluck('importe')));
        $pagados = $this->registrados()->whereIn('gasto_id', $gastos->modelKeys())->toBase()->get(['gasto_id', 'importe'])
            ->groupBy('gasto_id')->map(fn ($filas, $gastoId) => Dinero::restar(Dinero::sumar($filas->pluck('importe')), $reintegrados->get($gastoId, '0.00')));

        return $gastos->map(function (Gasto $gasto) use ($pagados) {
            $pagado = $pagados->get($gasto->id, '0.00');
            $pendiente = $this->noNegativo(Dinero::restar($gasto->importe, $pagado));

            return ['gasto' => $gasto, 'pagado' => $pagado, 'pendiente' => $pendiente, 'cubierto' => ! Dinero::esPositivo($pendiente)];
        });
    }

    private function registrados(): Builder
    {
        return Pago::query()->where('pagos.estado', EstadoPago::Registrado->value);
    }

    private function sumar(Builder $consulta): string
    {
        return Dinero::sumar($consulta->toBase()->pluck('importe'));
    }

    /** Σ reintegros autorizados de los pagos de la consulta (ya filtrada a «registrado»). */
    private function reintegrado(Builder $pagos, bool $bloquear = false): string
    {
        $q = ReintegroPago::query()->where('estado', ReintegroPago::AUTORIZADO)
            ->whereIn('pago_id', (clone $pagos)->reorder()->select('pagos.id'))->orderBy('id');
        if ($bloquear) {
            $q->lockForUpdate();
        }

        return Dinero::sumar($q->toBase()->pluck('importe'));
    }

    private function neto(Builder $pagos, bool $bloquear = false): string
    {
        return Dinero::restar($this->sumar($pagos), $this->reintegrado($pagos, $bloquear));
    }

    private function noNegativo(string $importe): string
    {
        if (Dinero::esPositivo($importe)) {
            return $importe;
        }
        if (Dinero::iguales($importe, '0')) {
            return (string) Dinero::normalizar('0');
        }

        // Pagado > gastado no debe ocurrir (lo impiden la Action y los triggers): se informa en vez de mostrar un negativo.
        throw new LogicException('Saldo de pago negativo: la integridad de pagos requiere revisión.');
    }
}
