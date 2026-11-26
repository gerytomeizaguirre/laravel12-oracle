<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\GestionAsignaciones;
use App\Http\Controllers\Controller;
use App\Http\Requests\Proyectos\AsignarEjecutorSolicitud;
use App\Models\AsignacionEjecutor;
use App\Models\EntregableProyecto;
use App\Models\Proyecto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** M8.3: asignar y retirar ejecutores de un entregable. Las asignaciones no se editan: se retiran y se registra otra. */
class AsignacionEjecutorController extends Controller
{
    public function store(AsignarEjecutorSolicitud $request, Proyecto $proyecto, EntregableProyecto $entregable, GestionAsignaciones $gestion): RedirectResponse
    {
        Gate::authorize('planificar', $proyecto);
        $asignacion = $gestion->asignar($request->user(), $entregable, $request->datos());

        return redirect()->route('proyectos.hitos.show', [$proyecto, $entregable->hito_id])->with('status', $asignacion->wasRecentlyCreated
            ? "Ejecutor asignado al entregable {$entregable->codigo}."
            : 'Esta asignación ya se había registrado con este formulario; no se creó un duplicado.');
    }

    public function retirar(Request $request, Proyecto $proyecto, AsignacionEjecutor $asignacion, GestionAsignaciones $gestion): RedirectResponse
    {
        Gate::authorize('planificar', $proyecto);
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:1000']],
            ['motivo.required' => 'Indica el motivo del retiro.', 'motivo.min' => 'El motivo debe tener al menos 5 caracteres.']);
        $gestion->retirar($request->user(), $asignacion, $datos['motivo']);

        return redirect()->route('proyectos.hitos.show', [$proyecto, $asignacion->entregable->hito_id])
            ->with('status', 'Asignación retirada; queda en el historial.');
    }
}
