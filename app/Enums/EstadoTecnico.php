<?php

namespace App\Enums;

/**
 * Condición técnica u operativa del equipo. Es independiente de la habilitación administrativa
 * (activo/inactivo): un equipo averiado sigue activo en el catálogo y podrá recibir un correctivo.
 */
enum EstadoTecnico: string
{
    case Operativo = 'operativo';
    case EnMantenimiento = 'en_mantenimiento';
    case Averiado = 'averiado';
    case FueraDeServicio = 'fuera_de_servicio';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Operativo => 'Operativo',
            self::EnMantenimiento => 'En mantenimiento',
            self::Averiado => 'Averiado',
            self::FueraDeServicio => 'Fuera de servicio',
        };
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
