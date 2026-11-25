<?php

namespace App\Contracts\Operaciones;

use App\Models\Operacion;
use App\Support\Operaciones\RequisitoCierre;

/**
 * Punto de integración de M7 (tickets e incidencias) con el cierre técnico de órdenes (RF-045, ARQUITECTURA §5).
 * M7 deberá registrar su implementación para acreditar que no quedan incidencias abiertas o en atención.
 */
interface ControlIncidenciasOrden
{
    public function requisito(Operacion $operacion): RequisitoCierre;
}
