<?php

namespace App\Enums;

/**
 * Cómo se combinan tiempo y uso en una periodicidad combinada. No hay valor por defecto: el
 * administrador debe elegir explícitamente (D-08). Nunca se deduce de un texto como «6 meses / 1000 h».
 */
enum CombinacionPeriodicidad: string
{
    /** Un único vencimiento: el primero de los dos umbrales que se alcance; ambos contadores se reinician al ejecutar. */
    case LoQueOcurraPrimero = 'lo_que_ocurra_primero';
    /** Dos vencimientos independientes: cada umbral genera su propia ejecución y lleva su propio contador. */
    case Independientes = 'independientes';

    public function etiqueta(): string
    {
        return match ($this) {
            self::LoQueOcurraPrimero => 'Lo que ocurra primero (un solo vencimiento)',
            self::Independientes => 'Ambos por separado (dos vencimientos independientes)',
        };
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
