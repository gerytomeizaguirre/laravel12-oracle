<?php

namespace App\Enums;

/** Equipos de campo, etapa 2: motivo general de una ausencia. El detalle (p. ej. diagnóstico) nunca se registra. */
enum TipoAusencia: string
{
    case Vacaciones = 'vacaciones';
    case Incapacidad = 'incapacidad';
    case Capacitacion = 'capacitacion';
    case Permiso = 'permiso';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Vacaciones => 'Vacaciones',
            self::Incapacidad => 'Incapacidad',
            self::Capacitacion => 'Capacitación',
            self::Permiso => 'Permiso',
        };
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
