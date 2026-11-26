<?php

namespace App\Enums;

/**
 * Estado administrativo del recurso (ARQUITECTURA_SIGO.md). La ocupación (reservado, en uso) no es un
 * estado: se calcula con las reservas vigentes.
 *
 * M9.1: «inactivo» solo se alcanza con InactivarRecurso (motivo, actor y fecha); no se elige en el formulario.
 * «En mantenimiento» se conserva del M5 preliminar como estado manual; su flujo formal corresponde a M9.3.
 */
enum EstadoRecurso: string
{
    case Disponible = 'disponible';
    case Mantenimiento = 'mantenimiento';
    case FueraServicio = 'fuera_servicio';
    case Inactivo = 'inactivo';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Disponible => 'Disponible',
            self::Mantenimiento => 'En mantenimiento',
            self::FueraServicio => 'Fuera de servicio',
            self::Inactivo => 'Inactivo',
        };
    }

    /** Solo un recurso disponible admite reservas nuevas y entregas. */
    public function habilitado(): bool
    {
        return $this === self::Disponible;
    }

    /** Estados que el formulario de registro y edición admite. */
    public static function editables(): array
    {
        return [self::Disponible, self::Mantenimiento, self::FueraServicio];
    }

    /** @return list<string> */
    public static function valoresEditables(): array
    {
        return array_map(fn (self $estado) => $estado->value, self::editables());
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
