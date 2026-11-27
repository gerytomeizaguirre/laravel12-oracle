<?php

namespace App\Actions\Presupuestos;

use App\Enums\EstadoCompromiso;
use App\Enums\EstadoGasto;
use App\Enums\EstadoPago;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\CompromisoPresupuestario;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\Presupuesto;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * M10.2 §13 (regla provisional): una orden con compromisos activos no se cancela; antes deben liberarse o cancelarse
 * expresamente (con su motivo), porque la obligación puede seguir siendo exigible. Los propuestos no son obligaciones
 * todavía: se cancelan junto con la orden con un motivo fijo, ligado a su transición. Sin compromisos, el flujo de
 * cancelación no cambia. Se llama con la operación ya bloqueada (orden: operación → … → presupuesto → compromisos).
 */
class CompromisosDeOperacion
{
    public function __construct(private CerrarCompromiso $cerrar) {}

    /** @return list<int> propuestos que se cancelarán con la orden */
    public function verificarCancelacion(Operacion $operacion): array
    {
        $presupuesto = Presupuesto::query()->where('operacion_id', $operacion->id)->lockForUpdate()->first();
        if ($presupuesto === null) {
            return [];
        }
        // M10.4: pagos registrados como efectuados no se revierten ni se eliminan al cancelar (regla conservadora sin D-05).
        if (Pago::query()->where('operacion_id', $operacion->id)->where('estado', EstadoPago::Registrado->value)->exists()) {
            throw ValidationException::withMessages(['estado' => 'La orden tiene pagos registrados como efectuados; no puede cancelarse sin una resolución financiera formal.']);
        }
        if (Gasto::query()->where('operacion_id', $operacion->id)->where('estado', EstadoGasto::Confirmado->value)->exists()) {
            throw ValidationException::withMessages(['estado' => 'La orden tiene gastos confirmados pendientes de resolución financiera; no puede cancelarse.']);
        }
        $abiertos = CompromisoPresupuestario::query()->where('presupuesto_id', $presupuesto->id)
            ->whereIn('estado', [EstadoCompromiso::Propuesto->value, EstadoCompromiso::Activo->value])->orderBy('id')->lockForUpdate()->get(['id', 'codigo', 'estado']);
        $activos = $abiertos->where('estado', EstadoCompromiso::Activo);
        if ($activos->isNotEmpty()) {
            throw ValidationException::withMessages(['estado' => 'La orden tiene compromisos económicos activos ('.$activos->pluck('codigo')->implode(', ')
                .'). Antes de cancelarla, libéralos o cancélalos desde el presupuesto indicando el motivo: una obligación no se anula de forma automática.']);
        }

        return $abiertos->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @param  list<int>  $propuestos */
    public function cancelarPropuestos(User $actor, Operacion $operacion, array $propuestos): void
    {
        if ($propuestos === []) {
            return;
        }
        $presupuesto = Presupuesto::query()->where('operacion_id', $operacion->id)->firstOrFail();
        foreach ($propuestos as $id) {
            $this->cerrar->cerrar($actor, $presupuesto, $id, TipoMovimientoCompromiso::Cancelacion, "Cancelado junto con la operación {$operacion->codigo}.", null);
        }
    }
}
