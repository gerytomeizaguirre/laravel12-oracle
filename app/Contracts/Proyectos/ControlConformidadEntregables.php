<?php

namespace App\Contracts\Proyectos;

use App\Models\Operacion;
use App\Support\Operaciones\RequisitoCierre;

/**
 * M8.4 (RF-069): punto de integración entre la recepción técnica global de M5 y la conformidad individual de los
 * entregables de M8. M5 solo conoce este contrato (sin dependencia circular con las clases de M8).
 *
 * - Una orden que no es de proyecto no recibe requisito (null).
 * - La conformidad de entregables es un requisito más de la ejecución: impide solicitar la recepción y declararla
 *   conforme, pero nunca crea ni decide la recepción global, ni habilita el cierre definitivo (M7/M10 siguen).
 */
interface ControlConformidadEntregables
{
    /** Requisito «entregables_proyecto» de la orden central, o null si la orden no es de proyecto. */
    public function requisito(Operacion $operacion): ?RequisitoCierre;

    /**
     * Componente de la huella de ejecución M5: cambia si cambia cualquier presentación o decisión vigente, de modo que
     * una recepción solicitada sobre un estado anterior no puede decidirse. Null si la orden no es de proyecto.
     *
     * @return list<array<int, mixed>>|null
     */
    public function huella(Operacion $operacion): ?array;
}
