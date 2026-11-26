<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\GestionCronograma;
use App\Enums\TipoEjecucion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Proyectos\GuardarEntregableSolicitud;
use App\Models\EntregableProyecto;
use App\Models\HitoProyecto;
use App\Models\Proyecto;
use App\Queries\Proyectos\OpcionesEjecutores;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** M8.3: alta, edición y retiro de entregables. La conformidad (aceptar, rechazar, devolver) es de M8.4. */
class EntregableController extends Controller
{
    public function create(Proyecto $proyecto, HitoProyecto $hito, OpcionesEjecutores $opciones): View
    {
        Gate::authorize('planificar', $proyecto);
        abort_unless($hito->vigente(), 404);

        return $this->formulario($proyecto, $hito, null, $opciones, (string) Str::uuid());
    }

    public function store(GuardarEntregableSolicitud $request, Proyecto $proyecto, HitoProyecto $hito, GestionCronograma $gestion): RedirectResponse
    {
        Gate::authorize('planificar', $proyecto);
        $entregable = $gestion->crearEntregable($request->user(), $hito, $request->datos());

        return redirect()->route('proyectos.hitos.show', [$proyecto, $hito])->with('status', $entregable->wasRecentlyCreated
            ? "Entregable {$entregable->codigo} registrado. Asígnale su ejecutor."
            : "El entregable {$entregable->codigo} ya se había registrado con este formulario; no se creó un duplicado.");
    }

    public function edit(Proyecto $proyecto, EntregableProyecto $entregable, OpcionesEjecutores $opciones): View
    {
        Gate::authorize('planificar', $proyecto);
        abort_unless($entregable->vigente(), 404);

        return $this->formulario($proyecto, $entregable->hito, $entregable, $opciones, null);
    }

    public function update(GuardarEntregableSolicitud $request, Proyecto $proyecto, EntregableProyecto $entregable, GestionCronograma $gestion): RedirectResponse
    {
        Gate::authorize('planificar', $proyecto);
        $anterior = $entregable->version;
        $entregable = $gestion->actualizarEntregable($request->user(), $entregable, $request->datos());

        return redirect()->route('proyectos.hitos.show', [$proyecto, $entregable->hito_id])->with('status', $entregable->version === $anterior
            ? 'No había cambios que guardar.' : "Entregable {$entregable->codigo} actualizado: versión {$entregable->version}.");
    }

    public function retirar(Request $request, Proyecto $proyecto, EntregableProyecto $entregable, GestionCronograma $gestion): RedirectResponse
    {
        Gate::authorize('planificar', $proyecto);
        $datos = $request->validate(['version' => ['required', 'integer', 'min:1'], 'motivo' => ['required', 'string', 'min:5', 'max:1000']],
            ['motivo.required' => 'Indica el motivo del retiro.', 'motivo.min' => 'El motivo debe tener al menos 5 caracteres.']);
        $gestion->retirarEntregable($request->user(), $entregable, (int) $datos['version'], $datos['motivo']);

        return redirect()->route('proyectos.hitos.show', [$proyecto, $entregable->hito_id])
            ->with('status', "Entregable {$entregable->codigo} retirado; su historial se conserva.");
    }

    private function formulario(Proyecto $proyecto, HitoProyecto $hito, ?EntregableProyecto $entregable, OpcionesEjecutores $opciones, ?string $token): View
    {
        return view('proyectos.entregables.formulario', [
            'proyecto' => $proyecto->load('operacion'), 'hito' => $hito, 'entregable' => $entregable, 'tokenEnvio' => $token,
            'tipos' => TipoEjecucion::paraModalidad($proyecto->modalidad), 'actividades' => $opciones->actividades($proyecto),
        ]);
    }
}
