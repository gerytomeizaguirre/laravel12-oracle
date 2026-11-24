<?php

namespace App\Enums;

/** Nivel de una regla de aplicabilidad del catálogo. Todas pertenecen a un proceso. */
enum NivelAplicacion: string
{
    case Proceso = 'proceso';
    case Subarea = 'subarea';
    case TipoActivo = 'tipo_activo';
    case Activo = 'activo';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Proceso => 'Proceso completo',
            self::Subarea => 'Subárea',
            self::TipoActivo => 'Tipo de activo',
            self::Activo => 'Activo individual',
        };
    }

    /** Campo de destino que exige este nivel (además de proceso_id). */
    public function campo(): ?string
    {
        return match ($this) {
            self::Proceso => null,
            self::Subarea => 'subarea_id',
            self::TipoActivo => 'tipo_activo_id',
            self::Activo => 'activo_id',
        };
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
