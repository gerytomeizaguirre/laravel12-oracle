<?php

namespace App\Queries\Presupuestos;

use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Enums\EstadoCierreFinanciero;
use App\Enums\EstadoRequisito;
use App\Models\CierreFinanciero;
use App\Models\Operacion;
use App\Support\Operaciones\RequisitoCierre;

/**
 * B-08 (RF-045, RF-086, D-05 §3.5): el requisito financiero de la finalización M5 se cumple solo con un cierre financiero
 * confirmado por un conciliador independiente cuya huella sigue coincidiendo con la conciliación actual. Que la orden no
 * tenga gastos no es una aprobación: «no aplica» también exige la justificación del gestor y la confirmación.
 * Sin circularidad: la conciliación consulta el cierre técnico, nunca este requisito.
 */
class ControlFinancieroCierre implements ControlFinancieroOrden
{
    private const CLAVE = 'finanzas';

    private const ETIQUETA = 'Validación financiera (M10)';

    public function __construct(private ConciliacionEconomica $conciliacion) {}

    public function requisito(Operacion $operacion): RequisitoCierre
    {
        $cierre = CierreFinanciero::query()->where('cerrada_operacion_id', $operacion->id)->first();
        if ($cierre === null) {
            $pendiente = CierreFinanciero::query()->where('abierta_operacion_id', $operacion->id)->value('codigo');

            return new RequisitoCierre(self::CLAVE, self::ETIQUETA, EstadoRequisito::Pendiente, $pendiente !== null
                ? "Control financiero (M10): la solicitud de cierre financiero {$pendiente} espera la confirmación de un conciliador designado e independiente."
                : 'Control financiero (M10): falta el cierre financiero confirmado por un conciliador designado e independiente (incluso si la orden no tiene movimientos: «no aplica» se justifica y se confirma).');
        }
        if ($cierre->estado !== EstadoCierreFinanciero::Confirmado
            || ! hash_equals($cierre->huella, $this->conciliacion->evaluar($operacion)['huella'])) {
            return new RequisitoCierre(self::CLAVE, self::ETIQUETA, EstadoRequisito::Pendiente,
                "Control financiero (M10): los datos de la orden ya no coinciden con el cierre financiero confirmado {$cierre->codigo}. La reapertura financiera no tiene un procedimiento aprobado (D-05 §3.7).");
        }

        return new RequisitoCierre(self::CLAVE, self::ETIQUETA, EstadoRequisito::Cumplido,
            "Control financiero (M10): cierre financiero {$cierre->codigo} confirmado".($cierre->esNoAplica() ? ' como «no aplica» justificado' : '').'.');
    }
}
