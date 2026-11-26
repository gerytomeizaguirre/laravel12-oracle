<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\GestionCronograma;
use App\Enums\TipoEjecucion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Proyectos\GuardarHitoSolicitud;
use App\Models\HistorialCronograma;
use App\Models\HitoProyecto;
use App\Models\Proyecto;
use App\Queries\Proyectos\OpcionesEjecutores;
use App\Queries\Proyectos\PreparacionModalidadProyecto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** M8.3 (UX-38/UX-41): ficha, alta, edición y retiro de hitos. Las rutas anidadas limitan el hito a su proyecto. */
class HitoController extends Controller
{
    public function create(Proyecto $proyecto): View
    {
        Gate::authorize('planificar', $proyecto);

        return view('proyectos.hitos.formulario', ['proyecto' => $proyecto->load('operacion'), 'hito' => null, 'tokenEnvio' => (string) Str::uuid()]);
    }

    public function store(GuardarHitoSolicitud $request, Proyecto $proyecto, GestionCronograma $gestion): RedirectResponse
    {
        Gate::authorize('planificar', $proyecto);
        $hito = $gestion->crearHito($request->user(), $proyecto, $request->datos());

        return redirect()->route('proyectos.hitos.show', [$proyecto, $hito])->with('status', $hito->wasRecentlyCreated
            ? "Hito {$hito->codigo} registrado. Añade sus entregables."
            : "El hito {$hito->codigo} ya se había registrado con este formulario; no se creó un duplicado.");
    }

    public function show(Request $request, Proyecto $proyecto, HitoProyecto $hito, OpcionesEjecutores $opciones, PreparacionModalidadProyecto $preparacion): View
    {
        $proyecto->load('operacion');
        Gate::authorize('view', $proyecto);
        $actor = $request->user();
        $hito->load(['entregables' => fn ($q) => $q->orderBy('secuencia'), 'entregables.actividad.responsable',
            'entregables.asignaciones' => fn ($q) => $q->orderByDesc('activa')->orderBy('id'),
            'entregables.asignaciones.usuario', 'entregables.asignaciones.proveedor:id,razon_social,activo',
            'entregables.asignaciones.contrato.proveedores', 'creadoPor:id,name']);
        // La aptitud del ejecutor necesita la fila completa del usuario (estado, rol, área); no se recortan columnas.
        $hito->entregables->each->setRelation('hito', $hito);
        $planifica = $actor->can('planificar', $proyecto);
        $verHistorial = $actor->can('verHistorial', $proyecto);

        return view('proyectos.hitos.show', [
            'proyecto' => $proyecto, 'hito' => $hito, 'planifica' => $planifica,
            'internos' => $planifica ? $opciones->internos($proyecto) : collect(),
            'externos' => $planifica && $proyecto->modalidad->requiereEjecutoresExternos() ? $opciones->externos($proyecto) : collect(),
            'tipos' => TipoEjecucion::paraModalidad($proyecto->modalidad),
            'preparacion' => $preparacion->requisitos($proyecto),
            'cubiertos' => $hito->entregables->mapWithKeys(fn ($e) => [$e->id => $e->vigente() && $preparacion->cubierto($e, $proyecto->operacion)]),
            'historial' => $verHistorial ? HistorialCronograma::query()->where('proyecto_id', $proyecto->id)
                ->where(fn ($q) => $q->where(fn ($h) => $h->where('entidad', 'hito')->where('entidad_id', $hito->id))
                    ->orWhere(fn ($e) => $e->where('entidad', 'entregable')->whereIn('entidad_id', $hito->entregables->modelKeys()))
                    ->orWhere(fn ($a) => $a->where('entidad', 'asignacion_ejecutor')
                        ->whereIn('entidad_id', $hito->entregables->flatMap->asignaciones->pluck('id')->all())))
                ->with('registradaPor:id,name')->orderByDesc('id')->limit(100)->get() : null,
        ]);
    }

    public function edit(Proyecto $proyecto, HitoProyecto $hito): View
    {
        Gate::authorize('planificar', $proyecto);
        abort_unless($hito->vigente(), 404);

        return view('proyectos.hitos.formulario', ['proyecto' => $proyecto->load('operacion'), 'hito' => $hito, 'tokenEnvio' => null]);
    }

    public function update(GuardarHitoSolicitud $request, Proyecto $proyecto, HitoProyecto $hito, GestionCronograma $gestion): RedirectResponse
    {
        Gate::authorize('planificar', $proyecto);
        $anterior = $hito->version;
        $hito = $gestion->actualizarHito($request->user(), $hito, $request->datos());

        return redirect()->route('proyectos.hitos.show', [$proyecto, $hito])->with('status', $hito->version === $anterior
            ? 'No había cambios que guardar.' : "Hito {$hito->codigo} actualizado: versión {$hito->version}.");
    }

    public function retirar(Request $request, Proyecto $proyecto, HitoProyecto $hito, GestionCronograma $gestion): RedirectResponse
    {
        Gate::authorize('planificar', $proyecto);
        $datos = $request->validate(['version' => ['required', 'integer', 'min:1'], 'motivo' => ['required', 'string', 'min:5', 'max:1000']],
            ['motivo.required' => 'Indica el motivo del retiro.', 'motivo.min' => 'El motivo debe tener al menos 5 caracteres.']);
        $gestion->retirarHito($request->user(), $hito, (int) $datos['version'], $datos['motivo']);

        return redirect()->route('proyectos.show', $proyecto)->with('status', "Hito {$hito->codigo} retirado; su historial se conserva.");
    }
}
