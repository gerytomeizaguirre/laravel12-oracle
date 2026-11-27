<?php

namespace App\Enums;

/**
 * M5.3: decisiones de autorización diferenciadas (RF-040). La técnica se solicita desde el panel de la orden; la
 * presupuestaria (M10.1, RF-085) se crea solo al presentar una versión de presupuesto y usa el mismo motor.
 */
enum TipoAutorizacion: string
{
    case Tecnica = 'tecnica';
    case Presupuestaria = 'presupuestaria';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Tecnica => 'Autorización técnica',
            self::Presupuestaria => 'Autorización presupuestaria',
        };
    }

    /**
     * Solicitud genérica desde el panel de autorización: solo la técnica. La presupuestaria (M10.1) se solicita
     * exclusivamente al presentar una versión de presupuesto (PresentarPresupuesto), que fija su alcance y huella.
     */
    public function habilitada(): bool
    {
        return $this === self::Tecnica;
    }
}
