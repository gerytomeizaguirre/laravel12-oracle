<?php

namespace App\Contracts\Proyectos;

use App\Models\Operacion;
use App\Models\Proyecto;
use App\Support\Operaciones\RequisitoCierre;

/**
 * M8.1 (RF-063): punto de integración que decide si la modalidad declarada de un proyecto está lista para ejecutarse.
 * M8.2 (contratistas, contratos y vigencias) y M8.3 (hitos y asignaciones internas/externas) deberán registrar su
 * implementación. Declarar «Externa» o «Mixta» no acredita ejecutores: sin esos módulos el requisito queda no verificable.
 */
interface ControlPreparacionProyecto
{
    /** @return list<RequisitoCierre> */
    public function requisitos(Proyecto $proyecto): array;

    /** Motivo que impide iniciar la ejecución de la orden central, o null si no es orden de proyecto o está lista. */
    public function impedimentoParaIniciar(Operacion $operacion): ?string;
}
