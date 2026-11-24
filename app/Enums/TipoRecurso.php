<?php

namespace App\Enums;

/** Individual: una unidad identificable (cantidad 1). Por cantidad: existencia fungible con unidad de medida. */
enum TipoRecurso: string
{
    case Individual = 'individual';
    case Cantidad = 'cantidad';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Individual => 'Individual',
            self::Cantidad => 'Por cantidad',
        };
    }

    public function descripcion(): string
    {
        return match ($this) {
            self::Individual => 'Una unidad identificable por número de serie. Solo admite una reserva a la vez en cada período.',
            self::Cantidad => 'Existencia medida en unidades. Varias reservas pueden compartirla mientras la ocupación simultánea no supere la cantidad total.',
        };
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
