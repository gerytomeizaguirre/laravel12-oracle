<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\GestionProyectosInfraestructura;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\InfraestructuraCritica;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\DetalleCosto;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Queries\Contabilidad\PanelCostos;
use App\Queries\Inventario\MaterialesDelTrabajo;
use App\Support\Contabilidad\AlcanceCostos;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Proyectos de infraestructura nueva o dentro de una existente (versión reducida). */
class ProyectoInfraestructuraController extends Controller
{
    public function __construct(private GestionProyectosInfraestructura $gestion) {}

    public function index(Request $request): View
    {
        $actor = $request->user();
        abort_unless($actor->puedeAcceder() && $actor->rolDefinido() !== null, 403);

        return view('proyectos-infraestructura.index', [
            'proyectos' => ProyectoInfraestructura::query()->visiblePara($actor)->with(['infraestructura:id,codigo', 'supervisor:id,name'])->orderByDesc('id')->paginate(20),
            'creaNueva' => $actor->rolDefinido() === Rol::Administrador,
            'infraestructurasPropias' => $actor->rolDefinido() === Rol::Supervisor
                ? InfraestructuraCritica::query()->whereIn('id', app(AlcanceInfraestructura::class)->gestionadas($actor) ?: [0])->orderBy('codigo')->get(['id', 'codigo', 'nombre']) : collect(),
            'supervisores' => User::query()->where('activo', true)->where('rol', Rol::Supervisor->value)->orderBy('name')->get(['id', 'name']),
            'proveedores' => Proveedor::query()->contratistas()->where('activo', true)->orderBy('razon_social')->get(['id', 'razon_social', 'nombre_comercial']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $proyecto = $this->gestion->crear($request->user(), $request->only(['alcance', 'modalidad', 'nombre', 'descripcion', 'supervisor_id',
            'nueva_codigo', 'nueva_nombre', 'nueva_criticidad', 'infraestructura_id', 'contratista_id', 'contrato']));

        return redirect()->route('proyectos-infraestructura.show', $proyecto)->with('status', 'Proyecto '.$proyecto->codigo.' creado.');
    }

    public function show(Request $request, ProyectoInfraestructura $proyecto): View
    {
        abort_unless(ProyectoInfraestructura::query()->visiblePara($request->user())->whereKey($proyecto->id)->exists(), 403);
        $proyecto->load(['infraestructura:id,codigo,nombre', 'supervisor:id,name', 'contratistas:id,razon_social,nombre_comercial,codigo',
            'tareas' => fn ($q) => $q->with(['responsable:id,name', 'contratista:id,razon_social,nombre_comercial'])->orderBy('fecha_prevista')->orderBy('id')]);
        $alcance = app(AlcanceInfraestructura::class);

        return view('proyectos-infraestructura.show', [
            'proyecto' => $proyecto,
            'presupuestos' => PresupuestoAnual::query()->where('estado', 'abierto')->orderByDesc('anio')->get(['id', 'anio']),
            'proveedores' => Proveedor::query()->contratistas()->where('activo', true)->orderBy('razon_social')->get(['id', 'razon_social', 'nombre_comercial']),
            'operadores' => User::query()->where('activo', true)->where('rol', Rol::Operador->value)->orderBy('name')->get(['id', 'name', 'rol', 'activo'])
                ->filter(fn (User $u) => $proyecto->esNueva() || in_array((int) $proyecto->infraestructura_id, $alcance->deTrabajo($u), true))->values(),
            'esSupervisor' => (int) $proyecto->supervisor_id === $request->user()->id,
            'verImportes' => $request->user()->rolDefinido() !== Rol::Operador,
            // Plan v4: materiales pedidos y consumidos en las tareas del proyecto.
            'materiales' => app(MaterialesDelTrabajo::class)->de($proyecto, $request->user(), false),
            // Plan v4: costo total del proyecto y por día, semana o mes (quien ve importes del proyecto).
            'costoDetalle' => AlcanceCostos::veProyecto($request->user(), $proyecto)
                ? DetalleCosto::de(app(CostosOperacion::class)->deProyecto($request->user(), $proyecto)) : null,
            'panelCostos' => AlcanceCostos::veProyecto($request->user(), $proyecto)
                ? app(PanelCostos::class)->construir($request->user(), new FiltrosCosto(proyectoId: (int) $proyecto->id), $request, 'dia') : null,
        ]);
    }

    public function presupuesto(Request $request, ProyectoInfraestructura $proyecto): RedirectResponse
    {
        $v = $request->validate(['presupuesto_anual_id' => ['required', 'integer'], 'monto' => ['required', 'string', 'max:20']]);
        $this->gestion->asignarPresupuesto($request->user(), $proyecto, PresupuestoAnual::query()->findOrFail($v['presupuesto_anual_id']), $v['monto']);

        return back()->with('status', 'Presupuesto asignado.');
    }

    public function tarea(Request $request, ProyectoInfraestructura $proyecto): RedirectResponse
    {
        $this->gestion->crearTarea($request->user(), $proyecto, $request->only(['descripcion', 'responsable_id', 'fecha_prevista', 'ejecutor', 'contratista_id', 'costo_contratacion']));

        return back()->with('status', 'Tarea creada.');
    }

    public function contratista(Request $request, ProyectoInfraestructura $proyecto): RedirectResponse
    {
        $this->gestion->guardarContratista($request->user(), $proyecto, $request->only(['contratista_id', 'contrato']));

        return back()->with('status', 'Contratista y contrato guardados.');
    }

    public function quitarContratista(Request $request, ProyectoInfraestructura $proyecto, Proveedor $proveedor): RedirectResponse
    {
        $this->gestion->quitarContratista($request->user(), $proyecto, $proveedor);

        return back()->with('status', 'Contratista retirado del proyecto.');
    }

    public function estado(Request $request, ProyectoInfraestructura $proyecto): RedirectResponse
    {
        $v = $request->validate(['accion' => ['required', Rule::in(['planificar', 'iniciar', 'recepcion', 'recibir', 'cancelar'])], 'motivo' => ['nullable', 'string', 'max:1000']]);
        $actor = $request->user();
        $p = match ($v['accion']) {
            'planificar' => $this->gestion->planificar($actor, $proyecto),
            'iniciar' => $this->gestion->iniciar($actor, $proyecto),
            'recepcion' => $this->gestion->enviarARecepcion($actor, $proyecto),
            'recibir' => $this->gestion->recibir($actor, $proyecto),
            'cancelar' => $this->gestion->cancelar($actor, $proyecto, $v['motivo'] ?? null),
        };

        return back()->with('status', 'Proyecto «'.$p->estado->etiqueta().'».');
    }
}
