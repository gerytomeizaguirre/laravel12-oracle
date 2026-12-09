<?php

namespace App\Http\Controllers\Mantenimientos;

use App\Actions\Mantenimientos\GestionMantenimientos;
use App\Actions\Mantenimientos\GestionTareasTrabajo;
use App\Actions\Presupuestos\GestionPresupuestoAnual;
use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Enums\TipoMantenimiento;
use App\Enums\TipoMovimientoPresupuesto;
use App\Http\Controllers\Controller;
use App\Http\Requests\Mantenimientos\ActualizarMantenimientoSolicitud;
use App\Http\Requests\Mantenimientos\GuardarMantenimientoSolicitud;
use App\Http\Requests\Mantenimientos\GuardarTareaTrabajoSolicitud;
use App\Models\Activo;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Medidor;
use App\Models\OrdenCompra;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\RegistroTiempo;
use App\Models\RevisionMantenimiento;
use App\Models\SolicitudCompra;
use App\Policies\PresupuestoAnualPolicy;
use App\Queries\Contabilidad\ComparacionEjecucion;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\DetalleCosto;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Queries\Inventario\MaterialesDelTrabajo;
use App\Queries\Mantenimientos\OpcionesTareaTrabajo;
use App\Support\Contabilidad\AlcanceCostos;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MantenimientoController extends Controller
{
    public function __construct(private GestionMantenimientos $gestion) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Mantenimiento::class);
        $actor = $request->user();
        $filtros = $request->validate([
            'tipo' => ['nullable', Rule::enum(TipoMantenimiento::class)],
            'estado' => ['nullable', Rule::enum(EstadoMantenimiento::class)],
            'buscar' => ['nullable', 'string', 'max:100'],
            'eliminados' => ['nullable', 'boolean'],
        ]);
        $consulta = Mantenimiento::query()->visiblePara($actor)
            ->when($filtros['eliminados'] ?? false, fn ($q) => $q->onlyTrashed())
            ->when($filtros['tipo'] ?? null, fn ($q, $v) => $q->where('tipo', $v))
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($filtros['buscar'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('nombre', 'like', '%'.$v.'%')->orWhere('codigo', 'like', '%'.$v.'%')
                ->orWhereHas('activo', fn ($a) => $a->where('nombre', 'like', '%'.$v.'%')->orWhere('codigo', 'like', '%'.$v.'%'))));

        return view('mantenimientos.index', [
            'mantenimientos' => $consulta->with(['activo:id,codigo,nombre,infraestructura_id,activo', 'activo.infraestructura:id,codigo,nombre', 'responsable:id,name'])
                ->withCount(['tareas', 'tareas as tareas_completadas_count' => fn ($q) => $q->where('estado', EstadoTareaTrabajo::Completada->value)])
                ->orderByRaw("case estado when 'en_ejecucion' then 0 when 'aprobado' then 1 when 'programado' then 1 else 2 end")->orderBy('fecha_programada')
                ->paginate(20)->withQueryString(),
            'filtros' => $filtros,
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Mantenimiento::class);
        $actor = $request->user();
        // Fase 2: primero se elige el tipo (preventivo, correctivo o predictivo); luego el formulario lo conserva fijo.
        $tipo = TipoMantenimiento::tryFrom((string) old('tipo', $request->query('tipo', '')));
        if ($tipo === null) {
            return view('mantenimientos.elegir-tipo', ['activo' => (int) $request->query('activo') ?: null]);
        }
        $activos = Activo::query()->where('activo', true)->visiblePara($actor)->with('infraestructura:id,nombre')
            ->orderBy('codigo')->get()->filter(fn ($a) => $actor->can('gestionaActivo', [Mantenimiento::class, $a]))->values();

        return view('mantenimientos.formulario', [
            'tipo' => $tipo,
            'activos' => $activos,
            'preseleccion' => (int) $request->query('activo'),
            'responsables' => app(OpcionesTareaTrabajo::class)->responsables($activos->pluck('infraestructura_id')->filter()->all(), Rol::Supervisor),
            'medidores' => self::medidoresDeUso($activos->pluck('id')->all()),
        ]);
    }

    public function store(GuardarMantenimientoSolicitud $request): RedirectResponse
    {
        $mantenimiento = $this->gestion->crear($request->user(), $request->validated());

        return redirect()->route('mantenimientos.show', $mantenimiento)->with('status', 'Mantenimiento '.$mantenimiento->codigo.' programado.');
    }

    public function edit(Mantenimiento $mantenimiento): View
    {
        Gate::authorize('editar', $mantenimiento);
        $mantenimiento->load(['activo:id,codigo,nombre']);

        return view('mantenimientos.editar', ['mantenimiento' => $mantenimiento, 'medidores' => self::medidoresDeUso([(int) $mantenimiento->activo_id])]);
    }

    public function update(ActualizarMantenimientoSolicitud $request, Mantenimiento $mantenimiento): RedirectResponse
    {
        $this->gestion->actualizar($request->user(), $mantenimiento, $request->validated());

        return redirect()->route('mantenimientos.show', $mantenimiento)->with('status', 'Programación del mantenimiento actualizada.');
    }

    public function show(Request $request, Mantenimiento $mantenimiento, MaterialesDelTrabajo $materiales): View
    {
        Gate::authorize('view', $mantenimiento);
        $actor = $request->user();
        $mantenimiento->load(['activo.infraestructura:id,codigo,nombre',
            'supervisor:id,name', 'responsable:id,name', 'eliminadoPor:id,name', 'eventos.usuario:id,name',
            'reportePublico:id,codigo,estado']);
        $tareas = $mantenimiento->tareas()->withTrashed()->with(['responsable:id,name', 'contratista:id,razon_social,nombre_comercial', 'operadores:id,name',
            'solicitudesMaterial' => fn ($q) => $q->where('estado', 'entregada')->where('solicitado_por_id', $actor->id), 'solicitudesMaterial.lineas.material:id,codigo,nombre,unidad'])->orderBy('fecha_prevista')->orderBy('id')->get();
        $tareasActivas = $tareas->reject(fn ($tarea) => $tarea->trashed());
        $totalTareas = $tareasActivas->count();
        $completadas = $tareasActivas->where('estado', EstadoTareaTrabajo::Completada)->count();
        $anio = (int) $mantenimiento->fecha_programada->format('Y');
        $infraestructuraId = $mantenimiento->activo?->infraestructura_id === null ? null : (int) $mantenimiento->activo->infraestructura_id;
        // Los importes (costos del mantenimiento y presupuesto de la infraestructura) siguen la regla del presupuesto
        // anual: Administrador y Supervisor de la infraestructura. El Operador no los
        // reciben, ni siquiera en el HTML.
        $infraestructurasPresupuesto = PresupuestoAnualPolicy::infraestructurasVisibles($actor);
        $verCostos = $actor->can('viewAny', PresupuestoAnual::class)
            && ($infraestructurasPresupuesto === null || ($infraestructuraId !== null && in_array($infraestructuraId, $infraestructurasPresupuesto, true)));
        $presupuesto = $verCostos ? PresupuestoAnual::query()->with('moneda')->where('anio', $anio)->first() : null;
        $cuentas = app(EstadoCuentaInfraestructura::class);
        if (! $verCostos) {
            // El historial tampoco expone los movimientos presupuestarios (su detalle incluye importes).
            $mantenimiento->setRelation('eventos', $mantenimiento->eventos->reject(fn ($e) => str_starts_with((string) $e->accion, 'presupuesto.'))->values());
        }
        $hasta = $mantenimiento->fecha_fin_programacion
            ? CarbonImmutable::parse($mantenimiento->fecha_fin_programacion) : CarbonImmutable::parse($mantenimiento->fecha_programada)->endOfYear();

        return view('mantenimientos.show', [
            'mantenimiento' => $mantenimiento,
            'tareas' => $tareas,
            'totalTareas' => $totalTareas,
            'completadas' => $completadas,
            'avanceTareas' => $totalTareas > 0 ? (int) round($completadas * 100 / $totalTareas) : null,
            'responsables' => app(OpcionesTareaTrabajo::class)->responsables(array_filter([$mantenimiento->activo->infraestructura_id]), Rol::Supervisor),
            'operadoresTarea' => app(OpcionesTareaTrabajo::class)->responsables(array_filter([$mantenimiento->activo->infraestructura_id])),
            'verCostos' => $verCostos,
            // Plan v4: costo del mantenimiento (horas × tarifa, contrataciones, materiales y otros) para quien ve importes.
            'costoDetalle' => AlcanceCostos::veMantenimiento($actor, $mantenimiento)
                ? DetalleCosto::de(app(CostosOperacion::class)->deMantenimiento($actor, $mantenimiento)) : null,
            // Plan v4: comparación interno vs externo del mismo plan en este activo (preventivos con historial).
            // C-4: compras originadas en el mantenimiento (referencia; no se suman al costo: se cuentan al consumirse).
            'comprasMantenimiento' => AlcanceCostos::veMantenimiento($actor, $mantenimiento)
                ? OrdenCompra::query()->whereIn('solicitud_compra_id', DB::table('origenes_solicitud_compra')->where('mantenimiento_id', $mantenimiento->id)->select('solicitud_compra_id'))
                    ->with(['proveedor:id,razon_social,nombre_comercial', 'lineas.material:id,codigo,nombre,unidad', 'recepciones:id,orden_compra_id,importe', 'facturas.pagos'])
                    ->orderBy('id')->get() : collect(),
            'comparacion' => $mantenimiento->tipo === TipoMantenimiento::Preventivo && AlcanceCostos::veMantenimiento($actor, $mantenimiento)
                ? app(ComparacionEjecucion::class)->dePlan($actor, $mantenimiento) : null,
            'contratistas' => $actor->can('update', $mantenimiento) ? Proveedor::query()->contratistas()->where('activo', true)->orderBy('razon_social')->get() : collect(),
            // Inventario de consumo: lo usado en el mantenimiento y, para quien lo ejecuta, lo que puede consumir.
            'puedeRegistrarMateriales' => $puede = $actor->can('ejecutar', $mantenimiento),
            'materiales' => $materiales->de($mantenimiento, $actor, $puede),
            // C-1: el operador pide sus materiales desde «Registrar avance» (inventario de la infraestructura del activo).
            'materialesAvance' => $actor->rolDefinido() === Rol::Operador && $mantenimiento->estado->admiteAvance()
                ? Material::query()->utilizablesEn($mantenimiento->infraestructuraId())->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'unidad', 'existencia']) : collect(),
            'movimientos' => $verCostos ? $mantenimiento->movimientos()->with('moneda')->orderBy('fecha')->orderBy('id')->get() : collect(),
            'presupuesto' => $presupuesto,
            'balance' => $presupuesto && $infraestructuraId && $cuentas->tieneAsignacion($presupuesto, $infraestructuraId)
                ? $cuentas->calcular($presupuesto, $infraestructuraId) : null,
            'revisiones' => $mantenimiento->revisiones()->with('revisor:id,name')->get(),
            'proximas' => $mantenimiento->periodicidad->fechas(CarbonImmutable::parse($mantenimiento->fecha_programada), $hasta, 12, $mantenimiento->diasSemana()),
            'tiposMovimiento' => TipoMovimientoPresupuesto::operativos(),
            // Compras pedidas desde este trabajo (solo las que la cuenta puede ver).
            'comprasTrabajo' => SolicitudCompra::query()->visiblePara($request->user())
                ->whereIn('id', DB::table('origenes_solicitud_compra')->where('mantenimiento_id', $mantenimiento->id)->select('solicitud_compra_id'))
                ->latest('id')->get(['id', 'codigo', 'estado']),
            'minutosTrabajados' => RegistroTiempo::query()->vigentes()->where('mantenimiento_id', $mantenimiento->id)->get(['id', 'inicio', 'fin'])
                ->sum(fn (RegistroTiempo $r) => $r->minutos()),
        ]);
    }

    public function asignar(Request $request, Mantenimiento $mantenimiento): RedirectResponse
    {
        $v = $request->validateWithBag('responsable', ['responsable_id' => ['required', 'integer', 'min:1']]);
        $this->gestion->asignarResponsable($request->user(), $mantenimiento, (int) $v['responsable_id']);

        return back()->with('status', 'Responsable asignado.');
    }

    public function estado(Request $request, Mantenimiento $mantenimiento): RedirectResponse
    {
        $v = $request->validateWithBag('estado', ['estado' => ['required', Rule::enum(EstadoMantenimiento::class)], 'comentario' => ['nullable', 'string', 'max:1000']]);
        $this->gestion->cambiarEstado($request->user(), $mantenimiento, $v['estado'], $v['comentario'] ?? null);

        return back()->with('status', 'Estado actualizado.');
    }

    /** Revisión de calidad del Supervisor: conforme cierra; no conforme reabre tareas y vuelve a ejecución. */
    public function revisar(Request $request, Mantenimiento $mantenimiento): RedirectResponse
    {
        $v = $request->validateWithBag('revision', [
            'resultado' => ['required', Rule::in(['conforme', 'no_conforme'])],
            'lista' => ['nullable', 'array'], 'lista.*' => ['string', Rule::in(array_keys(RevisionMantenimiento::LISTA))],
            'observaciones' => ['nullable', 'string', 'max:1000'],
            'reabrir' => ['nullable', 'array'], 'reabrir.*' => ['integer', 'min:1'],
        ]);
        $conforme = $v['resultado'] === 'conforme';
        $this->gestion->revisar($request->user(), $mantenimiento, $conforme, $v['lista'] ?? [], $v['observaciones'] ?? null,
            array_map('intval', $v['reabrir'] ?? []));
        $mantenimiento->refresh();

        return back()->with('status', $conforme
            ? 'Mantenimiento cerrado con revisión conforme.'.($mantenimiento->siguiente ? ' Siguiente ocurrencia: '.$mantenimiento->siguiente->codigo.'.' : '')
            : 'Revisión no conforme: el mantenimiento vuelve a ejecución con las tareas reabiertas.');
    }

    public function destroy(Request $request, Mantenimiento $mantenimiento): RedirectResponse
    {
        $v = $request->validateWithBag('eliminar', ['motivo' => ['required', 'string', 'min:5', 'max:500'], 'confirmacion' => ['accepted']]);
        $this->gestion->eliminar($request->user(), $mantenimiento, $v['motivo']);

        return redirect()->route('mantenimientos.index')->with('status', 'Mantenimiento '.$mantenimiento->codigo.' eliminado (se conserva en el historial y puede restaurarse).');
    }

    public function restore(Request $request, Mantenimiento $mantenimiento): RedirectResponse
    {
        $this->gestion->restaurar($request->user(), $mantenimiento);

        return redirect()->route('mantenimientos.show', $mantenimiento)->with('status', 'Mantenimiento restaurado.');
    }

    public function tarea(Request $request, Mantenimiento $mantenimiento, GestionTareasTrabajo $tareas): RedirectResponse
    {
        $v = $request->validateWithBag('tarea', [
            'descripcion' => ['required', 'string', 'max:255'], 'responsable_id' => ['nullable', 'integer', 'min:1'],
            'fecha_prevista' => ['required', 'date_format:Y-m-d'],
            ...GuardarTareaTrabajoSolicitud::reglasEjecucion(),
        ], GuardarTareaTrabajoSolicitud::mensajesEjecucion());
        $tareas->crearEnMantenimiento($request->user(), $mantenimiento, $v);

        return back()->with('status', 'Tarea creada.');
    }

    public function movimiento(Request $request, Mantenimiento $mantenimiento, GestionPresupuestoAnual $presupuesto): RedirectResponse
    {
        $v = $request->validateWithBag('movimiento', [
            'tipo' => ['required', Rule::in(array_map(fn ($t) => $t->value, TipoMovimientoPresupuesto::operativos()))],
            'descripcion' => ['required', 'string', 'max:255'], 'fecha' => ['required', 'date_format:Y-m-d'],
            'monto' => ['required', 'numeric', 'min:0.01', 'max:9999999999999'], 'compromiso_origen_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $presupuesto->registrarMovimiento($request->user(), $mantenimiento, $v);

        return back()->with('status', 'Movimiento presupuestario registrado en el estado de cuenta de la infraestructura.');
    }

    /** Operadores y Supervisores activos con alguno de los procesos indicados. */

    /** Plan v4: medidores de uso acumulado activos de esos activos (disparador por uso). @param list<int> $activos */
    private static function medidoresDeUso(array $activos): Collection
    {
        return Medidor::query()->whereIn('activo_id', $activos ?: [0])->where('activo', true)->whereNull('retirado_at')
            ->with('variable:id,nombre,unidad,tipo')->orderBy('nombre')->get()->filter(fn (Medidor $m) => $m->esUso())->values();
    }
}
