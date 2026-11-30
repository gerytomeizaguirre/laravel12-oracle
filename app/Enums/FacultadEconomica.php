<?php

namespace App\Enums;

enum FacultadEconomica: string
{
    case Gestor = 'gestor';
    case Aprobador = 'aprobador';
    case Conciliador = 'conciliador';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Gestor => 'Gestor económico',
            self::Aprobador => 'Aprobador económico',
            self::Conciliador => 'Revisor y conciliador',
        };
    }
}
