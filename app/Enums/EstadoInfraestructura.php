<?php

namespace App\Enums;

enum EstadoInfraestructura: string
{
    case Operativa = 'operativa';
    case EnMantenimiento = 'en_mantenimiento';
    case FueraServicio = 'fuera_servicio';
    case EnConstruccion = 'en_construccion';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Operativa => 'Operativa',
            self::EnMantenimiento => 'En mantenimiento',
            self::FueraServicio => 'Fuera de servicio',
            self::EnConstruccion => 'En construcción',
        };
    }
}
