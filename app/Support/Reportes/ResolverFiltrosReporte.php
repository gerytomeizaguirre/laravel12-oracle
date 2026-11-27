<?php

namespace App\Support\Reportes;

use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Convierte los parámetros ya validados en formato (ConsultarReporteSolicitud) en filtros del reporte. Cada ID se busca con
 * el scope visiblePara del usuario que solicita: un ID ajeno o inexistente se rechaza con el mismo mensaje, sin revelar si
 * existe. Estado, tipo y criterio temporal se comparan con las listas permitidas de la definición.
 */
class ResolverFiltrosReporte
{
    public function resolver(DefinicionReporte $reporte, User $actor, array $datos): FiltrosReporte
    {
        $admitidos = $reporte->filtros();
        foreach (DefinicionReporte::FILTROS as $filtro) {
            if (isset($datos[$filtro]) && ! in_array($filtro, $admitidos, true)) {
                throw self::error($reporte, "El filtro «{$filtro}» no aplica a este reporte.");
            }
        }

        $fecha = $datos['fecha'] ?? array_key_first($reporte->fechas());
        if (! array_key_exists($fecha, $reporte->fechas())) {
            throw self::error($reporte, 'El criterio de fecha no es válido para este reporte.');
        }
        $hoy = CarbonImmutable::createFromFormat('!Y-m-d', Operacion::hoy());
        $desde = $datos['desde'] ?? $hoy->startOfMonth()->toDateString();
        $hasta = $datos['hasta'] ?? $hoy->endOfMonth()->toDateString();
        if ($hasta < $desde) {
            throw self::error($reporte, 'La fecha final no puede ser anterior a la inicial.');
        }
        $dias = CarbonImmutable::createFromFormat('!Y-m-d', $desde)->diffInDays(CarbonImmutable::createFromFormat('!Y-m-d', $hasta)) + 1;
        if ($dias > CatalogoReportes::MAX_DIAS) {
            throw self::error($reporte, 'El período no puede superar '.CatalogoReportes::MAX_DIAS.' días. Reduce el rango de fechas.');
        }

        $area = isset($datos['area']) ? Area::query()->visiblePara($actor)->find($datos['area']) : null;
        $proceso = isset($datos['proceso']) ? Proceso::query()->visiblePara($actor)->find($datos['proceso']) : null;
        $proyecto = isset($datos['proyecto']) ? Proyecto::query()->visiblePara($actor)->find($datos['proyecto']) : null;
        if ((isset($datos['area']) && ! $area) || (isset($datos['proceso']) && ! $proceso) || (isset($datos['proyecto']) && ! $proyecto)) {
            throw self::error($reporte, 'El área, proceso o proyecto no está disponible para tu cuenta.');
        }
        if ($area && $proceso && (int) $proceso->area_id !== $area->id) {
            throw self::error($reporte, 'El proceso seleccionado no pertenece al área seleccionada.');
        }

        $estado = $datos['estado'] ?? null;
        if ($estado !== null && ! array_key_exists($estado, $reporte->estados())) {
            throw self::error($reporte, 'El estado no es válido para este reporte.');
        }
        $tipo = $datos['tipo'] ?? null;
        if ($tipo !== null && ! array_key_exists($tipo, $reporte->tipos())) {
            throw self::error($reporte, 'El tipo no es válido para este reporte.');
        }

        return new FiltrosReporte($fecha, $desde, $hasta, $area, $proceso, $estado, $tipo, $proyecto);
    }

    private static function error(DefinicionReporte $reporte, string $mensaje): ValidationException
    {
        return ValidationException::withMessages(['filtros' => $mensaje])->redirectTo(route('reportes.index', ['reporte' => $reporte->clave()]));
    }
}
