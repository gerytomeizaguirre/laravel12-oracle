<?php

namespace App\Enums;

/** Tipo de regla de periodicidad de una plantilla. Los intervalos se guardan en columnas numéricas aparte. */
enum Periodicidad: string
{
    case BajoDemanda = 'bajo_demanda';
    case Tiempo = 'tiempo';
    case Uso = 'uso';
    case TiempoYUso = 'tiempo_y_uso';

    public function etiqueta(): string
    {
        return match ($this) {
            self::BajoDemanda => 'Sin periodicidad (bajo demanda)',
            self::Tiempo => 'Por tiempo (calendario)',
            self::Uso => 'Por uso (horas de funcionamiento)',
            self::TiempoYUso => 'Combinada: tiempo y uso',
        };
    }

    public function usaTiempo(): bool
    {
        return $this === self::Tiempo || $this === self::TiempoYUso;
    }

    public function usaUso(): bool
    {
        return $this === self::Uso || $this === self::TiempoYUso;
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
