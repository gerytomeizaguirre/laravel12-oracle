<?php

namespace App\Http\Controllers\Catalogo;

use App\Actions\Catalogo\CambiarEstadoPlantilla;
use App\Actions\Catalogo\GuardarPlantilla;
use App\Enums\Periodicidad;
use App\Http\Controllers\Controller;
use App\Http\Requests\Catalogo\GuardarPlantillaSolicitud;
use App\Http\Requests\Catalogo\ListarCatalogoSolicitud;
use App\Models\CatalogoActividad;
use App\Models\VersionCatalogoActividad;
use App\Queries\Catalogo\ListadoCatalogo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class CatalogoActividadController extends Controller
{
    public function index(ListarCatalogoSolicitud $request, ListadoCatalogo $listado): View
    {
        $filtros = $request->validated();

        return view('catalogo.index', [
            'plantillas' => $listado->consulta($request->user(), $filtros)->paginate(15)->withQueryString(),
            'contadores' => $listado->contadores($request->user()),
            'filtros' => $filtros,
            ...$listado->opcionesFiltro($request->user()),
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', CatalogoActividad::class);
        $version = (new VersionCatalogoActividad)->forceFill(['periodicidad' => Periodicidad::BajoDemanda, 'evidencia_requerida' => false]);
        $version->setRelation('criterios', collect());

        return view('catalogo.formulario', ['plantilla' => new CatalogoActividad, 'version' => $version]);
    }

    public function store(GuardarPlantillaSolicitud $request, GuardarPlantilla $guardar): RedirectResponse
    {
        $version = $guardar->ejecutar($request->user(), $request->validated());

        return redirect()->route('catalogo.show', $version->catalogo_actividad_id)
            ->with('status', 'Plantilla registrada (versión 1). Configura dónde aplica en «Aplicabilidad».');
    }

    public function show(Request $request, CatalogoActividad $plantilla, ListadoCatalogo $listado): View
    {
        Gate::authorize('view', $plantilla);
        $plantilla->load(['versionActual.criterios', 'versionActual.autor:id,name']);
        $administra = $request->user()->can('update', $plantilla);

        return view('catalogo.show', [
            'plantilla' => $plantilla,
            'version' => $plantilla->versionActual,
            'versiones' => $plantilla->versiones()->with('autor:id,name')->get(['id', 'catalogo_actividad_id', 'numero', 'nombre', 'periodicidad',
                'tiempo_unidad', 'tiempo_intervalo', 'uso_unidad', 'uso_intervalo', 'combinacion', 'creado_por_id', 'created_at']),
            'aplicaciones' => $listado->aplicaciones($request->user(), $plantilla),
            'historial' => $request->user()->can('verHistorial', $plantilla) ? $listado->historial($plantilla) : null,
            ...($administra ? $listado->opcionesAplicacion() : []),
        ]);
    }

    public function version(CatalogoActividad $plantilla, int $numero): View
    {
        Gate::authorize('view', $plantilla);
        $version = $plantilla->versiones()->where('numero', $numero)->with(['criterios', 'autor:id,name'])->firstOrFail();

        return view('catalogo.version', ['plantilla' => $plantilla->load('versionActual'), 'version' => $version]);
    }

    public function edit(CatalogoActividad $plantilla): View|RedirectResponse
    {
        Gate::authorize('update', $plantilla);
        if (! $plantilla->activo) {
            return redirect()->route('catalogo.show', $plantilla)->withErrors(['estado' => GuardarPlantilla::INACTIVA]);
        }
        $plantilla->load('versionActual.criterios');

        return view('catalogo.formulario', ['plantilla' => $plantilla, 'version' => $plantilla->versionActual]);
    }

    public function update(GuardarPlantillaSolicitud $request, CatalogoActividad $plantilla, GuardarPlantilla $guardar): RedirectResponse
    {
        $version = $guardar->ejecutar($request->user(), $request->validated(), $plantilla);

        return redirect()->route('catalogo.show', $plantilla)->with('status', $version
            ? "Se publicó la versión {$version->numero}. Las versiones anteriores se conservan sin cambios."
            : 'No había cambios: se conserva la versión vigente.');
    }

    public function activar(Request $request, CatalogoActividad $plantilla, CambiarEstadoPlantilla $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $plantilla, true);

        return redirect()->route('catalogo.show', $plantilla)->with('status', 'Plantilla activada.');
    }

    public function desactivar(Request $request, CatalogoActividad $plantilla, CambiarEstadoPlantilla $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $plantilla, false);

        return redirect()->route('catalogo.show', $plantilla)
            ->with('status', 'Plantilla desactivada. Se conservan sus versiones y reglas; no se ofrecerá para nuevas asignaciones.');
    }
}
