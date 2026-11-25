<?php

namespace App\Queries\Operaciones;

use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Enums\EstadoRequisito;
use App\Models\Operacion;
use App\Support\Operaciones\RequisitoCierre;

/**
 * Implementación vigente mientras no exista M7: no puede acreditarse la ausencia de incidencias, por lo que el
 * requisito queda «no verificable» y la finalización sigue bloqueada (ARQUITECTURA §5). No es una comprobación
 * de que no haya incidencias.
 */
class IncidenciasNoDisponibles implements ControlIncidenciasOrden
{
    public function requisito(Operacion $operacion): RequisitoCierre
    {
        return new RequisitoCierre('incidencias', 'Incidencias resueltas (M7)', EstadoRequisito::NoVerificable,
            'El módulo de tickets e incidencias (M7) todavía no existe: no puede comprobarse que no queden incidencias abiertas o en atención. La finalización permanece bloqueada hasta integrarlo.');
    }
}
