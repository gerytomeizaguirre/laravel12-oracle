<?php

namespace App\Http\Controllers\Campo;

use App\Http\Controllers\Controller;
use App\Models\Cuadrilla;
use App\Models\Especialidad;
use App\Models\Operacion;
use App\Queries\Campo\CargaTrabajo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Equipos de campo, etapa 2: carga de trabajo semanal por persona y por cuadrilla (solo consulta). */
class CargaTrabajoController extends Controller
{
    public function __invoke(Request $request, CargaTrabajo $carga): View
    {
        Gate::authorize('viewAny', Cuadrilla::class);
        $actor = $request->user();
        $filtros = $request->validate(['semana' => ['nullable', 'date_format:Y-m-d'], 'cuadrilla_id' => ['nullable', 'integer'], 'especialidad_id' => ['nullable', 'integer']]);
        $semana = $filtros['semana'] ?? now(Operacion::ZONA)->toDateString();
        // Una cuadrilla ajena no filtra: se ignora sin revelar si existe.
        $cuadrilla = isset($filtros['cuadrilla_id']) ? Cuadrilla::query()->visiblePara($actor)->find((int) $filtros['cuadrilla_id']) : null;
        $especialidad = isset($filtros['especialidad_id']) ? Especialidad::query()->find((int) $filtros['especialidad_id']) : null;
        $datos = $carga->semana($actor, $semana, $cuadrilla?->id, $especialidad?->id);

        return view('campo.carga', $datos + [
            'cuadrilla' => $cuadrilla, 'especialidad' => $especialidad,
            'opcionesEspecialidad' => Especialidad::query()->where('activo', true)->orderBy('nombre')->get(['id', 'codigo', 'nombre']),
            'opcionesCuadrilla' => Cuadrilla::query()->visiblePara($actor)->where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
            'hoy' => now(Operacion::ZONA)->toDateString(),
        ]);
    }
}
