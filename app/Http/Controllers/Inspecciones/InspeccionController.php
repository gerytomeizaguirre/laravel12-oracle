<?php

namespace App\Http\Controllers\Inspecciones;

use App\Actions\Inspecciones\RegistrarInspeccion;
use App\Enums\ResultadoInspeccion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inspecciones\RegistrarInspeccionSolicitud;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\FotoInspeccion;
use App\Models\Inspeccion;
use App\Models\Mantenimiento;
use App\Models\PlantillaInspeccion;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\VersionPlantillaInspeccion;
use App\Support\ArchivosPrivados;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Fase 5 (mejora 2): registro, consulta y fotos privadas de inspecciones. */
class InspeccionController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Inspeccion::class);
        $actor = $request->user();
        $filtros = $request->validate([
            'proceso' => ['nullable', 'integer', 'min:1'],
            'activo' => ['nullable', 'integer', 'min:1'],
            'resultado' => ['nullable', Rule::enum(ResultadoInspeccion::class)],
        ]);
        $inspecciones = Inspeccion::query()->visiblePara($actor)
            ->when($filtros['proceso'] ?? null, fn ($q, $id) => $q->where('proceso_id', $id))
            ->when($filtros['activo'] ?? null, fn ($q, $id) => $q->where('activo_id', $id))
            ->when($filtros['resultado'] ?? null, fn ($q, $r) => $q->where('resultado', $r))
            ->with(['version:id,plantilla_inspeccion_id,numero,nombre', 'plantilla:id,codigo', 'proceso:id,codigo,nombre',
                'activo:id,codigo,nombre', 'inspector:id,name'])
            ->withCount('hallazgos')
            ->orderByDesc('firmada_at')->orderByDesc('id')->paginate(20)->withQueryString();

        return view('inspecciones.index', [
            'inspecciones' => $inspecciones,
            'procesos' => Proceso::query()->visiblePara($actor)->orderBy('nombre')->get(['id', 'codigo', 'nombre']),
            'filtros' => $filtros,
            'activoFiltrado' => isset($filtros['activo']) ? Activo::query()->visiblePara($actor)->find($filtros['activo'], ['id', 'codigo', 'nombre']) : null,
        ]);
    }

    /**
     * Formulario en dos pasos sin JavaScript: proceso (o activo/actividad de origen) y plantilla; después, contexto y
     * preguntas de la versión vigente. Los IDs ajenos de la URL se descartan y reinician las selecciones dependientes.
     */
    public function create(Request $request): View
    {
        Gate::authorize('create', Inspeccion::class);
        $actor = $request->user();
        $entero = fn (string $clave) => filter_var($request->query($clave), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        $actividad = ($id = $entero('actividad')) ? Actividad::query()->visiblePara($actor)->with('operacion:id,codigo,nombre,proceso_id')->find($id) : null;
        $activo = ($id = $entero('activo')) ? Activo::query()->visiblePara($actor)->find($id) : null;
        $procesoId = $entero('proceso') ?? $activo?->proceso_id ?? $actividad?->operacion?->proceso_id;
        $procesos = Proceso::query()->seleccionablesPara($actor)->orderBy('nombre')->get(['id', 'codigo', 'nombre']);
        $proceso = $procesos->firstWhere('id', $procesoId);
        if (! $proceso || ($activo && $activo->proceso_id !== $proceso->id)) {
            $activo = null;
        }
        if (! $proceso || ($actividad && (int) $actividad->operacion?->proceso_id !== $proceso->id)) {
            $actividad = null;
        }
        $plantillas = PlantillaInspeccion::query()->disponiblesPara($activo)->orderBy('codigo')->get();
        $nombres = VersionPlantillaInspeccion::query()->whereIn('plantilla_inspeccion_id', $plantillas->modelKeys())
            ->get(['plantilla_inspeccion_id', 'numero', 'nombre'])->keyBy(fn ($v) => $v->plantilla_inspeccion_id.':'.$v->numero);
        $plantilla = $proceso ? $plantillas->firstWhere('id', $entero('plantilla')) : null;
        // Permiso de trabajo (D-36): mantenimiento abierto del mismo activo que la cuenta puede ejecutar.
        $mantenimiento = ($id = $entero('mantenimiento')) && $activo ? Mantenimiento::query()->where('activo_id', $activo->id)->find($id) : null;
        if ($mantenimiento && ($mantenimiento->estado->cerrado() || ! $actor->can('ejecutar', $mantenimiento))) {
            $mantenimiento = null;
        }

        return view('inspecciones.create', [
            'procesos' => $procesos, 'proceso' => $proceso, 'plantillas' => $plantillas, 'nombres' => $nombres, 'plantilla' => $plantilla,
            'version' => $plantilla?->versionVigente()->load('preguntas'),
            'activo' => $activo, 'actividad' => $actividad, 'mantenimiento' => $mantenimiento,
            'subareas' => $proceso ? Subarea::query()->seleccionablesPara($actor, $proceso)->orderBy('nombre')->get(['id', 'codigo', 'nombre']) : collect(),
            'activos' => $proceso ? Activo::query()->seleccionablesPara($actor, $proceso)
                ->when($plantilla?->tipo_activo_id, fn ($q, $tipo) => $q->where('tipo_activo_id', $tipo))
                ->orderBy('codigo')->limit(500)->get(['activos.id', 'codigo', 'nombre', 'subarea_id', 'tipo_activo_id']) : collect(),
            'actividades' => $proceso ? Actividad::query()->visiblePara($actor)
                ->whereHas('operacion', fn ($q) => $q->where('proceso_id', $proceso->id)->noTerminales())
                ->with('operacion:id,codigo')->orderByDesc('actividades.id')->limit(200)->get(['actividades.id', 'actividades.codigo', 'actividades.nombre', 'actividades.operacion_id']) : collect(),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(RegistrarInspeccionSolicitud $request, RegistrarInspeccion $registrar): RedirectResponse
    {
        $inspeccion = $registrar->ejecutar($request->user(), $request->validated(), (array) $request->file('fotos', []));

        $mantenimientoId = DB::table('inspecciones_mantenimiento')->where('inspeccion_id', $inspeccion->id)->value('mantenimiento_id');
        if ($mantenimientoId !== null) {
            return redirect()->route('mantenimientos.show', $mantenimientoId)->with('status', "Permiso de trabajo {$inspeccion->codigo} registrado: ".$inspeccion->resultado->etiqueta().'.');
        }

        return redirect()->route('inspecciones.show', $inspeccion)->with('status', $inspeccion->wasRecentlyCreated
            ? "Inspección {$inspeccion->codigo} registrada y confirmada."
            : "La inspección {$inspeccion->codigo} ya estaba registrada; no se duplicó.");
    }

    public function show(Inspeccion $inspeccion): View
    {
        Gate::authorize('view', $inspeccion);
        $inspeccion->load(['version.preguntas', 'plantilla:id,codigo,version_actual', 'proceso:id,codigo,nombre', 'subarea:id,codigo,nombre',
            'activo:id,codigo,nombre', 'operacion:id,codigo,nombre', 'actividad:id,codigo,nombre', 'inspector:id,name',
            'respuestas.pregunta', 'respuestas.fotos', 'hallazgos.respuesta.pregunta', 'fotos.respuesta']);

        return view('inspecciones.show', [
            'inspeccion' => $inspeccion,
            'respuestas' => $inspeccion->respuestas->keyBy('pregunta_inspeccion_id'),
            'integra' => hash_equals($inspeccion->firma_hash, RegistrarInspeccion::huellaPersistida($inspeccion)),
            'verPlantilla' => request()->user()->can('view', $inspeccion->plantilla),
        ]);
    }

    public function foto(Inspeccion $inspeccion, FotoInspeccion $foto): StreamedResponse
    {
        Gate::authorize('view', $inspeccion);
        abort_unless((int) $foto->inspeccion_id === $inspeccion->id, 404);

        return ArchivosPrivados::descargar($foto->ruta, $foto->nombre_original, $foto->mime);
    }
}
