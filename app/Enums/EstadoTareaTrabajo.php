<?php

namespace App\Enums;

enum EstadoTareaTrabajo: string
{
    case Pendiente = 'pendiente';
    case EnProgreso = 'en_progreso';
    case Completada = 'completada';
    // La revisión de calidad no conforme reabre la tarea; no se elige a mano.
    case Reabierta = 'reabierta';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Pendiente => 'Pendiente',
            self::EnProgreso => 'En progreso',
            self::Completada => 'Completada',
            self::Reabierta => 'Reabierta',
        };
    }

    /** Estados que el operador elige al registrar avance. @return list<self> */
    public static function seleccionables(): array
    {
        return [self::Pendiente, self::EnProgreso, self::Completada];
    }
}
