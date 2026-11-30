<?php

namespace App\Enums;

enum CondicionAlerta: string
{
    case SobreMaximo = 'sobre_maximo';
    case BajoMinimo = 'bajo_minimo';

    public function etiqueta(): string
    {
        return match ($this) {
            self::SobreMaximo => 'Por encima del umbral máximo',
            self::BajoMinimo => 'Por debajo del umbral mínimo',
        };
    }
}
