<?php

namespace App\Enums;

/** Prioridades y gravedades del MVP: baja, media, alta y crítica, sin P0/P1 ni SLA. */
enum Prioridad: string
{
    case Baja = 'baja';
    case Media = 'media';
    case Alta = 'alta';
    case Critica = 'critica';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Baja => 'Baja',
            self::Media => 'Media',
            self::Alta => 'Alta',
            self::Critica => 'Crítica',
        };
    }

    /** Orden de urgencia: 0 es la más urgente. */
    public function peso(): int
    {
        return match ($this) {
            self::Critica => 0,
            self::Alta => 1,
            self::Media => 2,
            self::Baja => 3,
        };
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
