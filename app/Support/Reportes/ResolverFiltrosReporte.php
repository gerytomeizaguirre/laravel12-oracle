<?php

namespace App\Support\Reportes;

use App\Models\InfraestructuraCritica;
use App\Models\User;
use App\Support\Zona;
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
        $hoy = CarbonImmutable::createFromFormat('!Y-m-d', Zona::hoy());
        $desde = $datos['desde'] ?? $hoy->startOfMonth()->toDateString();
        $hasta = $datos['hasta'] ?? $hoy->endOfMonth()->toDateString();
        if ($hasta < $desde) {
            throw self::error($reporte, 'La fecha final no puede ser anterior a la inicial.');
        }
        $dias = CarbonImmutable::createFromFormat('!Y-m-d', $desde)->diffInDays(CarbonImmutable::createFromFormat('!Y-m-d', $hasta)) + 1;
        if ($dias > CatalogoReportes::MAX_DIAS) {
            throw self::error($reporte, 'El período no puede superar '.CatalogoReportes::MAX_DIAS.' días. Reduce el rango de fechas.');
        }

        $infraestructura = isset($datos['infraestructura'])
            ? InfraestructuraCritica::query()->visiblePara($actor)->find($datos['infraestructura']) : null;
        if (isset($datos['infraestructura']) && ! $infraestructura) {
            throw self::error($reporte, 'La infraestructura no está disponible para tu cuenta.');
        }

        $estado = $datos['estado'] ?? null;
        if ($estado !== null && ! array_key_exists($estado, $reporte->estados())) {
            throw self::error($reporte, 'El estado no es válido para este reporte.');
        }
        $tipo = $datos['tipo'] ?? null;
        if ($tipo !== null && ! array_key_exists($tipo, $reporte->tipos())) {
            throw self::error($reporte, 'El tipo no es válido para este reporte.');
        }

        return new FiltrosReporte($fecha, $desde, $hasta, $infraestructura, $estado, $tipo);
    }

    private static function error(DefinicionReporte $reporte, string $mensaje): ValidationException
    {
        return ValidationException::withMessages(['filtros' => $mensaje])->redirectTo(route('reportes.index', ['reporte' => $reporte->clave()]));
    }
}
