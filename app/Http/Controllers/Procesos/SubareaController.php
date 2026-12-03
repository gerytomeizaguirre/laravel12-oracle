<?php

namespace App\Http\Controllers\Procesos;

use App\Actions\Procesos\CambiarEstado;
use App\Actions\Procesos\GuardarFicha;
use App\Http\Controllers\Controller;
use App\Http\Requests\Procesos\GuardarSubareaSolicitud;
use App\Models\InfraestructuraCritica;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Queries\Procesos\ListadoProcesos;
use App\Queries\Procesos\OpcionesFicha;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class SubareaController extends Controller
{
    public function create(Request $request, Proceso $proceso, OpcionesFicha $opciones): View
    {
        Gate::authorize('update', $proceso);
        abort_unless($proceso->activo, 403, 'Activa el proceso antes de crear subáreas.');

        return view('procesos.formulario', ['ficha' => (new Subarea)->forceFill(['activo' => true]), 'padre' => $proceso,
            ...$opciones->consultar($request->user())]);
    }

    public function store(GuardarSubareaSolicitud $request, Proceso $proceso, GuardarFicha $guardar): RedirectResponse
    {
        $subarea = $guardar->subarea($request->user(), $proceso, $request->validated());

        return redirect()->route('procesos.subareas.show', [$proceso, $subarea])->with('status', 'Subárea registrada.');
    }

    public function show(Request $request, Proceso $proceso, Subarea $subarea, ListadoProcesos $listado): View
    {
        Gate::authorize('view', $subarea);

        return view('procesos.subarea', [
            'proceso' => $proceso, 'subarea' => $subarea->load('responsable:id,name,activo'),
            'historial' => $request->user()->can('verHistorial', $proceso) ? $listado->historial($subarea) : null,
            'infraestructuras' => InfraestructuraCritica::query()->visiblePara($request->user())->where('subarea_id', $subarea->id)
                ->withCount(['activos' => fn ($q) => $q->visiblePara($request->user())])->orderBy('nombre')->get(),
        ]);
    }

    public function edit(Request $request, Proceso $proceso, Subarea $subarea, OpcionesFicha $opciones): View
    {
        Gate::authorize('update', $subarea);

        return view('procesos.formulario', ['ficha' => $subarea, 'padre' => $proceso, ...$opciones->consultar($request->user(), $subarea)]);
    }

    public function update(GuardarSubareaSolicitud $request, Proceso $proceso, Subarea $subarea, GuardarFicha $guardar): RedirectResponse
    {
        $guardar->subarea($request->user(), $proceso, $request->validated(), $subarea);

        return redirect()->route('procesos.subareas.show', [$proceso, $subarea])->with('status', 'Subárea actualizada.');
    }

    public function activar(Request $request, Proceso $proceso, Subarea $subarea, CambiarEstado $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $subarea, true, is_string($request->input('motivo')) ? $request->input('motivo') : null);

        return back()->with('status', 'Subárea activada.');
    }

    public function desactivar(Request $request, Proceso $proceso, Subarea $subarea, CambiarEstado $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $subarea, false, is_string($request->input('motivo')) ? $request->input('motivo') : null);

        return back()->with('status', 'Subárea desactivada. Su historial se conserva.');
    }
}
