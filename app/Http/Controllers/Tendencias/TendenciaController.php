<?php

namespace App\Http\Controllers\Tendencias;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tendencias\ConsultarTendenciaSolicitud;
use App\Models\Area;
use App\Models\Proceso;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Tendencias\CatalogoTendencias;
use App\Support\Tendencias\Periodo;
use App\Support\Tendencias\ResolverFiltrosTendencia;
use Illuminate\View\View;

/**
 * M11.4: tendencias e indicadores históricos (solo lectura). Autoriza el grupo antes de cualquier agregación y
 * resuelve los filtros con el alcance del actor en cada solicitud. Sin endpoint JSON: las gráficas son SVG del servidor.
 */
class TendenciaController extends Controller
{
    public function index(ConsultarTendenciaSolicitud $request, CatalogoTendencias $catalogo, ResolverFiltrosTendencia $resolver): View
    {
        $actor = $request->user();
        $datos = $request->validated();
        $disponibles = $catalogo->disponiblesPara($actor);
        abort_if($disponibles === [], 403);
        $clave = $datos['grupo'] ?? array_key_first($disponibles);
        $grupo = $catalogo->obtener($clave);
        abort_unless($grupo !== null && $grupo->autorizado($actor), 403);
        $filtros = $resolver->resolver($actor, $datos, $clave);
        $reportes = app(CatalogoReportes::class)->disponiblesPara($actor);

        return view('tendencias.index', [
            'disponibles' => $disponibles,
            'grupo' => $grupo,
            'filtros' => $filtros,
            'series' => $grupo->series($actor, $filtros),
            'reportes' => array_intersect_key($grupo->reportes(), $reportes),
            'granularidades' => Periodo::GRANULARIDADES,
            'areas' => Area::query()->visiblePara($actor)->orderBy('nombre')->get(['id', 'nombre']),
            'procesos' => Proceso::query()->visiblePara($actor)->when($filtros->area, fn ($q) => $q->where('area_id', $filtros->area->id))
                ->orderBy('nombre')->get(['id', 'area_id', 'nombre']),
            'consultado' => now(),
        ]);
    }
}
