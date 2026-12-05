<?php

namespace App\Enums;

/**
 * Inventario de consumo (etapa 1): tipos del libro de movimientos de un material. Las entradas y los ajustes los
 * registra quien custodia el material; el consumo y la devolución, quien ejecuta la actividad o el mantenimiento.
 */
enum TipoMovimientoMaterial: string
{
    case Entrada = 'entrada';
    case Consumo = 'consumo';
    case Devolucion = 'devolucion';
    case AjusteEntrada = 'ajuste_entrada';
    case AjusteSalida = 'ajuste_salida';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Entrada => 'Entrada',
            self::Consumo => 'Consumo',
            self::Devolucion => 'Devolución de sobrante',
            self::AjusteEntrada => 'Ajuste (suma)',
            self::AjusteSalida => 'Ajuste (resta)',
        };
    }

    /** Suma o resta a la existencia. */
    public function suma(): bool
    {
        return in_array($this, [self::Entrada, self::Devolucion, self::AjusteEntrada], true);
    }

    public function esAjuste(): bool
    {
        return $this === self::AjusteEntrada || $this === self::AjusteSalida;
    }

    /** Movimientos que exigen una actividad o un mantenimiento como contexto. */
    public function conContexto(): bool
    {
        return $this === self::Consumo || $this === self::Devolucion;
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
