<?php

namespace App\Enums;

/**
 * M6.2: estado de generación de una ocurrencia preventiva (fecha programada de un plan).
 *
 * - generada: tiene su orden M5 en borrador. Resuelta.
 * - omitida: un gestor decidió no ejecutarla, con motivo. Resuelta.
 * - bloqueada: falta configuración o una referencia dejó de ser vigente; el programador reintenta mientras la
 *   fecha no haya pasado. La próxima fecha del plan no avanza.
 * - fallida: error inesperado; la transacción se revirtió sin orden huérfana y el programador reintenta.
 * - vencida: la fecha pasó sin orden. Pendiente de revisión: nunca se genera de forma retroactiva ni se salta
 *   en silencio (D-08 provisional).
 * - descartada: estaba bloqueada o fallida y un cambio del plan la dejó fuera de su serie de fechas.
 */
enum EstadoOcurrencia: string
{
    case Generada = 'generada';
    case Omitida = 'omitida';
    case Bloqueada = 'bloqueada';
    case Fallida = 'fallida';
    case Vencida = 'vencida';
    case Descartada = 'descartada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Generada => 'Orden generada',
            self::Omitida => 'Omitida con motivo',
            self::Bloqueada => 'Bloqueada: configuración faltante',
            self::Fallida => 'Error controlado: se reintentará',
            self::Vencida => 'Vencida: pendiente de revisión',
            self::Descartada => 'Descartada por cambio del plan',
        };
    }

    /** Resueltas: cuentan para calcular la siguiente fecha del plan. */
    public function resuelta(): bool
    {
        return in_array($this, [self::Generada, self::Omitida], true);
    }

    /** Sin orden y pendientes: pueden omitirse con motivo; las bloqueadas y fallidas se reintentan. */
    public function pendiente(): bool
    {
        return in_array($this, [self::Bloqueada, self::Fallida, self::Vencida], true);
    }

    /** @return list<string> */
    public static function valoresResueltos(): array
    {
        return [self::Generada->value, self::Omitida->value];
    }
}
