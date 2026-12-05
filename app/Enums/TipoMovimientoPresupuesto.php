<?php

namespace App\Enums;

/**
 * Estado de cuenta del presupuesto anual. La asignación y la reasignación distribuyen disponibilidad: no son efectivo.
 * El compromiso reserva saldo; el gasto es el egreso real (si liquida un compromiso, lo sustituye y no se descuenta dos
 * veces); el ingreso real aumenta la disponibilidad del área. La liberación (adquisiciones) devuelve al disponible el
 * saldo no ejecutado de un compromiso al cerrar o anular una orden de compra; no es gasto ni ingreso.
 */
enum TipoMovimientoPresupuesto: string
{
    case Asignacion = 'asignacion';
    case Compromiso = 'compromiso';
    case Gasto = 'gasto';
    case Ingreso = 'ingreso';
    case Reasignacion = 'reasignacion';
    case Liberacion = 'liberacion';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Asignacion => 'Asignación presupuestaria',
            self::Compromiso => 'Compromiso',
            self::Gasto => 'Gasto (egreso real)',
            self::Ingreso => 'Ingreso real',
            self::Reasignacion => 'Reasignación',
            self::Liberacion => 'Liberación de compromiso',
        };
    }

    /** Movimientos que puede registrar un Supervisor sobre un mantenimiento o proyecto. @return list<self> */
    public static function operativos(): array
    {
        return [self::Compromiso, self::Gasto, self::Ingreso];
    }
}
