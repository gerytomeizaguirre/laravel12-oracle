<?php

namespace App\Contracts\Operaciones;

use App\Models\Operacion;
use App\Support\Operaciones\RequisitoCierre;

/**
 * Punto de integración de M10 (presupuestos, gastos y pagos) con el cierre de órdenes (RF-045, D-05).
 * M10 deberá registrar su implementación para validar obligaciones y saldos. La ausencia de gastos no es una
 * aprobación financiera: sin M10 el requisito permanece no verificable.
 */
interface ControlFinancieroOrden
{
    public function requisito(Operacion $operacion): RequisitoCierre;
}
