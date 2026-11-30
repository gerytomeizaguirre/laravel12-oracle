<?php

namespace App\Queries\Presupuestos;

use App\Enums\EstadoGasto;
use App\Models\Gasto;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * M10.3 §16: gasto real neto = Σ importes de gastos «confirmado». Borradores y anulados no cuentan. Ninguna consulta
 * convierte monedas: orden, compromiso y contrato tienen una sola; el proyecto agrupa por moneda. Las consultas son de
 * integridad (evalúan todas las filas); la visibilidad la decide quien las presenta.
 */
class GastosReales
{
    public function totalOrden(int $operacionId): string
    {
        return $this->sumar($this->vigentes()->where('operacion_id', $operacionId));
    }

    public function totalContrato(int $contratoId): string
    {
        return $this->sumar($this->vigentes()->where('contrato_id', $contratoId));
    }

    public function totalPartida(int $partidaId): string
    {
        return $this->sumar($this->vigentes()->where('partida_presupuesto_id', $partidaId));
    }

    public function totalPeriodo(int $operacionId, string $inicio, string $fin): string
    {
        return $this->sumar($this->vigentes()->where('operacion_id', $operacionId)
            ->whereDate('fecha_incurrido', '>=', $inicio)->whereDate('fecha_incurrido', '<=', $fin));
    }

    public function totalProyecto(int $proyectoId): string
    {
        $totales = $this->totalesProyecto($proyectoId);
        if (count($totales) > 1) {
            throw new LogicException('El proyecto tiene gastos en varias monedas: usa totalesProyecto().');
        }

        return $totales === [] ? '0.00' : reset($totales);
    }

    /** @return array<string, string> gasto confirmado neto por código de moneda (nunca se suman monedas distintas ni se convierten) */
    public function totalesProyecto(int $proyectoId): array
    {
        return $this->vigentes()->whereHas('operacion.proyecto', fn ($q) => $q->whereKey($proyectoId))
            ->join('monedas', 'monedas.id', '=', 'gastos.moneda_id')->orderBy('monedas.codigo')
            ->toBase()->get(['monedas.codigo', 'gastos.importe'])->groupBy('codigo')
            ->map(fn ($filas) => Dinero::sumar($filas->pluck('importe')))->all();
    }

    /**
     * Conciliación de la orden (una sola moneda, la de su presupuesto): solo «confirmado» es gasto real neto; el
     * borrador no es costo y el anulado se conserva como historia sin contar.
     *
     * @return array{confirmado: string, borrador: string, anulado: string, cantidad: array<string, int>}
     */
    public function resumenOrden(int $operacionId): array
    {
        $filas = Gasto::query()->where('operacion_id', $operacionId)->toBase()->get(['estado', 'importe'])->groupBy('estado');
        $resumen = ['cantidad' => []];
        foreach (EstadoGasto::cases() as $estado) {
            $grupo = $filas->get($estado->value, collect());
            $resumen[$estado->value] = Dinero::sumar($grupo->pluck('importe'));
            $resumen['cantidad'][$estado->value] = $grupo->count();
        }

        return $resumen;
    }

    public function totalCompromiso(int $compromisoId, bool $bloquear = false): string
    {
        $q = $this->vigentes()->where('compromiso_presupuestario_id', $compromisoId)->orderBy('id');
        if ($bloquear) {
            $q->lockForUpdate();
        }

        return $this->sumar($q);
    }

    /**
     * B-07 (D-13): importe reservado por borradores del compromiso. No es gasto real, pero no se libera mientras exista:
     * liberar ese saldo impediría confirmar el borrador o lo dejaría sin respaldo.
     */
    public function borradoresCompromiso(int $compromisoId, bool $bloquear = false): string
    {
        $q = Gasto::query()->where('gastos.estado', EstadoGasto::Borrador->value)->where('compromiso_presupuestario_id', $compromisoId)->orderBy('id');
        if ($bloquear) {
            $q->lockForUpdate();
        }

        return $this->sumar($q);
    }

    private function vigentes(): Builder
    {
        return Gasto::query()->where('gastos.estado', EstadoGasto::Confirmado->value);
    }

    private function sumar(Builder $consulta): string
    {
        return Dinero::sumar($consulta->toBase()->pluck('importe'));
    }
}
