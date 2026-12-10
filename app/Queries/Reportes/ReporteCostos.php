<?php

namespace App\Queries\Reportes;

use App\Models\User;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Support\Contabilidad\AlcanceCostos;
use App\Support\Reportes\DefinicionReporte;
use App\Support\Reportes\FiltrosReporte;

/**
 * Plan v4: base de los reportes de costos (Gastos, Sueldos, Comparación). Sus filas combinan varias fuentes
 * (CostosOperacion), así que se calculan una vez por solicitud y se paginan en memoria; el alcance lo aplica
 * CostosOperacion (Administrador: todo; Supervisor: sus infraestructuras). Solo quien ve importes los genera.
 */
abstract class ReporteCostos extends DefinicionReporte
{
    /** @var array<string, list<array<string, mixed>>> */
    private array $cache = [];

    /** @return list<array<string, mixed>> todas las filas, en orden fijo */
    abstract protected function calcular(User $actor, FiltrosReporte $filtros): array;

    public function autorizado(User $actor): bool
    {
        return AlcanceCostos::veAlgo($actor);
    }

    public function contar(User $actor, FiltrosReporte $filtros): int
    {
        return count($this->todas($actor, $filtros));
    }

    public function filas(User $actor, FiltrosReporte $filtros, int $desde, int $cantidad): array
    {
        return array_slice($this->todas($actor, $filtros), $desde, $cantidad);
    }

    /** @return list<array<string, mixed>> */
    protected function todas(User $actor, FiltrosReporte $filtros): array
    {
        $clave = $actor->id.'|'.json_encode($filtros->consulta());

        return $this->cache[$clave] ??= $this->calcular($actor, $filtros);
    }

    protected static function filtrosCosto(FiltrosReporte $f): FiltrosCosto
    {
        return new FiltrosCosto($f->desde, $f->hasta, $f->infraestructura?->id, $f->activo?->id, $f->tipoActivo?->id, $f->tipoMantenimiento,
            $f->ejecucion, $f->persona?->id, $f->empresa?->id, proyectoId: $f->proyecto?->id);
    }

    /** Centavos → texto decimal exacto de 2 decimales (columna «moneda»). */
    protected static function decimal(int $centavos): string
    {
        return number_format($centavos / 100, 2, '.', '');
    }

    protected static function moneda(): string
    {
        return (string) config('moneda.predeterminada', 'GTQ');
    }
}
