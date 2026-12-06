<?php

namespace App\Http\Controllers\Mantenimientos;

use App\Actions\Mantenimientos\GestionTareasTrabajo;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Requests\Mantenimientos\ActualizarTareaTrabajoSolicitud;
use App\Http\Requests\Mantenimientos\GuardarTareaTrabajoSolicitud;
use App\Models\EventoMantenimiento;
use App\Models\LoteMaterial;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\SolicitudMaterial;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Mantenimientos\OpcionesTareaTrabajo;
use App\Queries\Proyectos\EjecucionTareaProyecto;
use App\Support\ArchivosPrivados;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Tareas de mantenimientos y proyectos (nunca independientes). */
class TareaTrabajoController extends Controller
{
    public function __construct(private GestionTareasTrabajo $gestion, private OpcionesTareaTrabajo $opciones, private EjecucionTareaProyecto $ejecucion) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', TareaTrabajo::class);
        $actor = $request->user();
        $filtros = $request->validate([
            'estado' => ['nullable', Rule::enum(EstadoTareaTrabajo::class)],
            'alcance' => ['nullable', Rule::in(['mias', 'todas', 'atrasadas'])],
            'eliminadas' => ['nullable', 'boolean'],
            'avance' => ['nullable', 'integer', 'min:1'],
            'buscar' => ['nullable', 'string', 'max:100'],
            'pertenece_a' => ['nullable', Rule::in(['mantenimiento', 'proyecto'])],
            'responsable_id' => ['nullable', 'integer', 'min:1'],
        ]);
        // Administrador y Auditor nunca son responsables de tareas: su vista inicial es todo su alcance (visiblePara).
        $alcance = $filtros['alcance'] ?? (in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor], true) ? 'todas' : 'mias');
        $hoy = now(Operacion::ZONA)->toDateString();
        $tareas = TareaTrabajo::query()->visiblePara($actor)
            ->when($filtros['eliminadas'] ?? false, fn ($q) => $q->onlyTrashed())
            ->when($alcance === 'mias', fn ($q) => $q->asignadaA($actor->id))
            ->when($alcance === 'atrasadas', fn ($q) => $q->where('estado', '!=', EstadoTareaTrabajo::Completada->value)->whereDate('fecha_prevista', '<', $hoy))
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($filtros['buscar'] ?? null, fn ($q, $v) => $q->where('descripcion', 'like', '%'.$v.'%'))
            ->when(($filtros['pertenece_a'] ?? null) === 'mantenimiento', fn ($q) => $q->whereNotNull('mantenimiento_id'))
            ->when(($filtros['pertenece_a'] ?? null) === 'proyecto', fn ($q) => $q->whereNotNull('proyecto_id'))
            ->when($filtros['responsable_id'] ?? null, fn ($q, $v) => $q->where('responsable_id', $v))
            ->with(['responsable:id,name', 'mantenimiento' => fn ($q) => $q->withTrashed()->select('id', 'codigo', 'nombre', 'activo_id', 'estado', 'deleted_at'),
                'mantenimiento.activo:id,codigo,nombre', 'proyecto:id,codigo,operacion_id',
                // Columnas que usan ProyectoPolicy (editar/eliminar) y el motivo de solo consulta, sin consultas por fila.
                'proyecto.operacion:id,nombre,estado,area_id,proceso_id,supervisor_id', ...EjecucionTareaProyecto::relaciones()])
            ->when($filtros['avance'] ?? null, fn ($q, $id) => $q->orderByRaw('case when tareas_trabajo.id = ? then 0 else 1 end', [$id]))
            ->orderByRaw("case estado when 'completada' then 1 else 0 end")->orderBy('fecha_prevista')->paginate(25)->withQueryString();

        return view('tareas-trabajo.index', ['tareas' => $tareas, 'filtros' => $filtros + ['alcance' => $alcance], 'hoy' => $hoy,
            'motivosEjecucion' => $this->ejecucion->motivos($tareas),
            'puedeCrear' => $this->opciones->puedeCrear($actor),
            // Solo responsables de tareas que la cuenta ya puede consultar.
            'responsablesFiltro' => User::query()->whereIn('id', TareaTrabajo::withTrashed()->visiblePara($actor)->select('responsable_id'))
                ->orderBy('name')->get(['id', 'name'])]);
    }

    public function create(Request $request): View
    {
        $actor = $request->user();
        $mantenimientos = $this->opciones->mantenimientos($actor);
        $proyectos = $this->opciones->proyectos($actor);
        abort_if($mantenimientos->isEmpty() && $proyectos->isEmpty(), 403, 'No gestionas mantenimientos abiertos ni proyectos en los que puedas crear tareas.');
        $procesos = $mantenimientos->toBase()->map(fn ($m) => $m->activo?->proceso_id)->merge($proyectos->map(fn ($p) => $p->operacion?->proceso_id))
            ->filter()->unique()->values()->all();

        return view('tareas-trabajo.crear', [
            'mantenimientos' => $mantenimientos, 'proyectos' => $proyectos, 'actividades' => $this->opciones->actividades($proyectos),
            'responsables' => $this->opciones->responsables($procesos),
            'preseleccion' => ['pertenece_a' => $request->query('mantenimiento') ? 'mantenimiento' : ($request->query('proyecto') ? 'proyecto' : null),
                'mantenimiento_id' => (int) $request->query('mantenimiento'), 'proyecto_id' => (int) $request->query('proyecto')],
        ]);
    }

    public function store(GuardarTareaTrabajoSolicitud $request): RedirectResponse
    {
        $actor = $request->user();
        $v = $request->validated();
        $datos = ['descripcion' => $v['descripcion'], 'responsable_id' => (int) $v['responsable_id'], 'fecha_prevista' => $v['fecha_prevista']];
        if ($v['pertenece_a'] === 'mantenimiento') {
            // Un ID ajeno o inexistente no revela nada: se trata como una selección no válida.
            $mantenimiento = Mantenimiento::query()->visiblePara($actor)->find($v['mantenimiento_id']);
            if (! $mantenimiento || $mantenimiento->estado->cerrado() || $actor->cannot('gestionarEn', [TareaTrabajo::class, $mantenimiento])) {
                return back()->withInput()->withErrors(['mantenimiento_id' => 'Selecciona un mantenimiento abierto que gestiones.']);
            }
            $tarea = $this->gestion->crearEnMantenimiento($actor, $mantenimiento, $datos);
        } else {
            $proyecto = Proyecto::query()->visiblePara($actor)->find($v['proyecto_id']);
            if (! $proyecto || $actor->cannot('gestionarEn', [TareaTrabajo::class, $proyecto])) {
                return back()->withInput()->withErrors(['proyecto_id' => 'Selecciona un proyecto que gestiones.']);
            }
            $tarea = $this->gestion->crearEnProyecto($actor, $proyecto, $datos + ['actividad_id' => $v['actividad_id'] ?? null]);
        }

        return redirect()->route('tareas-trabajo.show', $tarea)->with('status', 'Tarea creada y asignada a '.$tarea->responsable->name.'.');
    }

    public function show(Request $request, TareaTrabajo $tarea): View
    {
        Gate::authorize('view', $tarea);
        $tarea->load(['responsable:id,name', 'operadores:id,name', 'creadoPor:id,name', 'eliminadoPor:id,name',
            'mantenimiento' => fn ($q) => $q->withTrashed()->with('activo:id,codigo,nombre,proceso_id,infraestructura_id'), 'proyecto.operacion:id,codigo,nombre,estado,area_id,proceso_id,supervisor_id', ...EjecucionTareaProyecto::relaciones()]);
        $proceso = $this->opciones->procesoDe($tarea);

        return view('tareas-trabajo.show', [
            'tarea' => $tarea,
            'motivosEjecucion' => $this->ejecucion->motivos([$tarea]),
            'responsables' => $request->user()->can('gestionar', $tarea) ? $this->opciones->responsables($proceso ? [$proceso] : []) : collect(),
            'eventos' => EventoMantenimiento::query()->where('tarea_trabajo_id', $tarea->id)->with('usuario:id,name')
                ->orderByDesc('created_at')->orderByDesc('id')->limit(30)->get(),
            // Versión reducida: solicitudes de materiales de la tarea y, para su operador, el inventario del trabajo.
            'solicitudesMaterial' => SolicitudMaterial::query()->where('tarea_trabajo_id', $tarea->id)->withCount('lineas')->orderByDesc('id')->get(),
            'materialesTrabajo' => $materiales = $this->materialesDelTrabajo($request->user(), $tarea),
            'lotesTrabajo' => LoteMaterial::query()->whereIn('material_id', $materiales->pluck('id'))->where('estado', 'disponible')
                ->with('material:id,codigo,nombre')->orderBy('material_id')->orderBy('lote')->get(),
        ]);
    }

    public function edit(TareaTrabajo $tarea): View
    {
        Gate::authorize('update', $tarea);
        $tarea->load('actividad:id,codigo,nombre');

        return view('tareas-trabajo.editar', ['tarea' => $tarea, 'actividades' => $tarea->proyecto_id === null ? collect()
            : $this->opciones->actividades(collect([$tarea->proyecto]), $tarea->actividad_id)]);
    }

    public function update(ActualizarTareaTrabajoSolicitud $request, TareaTrabajo $tarea): RedirectResponse
    {
        $this->gestion->actualizar($request->user(), $tarea, $request->validated());

        return redirect()->route('tareas-trabajo.show', $tarea)->with('status', 'Tarea actualizada.');
    }

    public function avanzar(Request $request, TareaTrabajo $tarea): RedirectResponse
    {
        $v = $request->validateWithBag('avance'.$tarea->id, [
            'estado' => ['required', Rule::enum(EstadoTareaTrabajo::class)],
            'comentario' => ['nullable', 'string', 'max:1000'],
            'evidencia' => ['nullable', ...ArchivosPrivados::reglas()],
        ], ArchivosPrivados::mensajes('evidencia'));
        $this->enBolsa('avance'.$tarea->id, fn () => $this->gestion->avanzar($request->user(), $tarea, $v['estado'], $v['comentario'] ?? null, $request->file('evidencia')));

        return back()->with('status', 'Avance registrado.');
    }

    /** Operadores adicionales de la tarea (además del responsable). */
    public function operadores(Request $request, TareaTrabajo $tarea): RedirectResponse
    {
        $v = $request->validateWithBag('operadores'.$tarea->id, ['operadores' => ['nullable', 'array', 'max:20'], 'operadores.*' => ['integer', 'min:1']]);
        $this->enBolsa('operadores'.$tarea->id, fn () => $this->gestion->asignarOperadores($request->user(), $tarea, $v['operadores'] ?? []));

        return back()->with('status', 'Operadores de la tarea actualizados.');
    }

    public function reasignar(Request $request, TareaTrabajo $tarea): RedirectResponse
    {
        $v = $request->validateWithBag('reasignar'.$tarea->id, ['responsable_id' => ['required', 'integer', 'min:1']]);
        $this->enBolsa('reasignar'.$tarea->id, fn () => $this->gestion->reasignar($request->user(), $tarea, (int) $v['responsable_id']));

        return back()->with('status', 'Tarea reasignada.');
    }

    public function destroy(Request $request, TareaTrabajo $tarea): RedirectResponse
    {
        $v = $request->validateWithBag('eliminar'.$tarea->id, ['motivo' => ['required', 'string', 'min:5', 'max:500'], 'confirmacion' => ['accepted']]);
        $this->gestion->eliminar($request->user(), $tarea, $v['motivo']);

        return back()->with('status', 'Tarea eliminada (se conserva en el historial y puede restaurarse).');
    }

    public function restore(Request $request, TareaTrabajo $tarea): RedirectResponse
    {
        $this->gestion->restaurar($request->user(), $tarea);

        return back()->with('status', 'Tarea restaurada.');
    }

    public function evidencia(TareaTrabajo $tarea): StreamedResponse
    {
        Gate::authorize('view', $tarea);
        abort_if($tarea->evidencia_ruta === null, 404);
        $extension = strtolower(pathinfo($tarea->evidencia_ruta, PATHINFO_EXTENSION));
        $mime = array_search($extension, ArchivosPrivados::EXTENSION_POR_MIME, true) ?: 'application/octet-stream';

        return ArchivosPrivados::descargar($tarea->evidencia_ruta, $tarea->evidencia_nombre ?? basename($tarea->evidencia_ruta), $mime);
    }

    /** Los errores de negocio de la acción se muestran en el modal de la tarea, que se vuelve a abrir. */
    /** Materiales que el operador de la tarea puede pedir (inventario de la infraestructura o del área del trabajo). */
    private function materialesDelTrabajo(User $actor, TareaTrabajo $tarea): Collection
    {
        $m = $tarea->mantenimiento;
        if ($m === null || $actor->rolDefinido() !== Rol::Operador || ! $tarea->asignadaA($actor) || ! $m->estado->admiteAvance()) {
            return collect();
        }

        return Material::query()->utilizablesEn((int) $m->areaId(), $m->activo?->proceso_id === null ? null : (int) $m->activo->proceso_id,
            $m->activo?->infraestructura_id === null ? null : (int) $m->activo->infraestructura_id)->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'unidad', 'existencia']);
    }

    private function enBolsa(string $bolsa, Closure $accion): mixed
    {
        try {
            return $accion();
        } catch (ValidationException $error) {
            throw $error->errorBag($bolsa);
        }
    }
}
