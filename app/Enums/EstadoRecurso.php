<?php

namespace App\Enums;

/**
 * Estado administrativo del recurso (ARQUITECTURA_SIGO.md). La ocupación (reservado, en uso) no es un
 * estado: se calcula con las reservas vigentes.
 */
enum EstadoRecurso: string
{
    case Disponible = 'disponible';
    case Mantenimiento = 'mantenimiento';
    case FueraServicio = 'fuera_servicio';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Disponible => 'Disponible',
            self::Mantenimiento => 'En mantenimiento',
            self::FueraServicio => 'Fuera de servicio',
        };
    }

    /** Solo un recurso disponible admite reservas nuevas y entregas. */
    public function habilitado(): bool
    {
        return $this === self::Disponible;
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
