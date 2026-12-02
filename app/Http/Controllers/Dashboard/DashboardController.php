<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Proceso;
use App\Queries\Dashboard\PanelOperativo;
use App\Queries\Mantenimientos\ResumenInfraestructura;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request, PanelOperativo $panel): View
    {
        $actor = $request->user();
        $datos = $request->validate([
            'area' => ['nullable', 'integer', 'min:1'],
            'proceso' => ['nullable', 'integer', 'min:1'],
        ]);
        $area = isset($datos['area']) ? Area::query()->visiblePara($actor)->find($datos['area']) : null;
        $proceso = isset($datos['proceso']) ? Proceso::query()->visiblePara($actor)->find($datos['proceso']) : null;
        if ((isset($datos['area']) && ! $area) || (isset($datos['proceso']) && ! $proceso)
            || ($area && $proceso && $proceso->area_id !== $area->id)) {
            throw ValidationException::withMessages(['filtros' => 'El área o proceso no está disponible para tu cuenta.']);
        }

        return view('dashboard.index', [
            'indicadores' => $panel->consultar($actor, $area?->id, $proceso?->id),
            'resumen' => app(ResumenInfraestructura::class)->consultar($actor),
            'areas' => Area::query()->visiblePara($actor)->orderBy('nombre')->get(['id', 'nombre']),
            'procesos' => Proceso::query()->visiblePara($actor)->when($area, fn ($q) => $q->where('area_id', $area->id))
                ->orderBy('nombre')->get(['id', 'area_id', 'nombre']),
            'area' => $area,
            'proceso' => $proceso,
            'corte' => now(),
        ]);
    }
}
