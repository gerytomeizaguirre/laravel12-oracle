<?php

namespace App\Support\Planificacion;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Fase 5 (Gantt): escala de días civiles de una representación de solo lectura. Convierte fechas de calendario
 * (sin hora ni zona) en posiciones porcentuales; nunca modifica fechas ni estados.
 */
final class EscalaGantt
{
    public readonly int $dias;

    public function __construct(public readonly CarbonImmutable $desde, public readonly CarbonImmutable $hasta)
    {
        $this->dias = (int) $desde->diffInDays($hasta) + 1;
    }

    /** Escala que cubre todas las fechas indicadas (nulas ignoradas); con una sola fecha, ese día. */
    public static function cubriendo(CarbonImmutable ...$fechas): self
    {
        $ordenadas = collect($fechas)->sortBy(fn (CarbonImmutable $f) => $f->format('Y-m-d'))->values();

        return new self($ordenadas->first()->startOfDay(), $ordenadas->last()->startOfDay());
    }

    /**
     * Barra de un período: desplazamiento y ancho en porcentaje, recortados a la escala. Null si el período queda
     * completamente fuera. `recortada_*` indica que el período continúa fuera del rango visible.
     *
     * @return array{izquierda: float, ancho: float, recortada_inicio: bool, recortada_fin: bool}|null
     */
    public function barra(CarbonImmutable $inicio, CarbonImmutable $fin): ?array
    {
        if ($fin->lt($this->desde) || $inicio->gt($this->hasta)) {
            return null;
        }
        $desde = $inicio->lt($this->desde) ? $this->desde : $inicio;
        $hasta = $fin->gt($this->hasta) ? $this->hasta : $fin;

        return [
            'izquierda' => $this->porcentaje((int) $this->desde->diffInDays($desde)),
            'ancho' => max($this->porcentaje((int) $desde->diffInDays($hasta) + 1), 0.5),
            'recortada_inicio' => $inicio->lt($this->desde),
            'recortada_fin' => $fin->gt($this->hasta),
        ];
    }

    /** Posición de un día (centro de la celda) o null si cae fuera de la escala. */
    public function marca(CarbonImmutable $fecha): ?float
    {
        if ($fecha->lt($this->desde) || $fecha->gt($this->hasta)) {
            return null;
        }

        return $this->porcentaje((int) $this->desde->diffInDays($fecha)) + $this->porcentaje(1) / 2;
    }

    /**
     * Divisiones de la cabecera: meses (si la escala supera 45 días) o semanas que empiezan en lunes.
     *
     * @return list<array{etiqueta: string, izquierda: float, ancho: float}>
     */
    public function divisiones(): array
    {
        $porMes = $this->dias > 45;
        $meses = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        $resultado = [];
        $cursor = $this->desde;
        while ($cursor->lte($this->hasta)) {
            $fin = $porMes ? $cursor->endOfMonth()->startOfDay() : $cursor->endOfWeek(CarbonInterface::SUNDAY)->startOfDay();
            if ($fin->gt($this->hasta)) {
                $fin = $this->hasta;
            }
            $barra = $this->barra($cursor, $fin);
            $resultado[] = [
                'etiqueta' => $porMes ? $meses[$cursor->month - 1].' '.$cursor->format('Y') : $cursor->format('d/m'),
                'izquierda' => $barra['izquierda'],
                'ancho' => $barra['ancho'],
            ];
            $cursor = $fin->addDay();
        }

        return $resultado;
    }

    private function porcentaje(int $dias): float
    {
        return round($dias * 100 / $this->dias, 3);
    }
}
