<?php

namespace App\Enums;

/** Qué dispara un mantenimiento preventivo: el calendario, el uso medido del activo o lo que ocurra primero. */
enum DisparadorMantenimiento: string
{
    case Tiempo = 'tiempo';
    case Uso = 'uso';
    case TiempoOUso = 'tiempo_o_uso';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Tiempo => 'Tiempo',
            self::Uso => 'Uso (distancia, horas u otra medida)',
            self::TiempoOUso => 'Tiempo o uso (lo que ocurra primero)',
        };
    }

    public function usaCalendario(): bool
    {
        return $this !== self::Uso;
    }

    public function usaMedidor(): bool
    {
        return $this !== self::Tiempo;
    }
}
