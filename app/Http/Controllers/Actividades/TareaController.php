<?php

namespace App\Http\Controllers\Actividades;

use App\Actions\Actividades\GestionarTarea;
use App\Http\Controllers\Controller;
use App\Http\Requests\Actividades\CancelarTareaSolicitud;
use App\Http\Requests\Actividades\GuardarTareaSolicitud;
use App\Models\Actividad;
use App\Models\Tarea;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Tareas de una actividad. Las rutas usan enlaces con alcance: una tarea de otra actividad
 * responde 404 aunque se conozca su ID.
 */
class TareaController extends Controller
{
    public function store(GuardarTareaSolicitud $request, Actividad $actividad, GestionarTarea $tareas): RedirectResponse
    {
        $tarea = $this->enBolsa(fn () => $tareas->crear($request->user(), $actividad, $request->datos()));

        return $this->volver($actividad, "Tarea «{$tarea->titulo}» agregada.");
    }

    public function update(GuardarTareaSolicitud $request, Actividad $actividad, Tarea $tarea, GestionarTarea $tareas): RedirectResponse
    {
        $this->enBolsa(fn () => $tareas->actualizar($request->user(), $tarea, $request->datos()));

        return $this->volver($actividad, 'Tarea actualizada.');
    }

    public function completar(Request $request, Actividad $actividad, Tarea $tarea, GestionarTarea $tareas): RedirectResponse
    {
        Gate::authorize('completarTareas', $actividad);
        $this->enBolsa(fn () => $tareas->completar($request->user(), $tarea));

        return $this->volver($actividad, "Tarea «{$tarea->titulo}» completada.");
    }

    public function cancelar(CancelarTareaSolicitud $request, Actividad $actividad, Tarea $tarea, GestionarTarea $tareas): RedirectResponse
    {
        $this->enBolsa(fn () => $tareas->cancelar($request->user(), $tarea, $request->motivo()));

        return $this->volver($actividad, "Tarea «{$tarea->titulo}» cancelada.");
    }

    /** Los errores de negocio se muestran junto a la lista de tareas, no en otros formularios. */
    private function enBolsa(Closure $accion): mixed
    {
        try {
            return $accion();
        } catch (ValidationException $error) {
            throw $error->errorBag('tarea');
        }
    }

    private function volver(Actividad $actividad, string $mensaje): RedirectResponse
    {
        return redirect()->to(route('actividades.show', $actividad).'#tareas')->with('status', $mensaje);
    }
}
