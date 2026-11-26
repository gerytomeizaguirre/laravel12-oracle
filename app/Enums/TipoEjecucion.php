<?php

namespace App\Enums;

/**
 * M8.3: parte que debe ejecutar un entregable y tipo de cada asignación de ejecutor. Interna: personal institucional
 * (usuario). Externa: proveedor parte de un contrato del mismo proyecto. Una asignación nunca mezcla ambos.
 */
enum TipoEjecucion: string
{
    case Interna = 'interna';
    case Externa = 'externa';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Interna => 'Ejecución interna',
            self::Externa => 'Ejecución externa',
        };
    }

    /** Tipos de entregable admitidos por cada modalidad (regla provisional D-06). */
    public static function paraModalidad(ModalidadProyecto $modalidad): array
    {
        return match ($modalidad) {
            ModalidadProyecto::Interna => [self::Interna],
            ModalidadProyecto::Externa => [self::Externa],
            ModalidadProyecto::Mixta => [self::Interna, self::Externa],
        };
    }
}
