<?php

namespace App\Enums;

enum EstadoInfraestructura: string
{
    case Operativa = 'operativa';
    case EnMantenimiento = 'en_mantenimiento';
    case FueraServicio = 'fuera_servicio';
    case EnConstruccion = 'en_construccion';
    /** Baja administrativa: se conserva con su historia, no admite activos nuevos y no se elige en formularios. */
    case DadaDeBaja = 'dada_de_baja';

    /** @return list<self> estados que se eligen en el formulario (la baja tiene su propia acción con motivo). */
    public static function editables(): array
    {
        return array_values(array_filter(self::cases(), fn (self $e) => $e !== self::DadaDeBaja));
    }

    public function etiqueta(): string
    {
        return match ($this) {
            self::Operativa => 'Operativa',
            self::EnMantenimiento => 'En mantenimiento',
            self::FueraServicio => 'Fuera de servicio',
            self::EnConstruccion => 'En construcción',
            self::DadaDeBaja => 'Dada de baja',
        };
    }
}
