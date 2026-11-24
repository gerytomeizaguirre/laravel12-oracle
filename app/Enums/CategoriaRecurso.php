<?php

namespace App\Enums;

/** Categorías del catálogo (pestañas de la pantalla 16). El prefijo forma el código del recurso. */
enum CategoriaRecurso: string
{
    case Equipos = 'equipos';
    case Vehiculos = 'vehiculos';
    case Herramientas = 'herramientas';
    case Materiales = 'materiales';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Equipos => 'Equipos y maquinaria',
            self::Vehiculos => 'Vehículos y flota',
            self::Herramientas => 'Instrumental y herramientas',
            self::Materiales => 'Materiales e insumos',
        };
    }

    public function prefijo(): string
    {
        return match ($this) {
            self::Equipos => 'EQ',
            self::Vehiculos => 'VE',
            self::Herramientas => 'IN',
            self::Materiales => 'MAT',
        };
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
