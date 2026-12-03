<?php

namespace App\Http\Controllers\Procesos;

use App\Actions\Procesos\CambiarEstado;
use App\Actions\Procesos\GuardarFicha;
use App\Http\Controllers\Controller;
use App\Http\Requests\Procesos\GuardarProcesoSolicitud;
use App\Http\Requests\Procesos\ListarProcesosSolicitud;
use App\Models\Area;
use App\Models\Proceso;
use App\Queries\Procesos\ListadoProcesos;
use App\Queries\Procesos\OpcionesFicha;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ProcesoController extends Controller
{
    public function index(ListarProcesosSolicitud $request, ListadoProcesos $listado): View
    {
        $filtros = $request->validated();
        $consulta = Proceso::query()->visiblePara($request->user())->with(['area:id,codigo,nombre,activo', 'responsable:id,name,activo',
            'subareas' => fn ($q) => $q->orderBy('nombre')->select(['id', 'proceso_id', 'codigo', 'nombre', 'activo'])])
            ->withCount('subareas');
        if ($area = $filtros['area_id'] ?? null) {
            $consulta->where('area_id', $area);
        }

        return view('procesos.index', [
            'procesos' => $listado->filtrar($consulta, $filtros)->paginate(15)->withQueryString(),
            'contadores' => $listado->contadores($request->user()), 'filtros' => $filtros,
            'areas' => Area::query()->whereHas('procesos', fn ($q) => $q->visiblePara($request->user()))->orderBy('nombre')->get(['id', 'nombre']),
        ]);
    }

    public function create(Request $request, OpcionesFicha $opciones): View
    {
        Gate::authorize('create', Proceso::class);

        return view('procesos.formulario', ['ficha' => (new Proceso)->forceFill(['activo' => true]), 'padre' => null,
            ...$opciones->consultar($request->user())]);
    }

    public function store(GuardarProcesoSolicitud $request, GuardarFicha $guardar): RedirectResponse
    {
        $proceso = $guardar->proceso($request->user(), $request->validated());

        return redirect()->route('procesos.show', $proceso)->with('status', 'Proceso registrado. Puedes añadir subáreas o conservarlo sin ellas.');
    }

    public function show(ListarProcesosSolicitud $request, Proceso $proceso, ListadoProcesos $listado): View
    {
        Gate::authorize('view', $proceso);
        $proceso->load(['area:id,codigo,nombre,activo', 'responsable:id,name,activo']);

        return view('procesos.show', [
            'proceso' => $proceso, 'filtros' => $request->validated(),
            'subareas' => $listado->filtrar($proceso->subareas()->getQuery()->with('responsable:id,name,activo'), $request->validated())
                ->paginate(15)->withQueryString(),
            'historial' => $request->user()->can('verHistorial', $proceso) ? $listado->historial($proceso) : null,
        ]);
    }

    public function edit(Request $request, Proceso $proceso, OpcionesFicha $opciones): View
    {
        Gate::authorize('update', $proceso);

        return view('procesos.formulario', ['ficha' => $proceso, 'padre' => null, ...$opciones->consultar($request->user(), $proceso)]);
    }

    public function update(GuardarProcesoSolicitud $request, Proceso $proceso, GuardarFicha $guardar): RedirectResponse
    {
        $guardar->proceso($request->user(), $request->validated(), $proceso);

        return redirect()->route('procesos.show', $proceso)->with('status', 'Proceso actualizado.');
    }

    public function activar(Request $request, Proceso $proceso, CambiarEstado $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $proceso, true, is_string($request->input('motivo')) ? $request->input('motivo') : null);

        return back()->with('status', 'Proceso activado. Se conservan los estados propios de sus subáreas.');
    }

    public function desactivar(Request $request, Proceso $proceso, CambiarEstado $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $proceso, false, is_string($request->input('motivo')) ? $request->input('motivo') : null);

        return back()->with('status', 'Proceso desactivado. Se conservan sus subáreas, accesos e historial.');
    }
}
