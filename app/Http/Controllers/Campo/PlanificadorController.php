<?php

namespace App\Http\Controllers\Campo;

use App\Http\Controllers\Controller;
use App\Models\Cuadrilla;
use App\Models\Especialidad;
use App\Models\Operacion;
use App\Queries\Campo\PlanificadorDiario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Planificador diario: trabajos del día por persona, con reasignación arrastrando o con el selector (solo lectura aquí). */
class PlanificadorController extends Controller
{
    public function __invoke(Request $request, PlanificadorDiario $planificador): View
    {
        Gate::authorize('viewAny', Cuadrilla::class);
        $actor = $request->user();
        $filtros = $request->validate(['fecha' => ['nullable', 'date_format:Y-m-d'], 'cuadrilla_id' => ['nullable', 'integer'], 'especialidad_id' => ['nullable', 'integer']]);
        // Una cuadrilla ajena o una especialidad inexistente no filtran: se ignoran sin revelar nada.
        $cuadrilla = isset($filtros['cuadrilla_id']) ? Cuadrilla::query()->visiblePara($actor)->find((int) $filtros['cuadrilla_id']) : null;
        $especialidad = isset($filtros['especialidad_id']) ? Especialidad::query()->find((int) $filtros['especialidad_id']) : null;
        $datos = $planificador->dia($actor, $filtros['fecha'] ?? now(Operacion::ZONA)->toDateString(), $cuadrilla?->id, $especialidad?->id);

        return view('campo.planificador', $datos + [
            'cuadrilla' => $cuadrilla, 'especialidad' => $especialidad, 'hoy' => now(Operacion::ZONA)->toDateString(),
            'opcionesCuadrilla' => Cuadrilla::query()->visiblePara($actor)->where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
            'opcionesEspecialidad' => Especialidad::query()->where('activo', true)->orderBy('nombre')->get(['id', 'codigo', 'nombre']),
        ]);
    }
}
