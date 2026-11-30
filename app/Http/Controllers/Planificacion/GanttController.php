<?php

namespace App\Http\Controllers\Planificacion;

use App\Http\Controllers\Controller;
use App\Http\Requests\Planificacion\ConsultarGanttSolicitud;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Queries\Planificacion\CronogramaGantt;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Fase 5 (mejora 4): vistas Gantt de solo lectura. Ninguna acción escribe ni modifica fechas o estados. */
class GanttController extends Controller
{
    public function cartera(ConsultarGanttSolicitud $request, CronogramaGantt $gantt): View
    {
        $actor = $request->user();
        $datos = $request->validated();
        $hoy = CarbonImmutable::createFromFormat('!Y-m-d', Operacion::hoy());
        $desde = isset($datos['desde']) ? CarbonImmutable::createFromFormat('!Y-m-d', $datos['desde']) : $hoy->subDays(14);
        $hasta = isset($datos['hasta']) ? CarbonImmutable::createFromFormat('!Y-m-d', $datos['hasta']) : $desde->addDays(89);
        if ($desde->diffInDays($hasta) + 1 > ConsultarGanttSolicitud::DIAS_MAXIMOS) {
            throw ValidationException::withMessages(['hasta' => 'El rango puede abarcar como máximo '.ConsultarGanttSolicitud::DIAS_MAXIMOS.' días.']);
        }
        $proceso = isset($datos['proceso']) ? Proceso::query()->visiblePara($actor)->find($datos['proceso']) : null;
        if (isset($datos['proceso']) && ! $proceso) {
            throw ValidationException::withMessages(['proceso' => 'El proceso no está disponible para tu cuenta.']);
        }

        return view('planificacion.cartera', [
            ...$gantt->cartera($actor, $desde, $hasta, $proceso?->id),
            'procesos' => Proceso::query()->visiblePara($actor)->orderBy('nombre')->get(['id', 'codigo', 'nombre']),
            'filtros' => ['desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d'), 'proceso' => $proceso?->id],
            'hoy' => $hoy,
        ]);
    }

    public function orden(Request $request, Operacion $operacion, CronogramaGantt $gantt): View
    {
        Gate::authorize('view', $operacion);
        $operacion->load(['supervisor:id,name', 'proceso:id,codigo,nombre']);

        return view('planificacion.orden', [
            'operacion' => $operacion,
            ...$gantt->orden($operacion, $request->user()),
            'hoy' => CarbonImmutable::createFromFormat('!Y-m-d', Operacion::hoy()),
        ]);
    }

    public function proyecto(Request $request, Proyecto $proyecto, CronogramaGantt $gantt): View
    {
        Gate::authorize('view', $proyecto);
        $proyecto->load(['operacion:id,codigo,nombre,estado,fecha_inicio,fecha_limite', 'coordinador:id,name']);

        return view('planificacion.proyecto', [
            'proyecto' => $proyecto,
            ...$gantt->proyecto($proyecto),
            'hoy' => CarbonImmutable::createFromFormat('!Y-m-d', Operacion::hoy()),
        ]);
    }
}
