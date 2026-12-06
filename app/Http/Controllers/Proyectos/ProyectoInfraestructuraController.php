<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\GestionProyectosInfraestructura;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\User;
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
            'supervisores' => User::query()->where('activo', true)->where('rol', Rol::Supervisor->value)->where('supervisor_financiero', false)->orderBy('name')->get(['id', 'name']),
            'areas' => Area::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre']),
            'proveedores' => Proveedor::query()->orderBy('razon_social')->get(['id', 'razon_social', 'nombre_comercial']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $proyecto = $this->gestion->crear($request->user(), $request->only(['alcance', 'modalidad', 'nombre', 'descripcion', 'supervisor_id', 'area_id',
            'nueva_codigo', 'nueva_nombre', 'nueva_criticidad', 'infraestructura_id', 'contratista_id', 'contrato']));

        return redirect()->route('proyectos-infraestructura.show', $proyecto)->with('status', 'Proyecto '.$proyecto->codigo.' creado.');
    }

    public function show(Request $request, ProyectoInfraestructura $proyecto): View
    {
        abort_unless(ProyectoInfraestructura::query()->visiblePara($request->user())->whereKey($proyecto->id)->exists(), 403);
        $proyecto->load(['infraestructura:id,codigo,nombre', 'supervisor:id,name', 'contratista:id,razon_social,nombre_comercial',
            'tareas' => fn ($q) => $q->with(['responsable:id,name', 'contratista:id,razon_social,nombre_comercial'])->orderBy('fecha_prevista')->orderBy('id')]);
        $alcance = app(AlcanceInfraestructura::class);

        return view('proyectos-infraestructura.show', [
            'proyecto' => $proyecto,
            'presupuestos' => PresupuestoAnual::query()->where('estado', 'abierto')->orderByDesc('anio')->get(['id', 'anio']),
            'proveedores' => Proveedor::query()->orderBy('razon_social')->get(['id', 'razon_social', 'nombre_comercial']),
            'operadores' => User::query()->where('activo', true)->where('rol', Rol::Operador->value)->orderBy('name')->get(['id', 'name', 'rol', 'infraestructura_base_id', 'activo'])
                ->filter(fn (User $u) => $proyecto->esNueva() || in_array((int) $proyecto->infraestructura_id, $alcance->deTrabajo($u), true))->values(),
            'esSupervisor' => (int) $proyecto->supervisor_id === $request->user()->id,
            'verImportes' => $request->user()->rolDefinido() !== Rol::Administrador,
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
        $this->gestion->crearTarea($request->user(), $proyecto, $request->only(['descripcion', 'responsable_id', 'fecha_prevista', 'ejecutor', 'contratista_id']));

        return back()->with('status', 'Tarea creada.');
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
