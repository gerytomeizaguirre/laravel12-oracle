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
    // Etapa 2: traslado entre materiales (sale del origen al enviar; entra al destino al recibir o al origen si se cancela).
    case TrasladoSalida = 'traslado_salida';
    case TrasladoEntrada = 'traslado_entrada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Entrada => 'Entrada',
            self::Consumo => 'Consumo',
            self::Devolucion => 'Devolución de sobrante',
            self::AjusteEntrada => 'Ajuste (suma)',
            self::AjusteSalida => 'Ajuste (resta)',
            self::TrasladoSalida => 'Traslado (salida)',
            self::TrasladoEntrada => 'Traslado (entrada)',
        };
    }

    /** Suma o resta a la existencia. */
    public function suma(): bool
    {
        return in_array($this, [self::Entrada, self::Devolucion, self::AjusteEntrada, self::TrasladoEntrada], true);
    }

    public function esAjuste(): bool
    {
        return $this === self::AjusteEntrada || $this === self::AjusteSalida;
    }

    /** Entradas valoradas que recalculan el costo promedio ponderado (D-30). */
    public function valorada(): bool
    {
        return $this === self::Entrada || $this === self::TrasladoEntrada;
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
