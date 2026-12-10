<?php

namespace App\Http\Controllers\Mantenimientos;

use App\Actions\Campo\GestionRegistrosTiempo;
use App\Actions\Inventario\GestionSolicitudesMaterial;
use App\Actions\Mantenimientos\GestionTareasTrabajo;
use App\Enums\EstadoProyectoInfraestructura;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Requests\Mantenimientos\ActualizarTareaTrabajoSolicitud;
use App\Http\Requests\Mantenimientos\GuardarTareaTrabajoSolicitud;
use App\Models\EventoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Proveedor;
use App\Models\SolicitudMaterial;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\DetalleCosto;
use App\Queries\Mantenimientos\OpcionesTareaTrabajo;
use App\Support\ArchivosPrivados;
use App\Support\Contabilidad\AlcanceCostos;
use App\Support\Zona;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Tareas de mantenimientos y proyectos (nunca independientes). */
class TareaTrabajoController extends Controller
{
    public function __construct(private GestionTareasTrabajo $gestion, private OpcionesTareaTrabajo $opciones) {}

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
        // Administrador nunca son responsables de tareas: su vista inicial es todo su alcance (visiblePara).
        $alcance = $filtros['alcance'] ?? ($actor->rolDefinido() === Rol::Administrador ? 'todas' : 'mias');
        $hoy = now(Zona::ZONA)->toDateString();
        $tareas = TareaTrabajo::query()->visiblePara($actor)
            ->when($filtros['eliminadas'] ?? false, fn ($q) => $q->onlyTrashed())
            ->when($alcance === 'mias', fn ($q) => $q->asignadaA($actor->id))
            ->when($alcance === 'atrasadas', fn ($q) => $q->where('estado', '!=', EstadoTareaTrabajo::Completada->value)->whereDate('fecha_prevista', '<', $hoy))
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($filtros['buscar'] ?? null, fn ($q, $v) => $q->where('descripcion', 'like', '%'.$v.'%'))
            ->when(($filtros['pertenece_a'] ?? null) === 'mantenimiento', fn ($q) => $q->whereNotNull('mantenimiento_id'))
            ->when(($filtros['pertenece_a'] ?? null) === 'proyecto', fn ($q) => $q->whereNotNull('proyecto_infraestructura_id'))
            ->when($filtros['responsable_id'] ?? null, fn ($q, $v) => $q->where('responsable_id', $v))
            ->with(['solicitudesMaterial' => fn ($q) => $q->where('estado', 'entregada')->where('solicitado_por_id', $actor->id), 'solicitudesMaterial.lineas.material:id,codigo,nombre,unidad',
                'responsable:id,name', 'contratista:id,razon_social,nombre_comercial', 'mantenimiento' => fn ($q) => $q->withTrashed()->select('id', 'codigo', 'nombre', 'activo_id', 'estado', 'deleted_at'),
                'mantenimiento.activo:id,codigo,nombre', 'proyectoInfraestructura:id,codigo,nombre,estado,supervisor_id'])
            ->when($filtros['avance'] ?? null, fn ($q, $id) => $q->orderByRaw('case when tareas_trabajo.id = ? then 0 else 1 end', [$id]))
            ->orderByRaw("case estado when 'completada' then 1 else 0 end")->orderBy('fecha_prevista')->paginate(25)->withQueryString();

        return view('tareas-trabajo.index', ['tareas' => $tareas, 'filtros' => $filtros + ['alcance' => $alcance], 'hoy' => $hoy,
            'puedeCrear' => $this->opciones->puedeCrear($actor),
            // Solo responsables de tareas que la cuenta ya puede consultar.
            'responsablesFiltro' => User::query()->whereIn('id', TareaTrabajo::withTrashed()->visiblePara($actor)->select('responsable_id'))
                ->orderBy('name')->get(['id', 'name'])]);
    }

    public function create(Request $request): View
    {
        $actor = $request->user();
        $mantenimientos = $this->opciones->mantenimientos($actor);
        abort_if($mantenimientos->isEmpty(), 403, 'No gestionas mantenimientos abiertos en los que puedas crear tareas.');
        $infraestructuras = $mantenimientos->toBase()->map(fn ($m) => $m->activo?->infraestructura_id)->filter()->unique()->values()->all();

        return view('tareas-trabajo.crear', [
            'mantenimientos' => $mantenimientos, 'responsables' => $this->opciones->responsables($infraestructuras),
            'contratistas' => Proveedor::query()->contratistas()->where('activo', true)->orderBy('razon_social')->get(),
            'preseleccion' => ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => (int) $request->query('mantenimiento')],
        ]);
    }

    /** Las tareas de proyectos de infraestructura se crean desde la ficha del proyecto. */
    public function store(GuardarTareaTrabajoSolicitud $request): RedirectResponse
    {
        $actor = $request->user();
        $v = $request->validated();
        $datos = ['descripcion' => $v['descripcion'], 'responsable_id' => isset($v['responsable_id']) ? (int) $v['responsable_id'] : null,
            'fecha_prevista' => $v['fecha_prevista'], 'ejecutor' => $v['ejecutor'] ?? 'propio', 'contratista_id' => $v['contratista_id'] ?? null,
            'costo_contratacion' => $v['costo_contratacion'] ?? null, 'periodo_texto' => $v['periodo_texto'] ?? null];
        // Un ID ajeno o inexistente no revela nada: se trata como una selección no válida.
        $mantenimiento = Mantenimiento::query()->visiblePara($actor)->find($v['mantenimiento_id']);
        if (! $mantenimiento || $mantenimiento->estado->cerrado() || $actor->cannot('gestionarEn', [TareaTrabajo::class, $mantenimiento])) {
            return back()->withInput()->withErrors(['mantenimiento_id' => 'Selecciona un mantenimiento abierto que gestiones.']);
        }
        $tarea = $this->gestion->crearEnMantenimiento($actor, $mantenimiento, $datos);

        $quien = $tarea->ejecutor === 'contratista' ? 'la empresa '.$tarea->contratista?->nombre : ($tarea->responsable?->name ?? null);

        return redirect()->route('tareas-trabajo.show', $tarea)->with('status', $quien ? 'Tarea creada y asignada a '.$quien.'.' : 'Tarea creada sin responsable: asígnalo con «Reasignar».');
    }

    public function show(Request $request, TareaTrabajo $tarea): View
    {
        Gate::authorize('view', $tarea);
        $tarea->load(['solicitudesMaterial' => fn ($q) => $q->where('estado', 'entregada')->where('solicitado_por_id', $request->user()->id),
            'solicitudesMaterial.lineas.material:id,codigo,nombre,unidad', 'responsable:id,name', 'contratista:id,razon_social,nombre_comercial', 'operadores:id,name', 'creadoPor:id,name', 'eliminadoPor:id,name',
            'mantenimiento' => fn ($q) => $q->withTrashed()->with('activo:id,codigo,nombre,infraestructura_id'), 'proyectoInfraestructura:id,codigo,nombre,estado,supervisor_id']);
        $infraestructura = $this->opciones->infraestructuraDe($tarea);

        return view('tareas-trabajo.show', [
            'tarea' => $tarea,
            'responsables' => $request->user()->can('gestionar', $tarea) ? $this->opciones->responsables($infraestructura ? [$infraestructura] : []) : collect(),
            // Reasignar una tarea de mantenimiento a una empresa externa.
            'contratistas' => $tarea->mantenimiento_id !== null && $request->user()->can('gestionar', $tarea)
                ? Proveedor::query()->contratistas()->where('activo', true)->orderBy('razon_social')->get() : collect(),
            'eventos' => EventoMantenimiento::query()->where('tarea_trabajo_id', $tarea->id)->with('usuario:id,name')
                ->orderByDesc('created_at')->orderByDesc('id')->limit(30)->get(),
            // Versión reducida: solicitudes de materiales de la tarea y, para su operador, el inventario del trabajo.
            'solicitudesMaterial' => SolicitudMaterial::query()->where('tarea_trabajo_id', $tarea->id)->withCount('lineas')->orderByDesc('id')->get(),
            'materialesTrabajo' => $this->materialesDelTrabajo($request->user(), $tarea),
            // Plan v4: horas × tarifa y contratación de la tarea (los materiales se ven en su mantenimiento o proyecto).
            'costoDetalle' => AlcanceCostos::veTarea($request->user(), $tarea)
                ? DetalleCosto::de(app(CostosOperacion::class)->deTarea($request->user(), $tarea)) : null,
        ]);
    }

    public function edit(TareaTrabajo $tarea): View
    {
        Gate::authorize('update', $tarea);

        return view('tareas-trabajo.editar', ['tarea' => $tarea,
            'contratistas' => Proveedor::query()->contratistas()->where('activo', true)->orderBy('razon_social')->get()]);
    }

    public function update(ActualizarTareaTrabajoSolicitud $request, TareaTrabajo $tarea): RedirectResponse
    {
        $this->gestion->actualizar($request->user(), $tarea, $request->validated());

        return redirect()->route('tareas-trabajo.show', $tarea)->with('status', 'Tarea actualizada.');
    }

    public function avanzar(Request $request, TareaTrabajo $tarea): RedirectResponse
    {
        Gate::authorize('avanzar', $tarea);
        $v = $request->validateWithBag('avance'.$tarea->id, [
            'estado' => ['required', Rule::enum(EstadoTareaTrabajo::class)],
            'comentario' => ['nullable', 'string', 'max:1000'],
            'evidencia' => ['nullable', ...ArchivosPrivados::reglas()],
            // Plan v4: horas trabajadas sin cronómetro (costo interno = horas × tarifa de quien las registra).
            'horas' => ['nullable', 'numeric', 'decimal:0,2', 'min:0.25', 'max:24'],
            'costo_contratacion' => ['nullable', 'string', 'max:20'],
            // C-1: materiales desde el avance (pedido) y uso de lo entregado (obligatorio al completar).
            'materiales' => ['nullable', 'array', 'max:5'], 'materiales.*.material_id' => ['nullable'], 'materiales.*.cantidad' => ['nullable', 'string', 'max:20'],
            'uso' => ['nullable', 'array', 'max:50'], 'uso.*' => ['nullable', 'string', 'max:20'],
        ], ArchivosPrivados::mensajes('evidencia') + ['horas.min' => 'Las horas trabajadas van de 0.25 a 24.', 'horas.max' => 'Las horas trabajadas van de 0.25 a 24.']);
        $horas = isset($v['horas']) && $v['horas'] !== '' ? (string) $v['horas'] : null;
        $monto = isset($v['costo_contratacion']) && trim($v['costo_contratacion']) !== '' ? $v['costo_contratacion'] : null;
        $this->enBolsa('avance'.$tarea->id, fn () => DB::transaction(function () use ($request, $tarea, $v, $horas, $monto) {
            // Plan v4: el Supervisor registra lo que cobró la empresa externa (por ejemplo, con la factura).
            if ($monto !== null) {
                $this->gestion->fijarCostoContratacion($request->user(), $tarea, $monto);
            }
            // Las horas primero: después del avance la tarea puede quedar completada y su mantenimiento en revisión.
            if ($horas !== null) {
                app(GestionRegistrosTiempo::class)->registrarHoras($request->user(), $tarea, $horas);
            }
            $this->registrarUso($request->user(), $tarea, $v['uso'] ?? [], $v['estado'] === EstadoTareaTrabajo::Completada->value);
            $this->gestion->avanzar($request->user(), $tarea, $v['estado'], $v['comentario'] ?? null, $request->file('evidencia'));
            $lineas = array_values(array_filter($v['materiales'] ?? [], fn ($l) => ($l['material_id'] ?? '') !== '' || ($l['cantidad'] ?? '') !== ''));
            if ($lineas !== []) {
                if ($v['estado'] === EstadoTareaTrabajo::Completada->value) {
                    throw ValidationException::withMessages(['materiales' => 'Pide los materiales antes de completar la tarea.']);
                }
                app(GestionSolicitudesMaterial::class)->solicitar($request->user(), $tarea, $lineas, 'Pedido desde el avance de la tarea.', (string) Str::uuid());
            }
        }));

        return back()->with('status', $horas !== null ? 'Avance y horas trabajadas registrados.' : 'Avance registrado.');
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
        // Personal interno (operador) o, en mantenimientos, empresa externa con su monto opcional.
        $v = $request->validateWithBag('reasignar'.$tarea->id, [
            'ejecutor' => ['nullable', Rule::in(['propio', 'contratista'])],
            'responsable_id' => ['exclude_if:ejecutor,contratista', 'required', 'integer', 'min:1'],
            'contratista_id' => ['exclude_unless:ejecutor,contratista', 'required', 'integer', 'min:1'],
            'costo_contratacion' => ['exclude_unless:ejecutor,contratista', 'nullable', 'string', 'max:16'],
        ], ['responsable_id.required' => 'Elige el operador que la ejecuta.', 'contratista_id.required' => 'Elige la empresa externa.']);
        $this->enBolsa('reasignar'.$tarea->id, fn () => ($v['ejecutor'] ?? null) === 'contratista'
            ? $this->gestion->asignarEmpresa($request->user(), $tarea, $v)
            : $this->gestion->reasignar($request->user(), $tarea, (int) $v['responsable_id'], ($v['ejecutor'] ?? null) === 'propio'));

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
    /** Materiales que el operador de la tarea puede pedir (inventario de la infraestructura del trabajo). */
    private function materialesDelTrabajo(User $actor, TareaTrabajo $tarea): Collection
    {
        if ($actor->rolDefinido() !== Rol::Operador || ! $tarea->asignadaA($actor)) {
            return collect();
        }
        $m = $tarea->mantenimiento;
        if ($m !== null) {
            return $m->estado->admiteAvance()
                ? Material::query()->utilizablesEn($m->infraestructuraId())->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'unidad', 'existencia'])
                : collect();
        }
        // Plan v4: tareas de proyectos en ejecución (inventario de su infraestructura o los del Supervisor si es nueva).
        $proyecto = $tarea->proyectoInfraestructura;
        if ($proyecto === null || $proyecto->estado !== EstadoProyectoInfraestructura::EnEjecucion) {
            return collect();
        }

        return Material::query()->where('activo', true)->whereIn('infraestructura_id', GestionSolicitudesMaterial::inventariosDeProyecto($proyecto) ?: [0])
            ->with('infraestructura:id,codigo')->orderBy('infraestructura_id')->orderBy('codigo')
            ->get(['id', 'codigo', 'nombre', 'unidad', 'existencia', 'infraestructura_id']);
    }

    private function enBolsa(string $bolsa, Closure $accion): mixed
    {
        try {
            return $accion();
        } catch (ValidationException $error) {
            throw $error->errorBag($bolsa);
        }
    }

    /**
     * C-1/C-2: lo usado de cada material entregado para esta tarea se registra en el mismo avance (lo demás vuelve al
     * inventario). Al completar la tarea es obligatorio para las entregas pendientes de registrar del operador.
     *
     * @param  array<int|string, mixed>  $uso  linea_id => cantidad usada
     */
    private function registrarUso(User $actor, TareaTrabajo $tarea, array $uso, bool $completa): void
    {
        $entregadas = SolicitudMaterial::query()->where('tarea_trabajo_id', $tarea->id)->where('estado', 'entregada')
            ->where('solicitado_por_id', $actor->id)->with('lineas')->get();
        foreach ($entregadas as $solicitud) {
            $lineas = $solicitud->lineas->filter(fn ($l) => (float) $l->cantidad_entregada > 0);
            $faltan = $lineas->filter(fn ($l) => trim((string) ($uso[$l->id] ?? '')) === '');
            if ($faltan->isNotEmpty()) {
                if ($completa) {
                    throw ValidationException::withMessages(['uso' => 'Indica cuánto usaste de cada material entregado ('.$solicitud->codigo.') antes de completar la tarea.']);
                }

                continue; // sin datos y sin completar: se registra después
            }
            app(GestionSolicitudesMaterial::class)->registrarUso($actor, $solicitud, $lineas->mapWithKeys(fn ($l) => [$l->id => (string) $uso[$l->id]])->all());
        }
    }
}
