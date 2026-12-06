<?php

namespace App\Queries\Operaciones;

use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Enums\EstadoRequisito;
use App\Models\Operacion;
use App\Support\Operaciones\RequisitoCierre;

/**
 * Versión reducida: los tickets ya no se asocian a órdenes (se resuelven con su correctivo), por lo que el cierre de
 * una orden no espera incidencias. Transitorio hasta eliminar las órdenes.
 */
class IncidenciasSinVinculo implements ControlIncidenciasOrden
{
    public function requisito(Operacion $operacion): RequisitoCierre
    {
        return new RequisitoCierre('incidencias', 'Incidencias resueltas (M7)', EstadoRequisito::Cumplido,
            'Los tickets se resuelven con su mantenimiento correctivo y no quedan asociados a órdenes.');
    }
}
