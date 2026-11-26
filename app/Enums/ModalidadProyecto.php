<?php

namespace App\Enums;

/**
 * M8.1 (RF-063): modalidad de ejecución DECLARADA al registrar el proyecto. No afirma que existan ejecutores,
 * contratistas ni contratos: esos datos llegan en M8.2 (contratos) y M8.3 (asignaciones).
 */
enum ModalidadProyecto: string
{
    case Interna = 'interna';
    case Externa = 'externa';
    case Mixta = 'mixta';

    public function etiqueta(): string
    {
        return ucfirst($this->value);
    }

    public function descripcion(): string
    {
        return match ($this) {
            self::Interna => 'Trabajo previsto para personal institucional.',
            self::Externa => 'Trabajo previsto para uno o varios proveedores o contratistas.',
            self::Mixta => 'Colaboración de personal institucional y ejecutores externos.',
        };
    }

    /** Externa y mixta dependen de contratistas y contratos (M8.2) y de la distribución del trabajo (M8.3). */
    public function requiereEjecutoresExternos(): bool
    {
        return $this !== self::Interna;
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
