<?php

namespace App\Contracts\Proyectos;

use App\Models\Operacion;
use App\Models\Proyecto;
use App\Support\Operaciones\RequisitoCierre;

/**
 * M8.1 (RF-063): punto de integración que decide si la modalidad declarada de un proyecto está lista para ejecutarse.
 * M8.2 evalúa la preparación contractual; M8.3, la operativa (hitos y entregables) y la de ejecutores internos y
 * externos. Declarar «Externa» o «Mixta» no acredita nada. Que todo quede cumplido solo retira el bloqueo de M8: el
 * inicio sigue sujeto a la autorización técnica y demás requisitos de M5.
 *
 * Claves: justificacion_mixta (mixta), cronograma, personal_interno (interna/mixta), contratos y ejecutores_externos (externa/mixta).
 */
interface ControlPreparacionProyecto
{
    /** @return list<RequisitoCierre> */
    public function requisitos(Proyecto $proyecto): array;

    /** Motivo que impide iniciar la ejecución de la orden central, o null si no es orden de proyecto o está lista. */
    public function impedimentoParaIniciar(Operacion $operacion): ?string;

    /** Fase 2: motivo que impide planificar la orden central (justificación mixta pendiente), o null. */
    public function impedimentoParaPlanificar(Operacion $operacion): ?string;
}
