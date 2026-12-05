<?php

namespace App\Http\Controllers\Inspecciones;

use App\Actions\Inspecciones\GestionPlantillasInspeccion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inspecciones\GuardarPlantillaInspeccionSolicitud;
use App\Models\PlantillaInspeccion;
use App\Models\TipoActivo;
use App\Models\VersionPlantillaInspeccion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Fase 5 (mejora 2): catálogo de plantillas de inspección con versiones inmutables. */
class PlantillaInspeccionController extends Controller
{
    public const FILAS_VACIAS = 3;

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', PlantillaInspeccion::class);
        $administra = $request->user()->can('create', PlantillaInspeccion::class);
        $plantillas = PlantillaInspeccion::query()->with('tipoActivo:id,codigo,nombre')
            ->when(! $administra, fn ($q) => $q->where('activa', true))
            ->orderBy('codigo')->paginate(20);
        $nombres = VersionPlantillaInspeccion::query()
            ->whereIn('plantilla_inspeccion_id', $plantillas->getCollection()->modelKeys())
            ->get(['plantilla_inspeccion_id', 'numero', 'nombre'])
            ->keyBy(fn ($v) => $v->plantilla_inspeccion_id.':'.$v->numero);

        return view('inspecciones.plantillas.index', compact('plantillas', 'nombres', 'administra'));
    }

    public function create(): View
    {
        Gate::authorize('create', PlantillaInspeccion::class);

        return view('inspecciones.plantillas.form', [
            'plantilla' => null, 'version' => null, 'preguntas' => [],
            'tipos' => TipoActivo::query()->where('activo', true)->orderBy('nombre')->get(['id', 'codigo', 'nombre']),
            'vacias' => $this->filasVacias(request()),
        ]);
    }

    public function store(GuardarPlantillaInspeccionSolicitud $request, GestionPlantillasInspeccion $gestion): RedirectResponse
    {
        $plantilla = $gestion->crear($request->user(), $request->validated());

        return redirect()->route('plantillas-inspeccion.show', $plantilla)->with('status', 'Plantilla creada con su versión 1.');
    }

    public function show(Request $request, PlantillaInspeccion $plantilla): View
    {
        Gate::authorize('view', $plantilla);
        $plantilla->load(['tipoActivo:id,codigo,nombre', 'creadoPor:id,name']);
        $versiones = $plantilla->versiones()->with('publicadaPor:id,name')->get(['id', 'plantilla_inspeccion_id', 'numero', 'version_base', 'nombre', 'publicada_por_id', 'created_at']);
        $numero = (int) $request->query('version', $plantilla->version_actual);
        $version = $plantilla->versiones()->getQuery()->reorder()->where('numero', $numero)->with('preguntas')->first() ?? $plantilla->versionVigente()->load('preguntas');

        return view('inspecciones.plantillas.show', compact('plantilla', 'versiones', 'version'));
    }

    public function edit(Request $request, PlantillaInspeccion $plantilla): View
    {
        Gate::authorize('update', $plantilla);
        $version = $plantilla->versionVigente()->load('preguntas');

        return view('inspecciones.plantillas.form', [
            'plantilla' => $plantilla, 'version' => $version, 'tipos' => collect(), 'vacias' => $this->filasVacias($request),
            'preguntas' => $version->preguntas->map(fn ($p) => [
                'seccion' => $p->seccion, 'enunciado' => $p->enunciado, 'tipo' => $p->tipo->value,
                'valor_esperado' => $p->valor_esperado === null ? '' : ($p->valor_esperado ? 'si' : 'no'),
                'unidad' => $p->unidad, 'minimo' => $p->minimo === null ? '' : rtrim(rtrim($p->minimo, '0'), '.'),
                'maximo' => $p->maximo === null ? '' : rtrim(rtrim($p->maximo, '0'), '.'),
                'obligatoria' => $p->obligatoria, 'requiere_foto' => $p->requiere_foto,
            ])->all(),
        ]);
    }

    public function update(GuardarPlantillaInspeccionSolicitud $request, PlantillaInspeccion $plantilla, GestionPlantillasInspeccion $gestion): RedirectResponse
    {
        $version = $gestion->publicarVersion($request->user(), $plantilla, $request->validated());

        return redirect()->route('plantillas-inspeccion.show', $plantilla)
            ->with('status', "Versión {$version->numero} publicada. Las inspecciones anteriores conservan la versión con la que se registraron.");
    }

    /** Permiso de trabajo (D-36): marca o quita la plantilla como lista obligatoria antes de iniciar mantenimientos. */
    public function permisoTrabajo(Request $request, PlantillaInspeccion $plantilla, GestionPlantillasInspeccion $gestion): RedirectResponse
    {
        $permiso = $request->boolean('permiso_trabajo');
        $gestion->cambiarPermisoTrabajo($request->user(), $plantilla, $permiso);

        return back()->with('status', $permiso ? 'La plantilla es ahora el permiso de trabajo de su tipo de activo: se exigirá antes de iniciar sus mantenimientos.'
            : 'La plantilla dejó de ser permiso de trabajo.');
    }

    public function estado(Request $request, PlantillaInspeccion $plantilla, GestionPlantillasInspeccion $gestion): RedirectResponse
    {
        $datos = $request->validate(['activa' => ['required', 'boolean']]);
        $gestion->cambiarEstado($request->user(), $plantilla, (bool) $datos['activa']);

        return redirect()->route('plantillas-inspeccion.show', $plantilla)
            ->with('status', $datos['activa'] ? 'Plantilla activada.' : 'Plantilla desactivada: no se ofrecerá para nuevas inspecciones. Su historial se conserva.');
    }

    private function filasVacias(Request $request): int
    {
        return min(GuardarPlantillaInspeccionSolicitud::MAX_PREGUNTAS, max(self::FILAS_VACIAS, (int) $request->query('filas', self::FILAS_VACIAS)));
    }
}
