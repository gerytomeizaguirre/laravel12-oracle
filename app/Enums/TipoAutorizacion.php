<?php

namespace App\Enums;

/**
 * M5.3: decisiones de autorización diferenciadas (RF-040). La técnica está habilitada; la presupuestaria queda
 * preparada pero deshabilitada hasta definir moneda, montos y aprobadores económicos (D-04/D-05).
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

    public function habilitada(): bool
    {
        return $this === self::Tecnica;
    }
}
