<?php

namespace App\Queries\Operaciones;

use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Enums\EstadoRequisito;
use App\Models\Operacion;
use App\Support\Operaciones\RequisitoCierre;

/**
 * Implementación vigente mientras no exista M10 ni la política D-05: no hay presupuesto, compromisos, gastos ni
 * pagos que conciliar, y su ausencia no equivale a una aprobación financiera. El requisito queda «no
 * verificable» y la finalización permanece bloqueada.
 */
class FinanzasNoDisponibles implements ControlFinancieroOrden
{
    public function requisito(Operacion $operacion): RequisitoCierre
    {
        return new RequisitoCierre('finanzas', 'Validación financiera (M10)', EstadoRequisito::NoVerificable,
            'El módulo de presupuestos, gastos y pagos (M10) y la política de cierre financiero (D-05) están pendientes: no puede validarse que no queden obligaciones ni saldos. Que no haya gastos registrados no es una aprobación financiera.');
    }
}
