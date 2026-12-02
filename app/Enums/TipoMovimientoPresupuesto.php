<?php

namespace App\Enums;

/**
 * Estado de cuenta del presupuesto anual. La asignación y la reasignación distribuyen disponibilidad: no son efectivo.
 * El compromiso reserva saldo; el gasto es el egreso real (si liquida un compromiso, lo sustituye y no se descuenta dos
 * veces); el ingreso real aumenta la disponibilidad del área.
 */
enum TipoMovimientoPresupuesto: string
{
    case Asignacion = 'asignacion';
    case Compromiso = 'compromiso';
    case Gasto = 'gasto';
    case Ingreso = 'ingreso';
    case Reasignacion = 'reasignacion';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Asignacion => 'Asignación presupuestaria',
            self::Compromiso => 'Compromiso',
            self::Gasto => 'Gasto (egreso real)',
            self::Ingreso => 'Ingreso real',
            self::Reasignacion => 'Reasignación',
        };
    }

    /** Movimientos que puede registrar un Supervisor sobre un mantenimiento o proyecto. @return list<self> */
    public static function operativos(): array
    {
        return [self::Compromiso, self::Gasto, self::Ingreso];
    }
}
