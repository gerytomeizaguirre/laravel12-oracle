<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\ConsultarCentroMandoSolicitud;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Queries\Dashboard\CentroMando;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Fase 5 (mejora 3): centro de mando ejecutivo de solo lectura (M11), con el alcance y filtros del panel. */
class CentroMandoController extends Controller
{
    public function index(ConsultarCentroMandoSolicitud $request, CentroMando $centro): View
    {
        $actor = $request->user();
        $datos = $request->validated();
        $area = isset($datos['area']) ? Area::query()->visiblePara($actor)->find($datos['area']) : null;
        $proceso = isset($datos['proceso']) ? Proceso::query()->visiblePara($actor)->find($datos['proceso']) : null;
        if ((isset($datos['area']) && ! $area) || (isset($datos['proceso']) && ! $proceso)
            || ($area && $proceso && $proceso->area_id !== $area->id)) {
            throw ValidationException::withMessages(['filtros' => 'El área o proceso no está disponible para tu cuenta.']);
        }
        $hoy = CarbonImmutable::createFromFormat('!Y-m-d', Operacion::hoy());
        $desde = isset($datos['desde']) ? CarbonImmutable::createFromFormat('!Y-m-d', $datos['desde']) : $hoy->startOfMonth();
        $hasta = isset($datos['hasta']) ? CarbonImmutable::createFromFormat('!Y-m-d', $datos['hasta']) : $hoy;
        if ($desde->diffInDays($hasta) + 1 > ConsultarCentroMandoSolicitud::DIAS_MAXIMOS) {
            throw ValidationException::withMessages(['hasta' => 'El período puede abarcar como máximo '.ConsultarCentroMandoSolicitud::DIAS_MAXIMOS.' días.']);
        }

        return view('dashboard.centro-mando', [
            'datos' => $centro->consultar($actor, $area?->id, $proceso?->id, $desde, $hasta),
            'areas' => Area::query()->visiblePara($actor)->orderBy('nombre')->get(['id', 'nombre']),
            'procesos' => Proceso::query()->visiblePara($actor)->when($area, fn ($q) => $q->where('area_id', $area->id))
                ->orderBy('nombre')->get(['id', 'area_id', 'codigo', 'nombre']),
            'filtros' => ['area' => $area?->id, 'proceso' => $proceso?->id, 'desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d')],
            'corte' => now(),
        ]);
    }
}
