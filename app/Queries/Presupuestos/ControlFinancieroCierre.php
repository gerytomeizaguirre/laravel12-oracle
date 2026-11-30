<?php

namespace App\Queries\Presupuestos;

use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Enums\EstadoCierreFinanciero;
use App\Enums\EstadoRequisito;
use App\Models\CierreFinanciero;
use App\Models\Operacion;
use App\Models\ReaperturaCierreFinanciero;
use App\Support\Operaciones\RequisitoCierre;

/**
 * B-08 (RF-045, RF-086, D-05 §3.5): el requisito financiero de la finalización M5 se cumple solo con un cierre financiero
 * vigente, confirmado por un conciliador independiente, cuya huella sigue coincidiendo con la conciliación actual. Que la
 * orden no tenga gastos no es una aprobación: «no aplica» también exige la justificación del gestor y la confirmación.
 * D-20: un cierre reabierto conserva su historia pero ya no cumple el requisito, y una reapertura pendiente impide
 * finalizar. D-24: un cierre de cancelación nunca cumple este requisito (la orden cancelada no se finaliza).
 * Sin circularidad: la conciliación consulta el cierre técnico, nunca este requisito.
 */
class ControlFinancieroCierre implements ControlFinancieroOrden
{
    private const CLAVE = 'finanzas';

    private const ETIQUETA = 'Validación financiera (M10)';

    public function __construct(private ConciliacionEconomica $conciliacion) {}

    public function requisito(Operacion $operacion): RequisitoCierre
    {
        $cierre = CierreFinanciero::vigenteDe((int) $operacion->id);
        if ($cierre === null) {
            $pendiente = CierreFinanciero::query()->where('abierta_operacion_id', $operacion->id)->value('codigo');
            $reabierto = CierreFinanciero::query()->where('cerrada_operacion_id', $operacion->id)->orderByDesc('ciclo')->value('codigo');

            return new RequisitoCierre(self::CLAVE, self::ETIQUETA, EstadoRequisito::Pendiente, match (true) {
                $pendiente !== null => "Control financiero (M10): la solicitud de cierre financiero {$pendiente} espera la confirmación de un conciliador designado e independiente.",
                $reabierto !== null => "Control financiero (M10): el cierre financiero {$reabierto} fue reabierto y conserva su historia; falta confirmar el cierre del nuevo ciclo de conciliación.",
                default => 'Control financiero (M10): falta el cierre financiero confirmado por un conciliador designado e independiente (incluso si la orden no tiene movimientos: «no aplica» se justifica y se confirma).',
            });
        }
        if ($cierre->esCancelacion()) {
            return new RequisitoCierre(self::CLAVE, self::ETIQUETA, EstadoRequisito::Pendiente,
                "Control financiero (M10): {$cierre->codigo} es un cierre de cancelación; no habilita la finalización de la orden.");
        }
        if (ReaperturaCierreFinanciero::query()->where('abierta_cierre_id', $cierre->id)->exists()) {
            return new RequisitoCierre(self::CLAVE, self::ETIQUETA, EstadoRequisito::Pendiente,
                "Control financiero (M10): hay una solicitud de reapertura del cierre financiero {$cierre->codigo} pendiente de decisión.");
        }
        if ($cierre->estado !== EstadoCierreFinanciero::Confirmado
            || ! hash_equals($cierre->huella, $this->conciliacion->evaluar($operacion)['huella'])) {
            return new RequisitoCierre(self::CLAVE, self::ETIQUETA, EstadoRequisito::Pendiente,
                "Control financiero (M10): los datos de la orden ya no coinciden con el cierre financiero confirmado {$cierre->codigo}. Para corregirlo, solicita su reapertura (D-20).");
        }

        return new RequisitoCierre(self::CLAVE, self::ETIQUETA, EstadoRequisito::Cumplido,
            "Control financiero (M10): cierre financiero {$cierre->codigo} confirmado".($cierre->esNoAplica() ? ' como «no aplica» justificado' : '').'.');
    }
}
