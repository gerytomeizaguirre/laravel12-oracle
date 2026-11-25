<?php

namespace App\Http\Controllers\Activos;

use App\Actions\Activos\CambiarHabilitacion;
use App\Actions\Activos\GuardarActivo;
use App\Enums\EstadoTecnico;
use App\Http\Controllers\Controller;
use App\Http\Requests\Activos\GuardarActivoSolicitud;
use App\Http\Requests\Activos\ListarActivosSolicitud;
use App\Models\Activo;
use App\Queries\Activos\ListadoActivos;
use App\Queries\Activos\OpcionesActivo;
use App\Queries\Mantenimiento\HistorialTecnicoActivo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ActivoController extends Controller
{
    public function index(ListarActivosSolicitud $request, ListadoActivos $listado): View
    {
        $filtros = $request->validated();

        return view('activos.index', [
            'activos' => $listado->consulta($request->user(), $filtros)->paginate(15)->withQueryString(),
            'contadores' => $listado->contadores($request->user()),
            'filtros' => $filtros,
            ...$listado->opcionesFiltro($request->user()),
        ]);
    }

    public function create(Request $request, OpcionesActivo $opciones): View
    {
        Gate::authorize('create', Activo::class);

        return view('activos.formulario', [
            'activo' => (new Activo)->forceFill(['activo' => true, 'estado_tecnico' => EstadoTecnico::Operativo]),
            ...$opciones->consultar($request->user()),
        ]);
    }

    public function store(GuardarActivoSolicitud $request, GuardarActivo $guardar): RedirectResponse
    {
        $activo = $guardar->ejecutar($request->user(), $request->validated());

        return redirect()->route('activos.show', $activo)->with('status', 'Activo registrado.');
    }

    public function show(Request $request, Activo $activo, ListadoActivos $listado, HistorialTecnicoActivo $tecnico): View
    {
        Gate::authorize('view', $activo);
        $activo->load(['tipo:id,codigo,nombre,activo', 'proceso:id,codigo,nombre,activo', 'subarea:id,proceso_id,codigo,nombre,activo',
            'responsable:id,name,activo']);

        return view('activos.show', [
            'activo' => $activo,
            // M6.3: historial técnico con las órdenes, evidencias y planes que la cuenta puede consultar.
            'tecnico' => $tecnico->consultar($activo, $request->user()),
            'historial' => $request->user()->can('verHistorial', $activo) ? $listado->historial($activo) : null,
        ]);
    }

    public function edit(Request $request, Activo $activo, OpcionesActivo $opciones): View
    {
        Gate::authorize('update', $activo);

        return view('activos.formulario', ['activo' => $activo, ...$opciones->consultar($request->user(), $activo)]);
    }

    public function update(GuardarActivoSolicitud $request, Activo $activo, GuardarActivo $guardar): RedirectResponse
    {
        $guardar->ejecutar($request->user(), $request->validated(), $activo);

        return redirect()->route('activos.show', $activo)->with('status', 'Ficha del activo actualizada.');
    }

    public function activar(Request $request, Activo $activo, CambiarHabilitacion $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $activo, true);

        return back()->with('status', 'Activo habilitado de nuevo en el catálogo.');
    }

    public function desactivar(Request $request, Activo $activo, CambiarHabilitacion $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $activo, false);

        return back()->with('status', 'Activo desactivado. Se conservan su ficha, relaciones e historial.');
    }
}
