<?php

namespace App\Queries\Operaciones;

use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Enums\EstadoRequisito;
use App\Models\Operacion;
use App\Support\Operaciones\RequisitoCierre;

/**
 * Implementación vigente mientras no exista una facultad institucional de cierre financiero (D-04/D-05). M10.5 calcula
 * la conciliación y registra solicitudes de cierre, pero ninguna solicitud puede confirmarse; que una orden no tenga
 * gastos tampoco es una aprobación financiera. El requisito queda «no verificable» y la finalización permanece
 * bloqueada: no hay circularidad, porque la conciliación usa el cierre técnico, no este requisito.
 */
class FinanzasNoDisponibles implements ControlFinancieroOrden
{
    public function requisito(Operacion $operacion): RequisitoCierre
    {
        return new RequisitoCierre('finanzas', 'Validación financiera (M10)', EstadoRequisito::NoVerificable,
            'El control financiero (M10) permite calcular y solicitar la conciliación (M10.5), pero no existe una facultad aprobada para confirmar el cierre financiero (D-04/D-05): no puede acreditarse que no queden obligaciones ni saldos. Que no haya gastos registrados no es una aprobación financiera.');
    }
}
