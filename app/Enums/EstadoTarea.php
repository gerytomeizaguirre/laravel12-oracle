<?php

namespace App\Enums;

/** Tarea simple de una actividad (ARQUITECTURA_SIGO.md): pendiente → completada; cancelada con motivo. */
enum EstadoTarea: string
{
    case Pendiente = 'pendiente';
    case Completada = 'completada';
    case Cancelada = 'cancelada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Pendiente => 'Pendiente',
            self::Completada => 'Completada',
            self::Cancelada => 'Cancelada',
        };
    }

    public function terminal(): bool
    {
        return $this !== self::Pendiente;
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
