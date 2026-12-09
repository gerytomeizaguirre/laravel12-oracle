<?php

namespace App\Queries\Reportes;

use App\Models\User;
use App\Queries\Contabilidad\ComparacionEjecucion;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;

/**
 * Plan v4: comparación de mantenimientos preventivos cerrados con personal interno y con empresa externa, por tipo de
 * activo (o por plan si se filtra un activo).
 */
class ReporteComparacion extends ReporteCostos
{
    public function clave(): string
    {
        return 'comparacion';
    }

    public function titulo(): string
    {
        return 'Personal interno vs empresa externa';
    }

    public function descripcion(): string
    {
        return 'Preventivos cerrados: ejecuciones, costo promedio, diferencia, duración, calidad, correctivos a 90 días y ahorro anual estimado.';
    }

    public function filtros(): array
    {
        return ['infraestructura', 'activo', 'tipo_activo'];
    }

    public function fechas(): array
    {
        return ['cierre' => ['etiqueta' => 'Cierre del mantenimiento', 'descripcion' => 'Preventivos cerrados (revisión conforme) dentro del período.']];
    }

    public function unidad(): string
    {
        return 'grupos';
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('grupo', 'Tipo de activo / plan', 'texto', 24), new Columna('internas', 'Ejecuciones internas', 'entero', 10),
            new Columna('externas', 'Ejecuciones externas', 'entero', 10), new Columna('prom_interno', 'Costo prom. interno', 'moneda', 14),
            new Columna('prom_externo', 'Costo prom. externo', 'moneda', 14), new Columna('diferencia', 'Diferencia (ext. − int.)', 'moneda', 14),
            new Columna('dias_interno', 'Días prom. interno', 'cantidad', 10), new Columna('dias_externo', 'Días prom. externo', 'cantidad', 10),
            new Columna('correctivos', 'Correctivos 90 d (int./ext.)', 'texto', 12), new Columna('ahorro', 'Ahorro anual estimado', 'moneda', 14),
            new Columna('conclusion', 'Conclusión', 'texto', 50),
        ];
    }

    protected function calcular(User $actor, FiltrosReporte $filtros): array
    {
        $f = new FiltrosCosto($filtros->desde, $filtros->hasta, $filtros->infraestructura?->id, $filtros->activo?->id, $filtros->tipoActivo?->id);
        $grupos = app(ComparacionEjecucion::class)->porTipoActivo($actor, $f);

        return $grupos->map(fn ($c) => array_filter([
            'grupo' => $c['nombre'], 'internas' => $c['internas'], 'externas' => $c['externas'],
            'prom_interno' => $c['interna'] ? self::decimal($c['interna']['promedio']) : null,
            'prom_externo' => $c['externa'] ? self::decimal($c['externa']['promedio']) : null,
            'diferencia' => $c['diferencia'] !== null ? self::decimal($c['diferencia']) : null,
            'dias_interno' => $c['interna'] ? number_format($c['interna']['dias'], 3, '.', '') : null,
            'dias_externo' => $c['externa'] ? number_format($c['externa']['dias'], 3, '.', '') : null,
            'correctivos' => $c['interna'] && $c['externa'] ? $c['interna']['correctivos'].' / '.$c['externa']['correctivos'] : null,
            'ahorro' => $c['ahorro_anual'] !== null ? self::decimal($c['ahorro_anual']) : null,
            'conclusion' => $c['conclusion'],
        ], fn ($v) => $v !== null))->values()->all();
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $filas = $this->todas($actor, $filtros);

        return [
            self::total('Grupos comparados', count(array_filter($filas, fn ($f) => isset($f['diferencia'])))),
            self::total('Grupos sin historial de ambos tipos', count(array_filter($filas, fn ($f) => ! isset($f['diferencia'])))),
        ];
    }
}
