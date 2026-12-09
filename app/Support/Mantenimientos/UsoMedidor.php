<?php

namespace App\Support\Mantenimientos;

use App\Enums\EstadoLectura;
use App\Models\LecturaMedidor;
use App\Models\Medidor;

/**
 * Plan v4: uso acumulado de un medidor (horas, kilómetros, ciclos…) a partir de sus lecturas válidas. Para los
 * medidores sustituidos se usa el valor equivalente continuo (valor_equivalente), de modo que el conteo no se reinicia.
 */
final class UsoMedidor
{
    /** Uso acumulado de la última lectura válida o corregida, o null si no hay lecturas. */
    public static function acumulado(int $medidorId): ?string
    {
        $lectura = LecturaMedidor::query()->where('medidor_id', $medidorId)
            ->whereIn('estado', [EstadoLectura::Valida->value, EstadoLectura::Corregida->value])
            ->orderByDesc('medido_at')->orderByDesc('id')->first(['valor', 'valor_equivalente']);

        return $lectura === null ? null : (string) ($lectura->valor_equivalente ?? $lectura->valor);
    }

    /** Valor que se proyecta en la regresión: el equivalente continuo en medidores de uso, el valor leído en los de condición. */
    public static function valorProyectable(Medidor $medidor, LecturaMedidor $lectura): float
    {
        return (float) ($medidor->esUso() && $lectura->valor_equivalente !== null ? $lectura->valor_equivalente : $lectura->valor);
    }
}
