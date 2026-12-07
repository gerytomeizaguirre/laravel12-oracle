<?php

namespace App\Http\Controllers\Presupuestos;

use App\Actions\Presupuestos\GestionPresupuestoAnual;
use App\Enums\EstadoReasignacion;
use App\Enums\TipoMovimientoPresupuesto;
use App\Http\Controllers\Controller;
use App\Models\InfraestructuraCritica;
use App\Models\Moneda;
use App\Models\PresupuestoAnual;
use App\Models\ProyectoInfraestructura;
use App\Models\ReasignacionPresupuesto;
use App\Policies\PresupuestoAnualPolicy;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Presupuestos\EstadoCuentaPresupuesto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Presupuesto anual: total, estado de cuenta por infraestructura y movimientos. La distribución vive en Finanzas. */
class PresupuestoAnualController extends Controller
{
    public function __construct(private GestionPresupuestoAnual $gestion) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', PresupuestoAnual::class);

        return view('presupuestos-anuales.index', [
            'presupuestos' => PresupuestoAnual::query()->with(['moneda', 'asignaciones', 'movimientos'])->orderByDesc('anio')->get(),
            'proyectosPorPresupuesto' => ProyectoInfraestructura::query()->visiblePara($request->user())->whereNotNull('presupuesto_anual_id')
                ->selectRaw('presupuesto_anual_id, count(*) as total')->groupBy('presupuesto_anual_id')->pluck('total', 'presupuesto_anual_id'),
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', PresupuestoAnual::class);

        return view('presupuestos-anuales.formulario', ['monedas' => Moneda::query()->where('activo', true)->orderBy('codigo')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', PresupuestoAnual::class);
        $v = $request->validate([
            'anio' => ['required', 'integer', 'between:2000,2100'],
            'moneda_id' => ['required', 'integer', 'min:1'],
            'monto_total' => ['required', 'numeric', 'min:1', 'max:9999999999999'],
            'descripcion' => ['nullable', 'string', 'max:500'],
        ]);
        $presupuesto = $this->gestion->crear($request->user(), $v);

        return redirect()->route('finanzas.index', ['presupuesto' => $presupuesto->id])
            ->with('status', 'Presupuesto '.$presupuesto->anio.' creado. Distribúyelo ahora entre las infraestructuras; en Presupuesto verás cómo queda.');
    }

    public function show(Request $request, PresupuestoAnual $presupuesto, EstadoCuentaInfraestructura $cuentas): View
    {
        Gate::authorize('view', $presupuesto);
        $actor = $request->user();
        $presupuesto->load(['moneda', 'movimientos' => fn ($q) => $q->orderBy('fecha')->orderBy('id'),
            'movimientos.infraestructura:id,codigo,nombre', 'movimientos.mantenimiento:id,codigo,nombre', 'movimientos.moneda',
            'movimientos.ordenCompra:id,codigo,infraestructura_id,solicitud_compra_id']);
        $visibles = PresupuestoAnualPolicy::infraestructurasVisibles($actor);
        $filtros = $request->validate([
            'infraestructura' => ['nullable', 'integer', 'min:1'],
            'tipo' => ['nullable', Rule::enum(TipoMovimientoPresupuesto::class)],
        ]);
        $infraestructuras = InfraestructuraCritica::query()->when($visibles !== null, fn ($q) => $q->whereIn('id', $visibles ?: [0]))
            // Con asignación del Administrador o con fondos recibidos por una reasignación ejecutada.
            ->where(fn ($q) => $q->whereIn('id', $presupuesto->asignaciones()->select('infraestructura_id'))
                ->orWhereIn('id', ReasignacionPresupuesto::query()->where('presupuesto_anual_id', $presupuesto->id)
                    ->where('estado', EstadoReasignacion::Ejecutada->value)->select('destino_infraestructura_id')))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre']);
        $balances = $infraestructuras->map(fn (InfraestructuraCritica $i) => ['infraestructura' => $i] + $cuentas->calcular($presupuesto, $i->id))->values();
        $filtro = isset($filtros['infraestructura']) && $infraestructuras->contains('id', (int) $filtros['infraestructura']) ? (int) $filtros['infraestructura'] : null;
        $alcance = $presupuesto->movimientos
            ->filter(fn ($m) => $visibles === null || in_array((int) $m->infraestructura_id, $visibles, true))
            ->when($filtro, fn ($c) => $c->where('infraestructura_id', $filtro))->values();
        // El saldo acumulado parte de lo asignado (más las reasignaciones) del alcance y luego se filtra por tipo.
        $inicial = (int) $balances->when($filtro, fn ($c) => $c->filter(fn ($b) => $b['infraestructura']->id === $filtro))
            ->sum(fn ($b) => $b['asignado'] + $b['reasignado']);
        $movimientos = EstadoCuentaPresupuesto::filas($alcance, $inicial)
            ->when($filtros['tipo'] ?? null, fn ($c, $t) => $c->filter(fn ($f) => $f['mov']->tipo->value === $t));
        // Mayores gastos reales por mantenimiento, dentro de las infraestructuras visibles para la cuenta.
        $mayores = $alcance->filter(fn ($m) => $m->tipo === TipoMovimientoPresupuesto::Gasto && $m->mantenimiento !== null)
            ->groupBy(fn ($m) => $m->mantenimiento->id)
            ->map(fn ($grupo) => ['clave' => (string) $grupo->first()->mantenimiento->id,
                'etiqueta' => $grupo->first()->mantenimiento->codigo.' · '.$grupo->first()->mantenimiento->nombre,
                // Solo se enlaza lo que la cuenta puede abrir; el resto se muestra como texto.
                'url' => $actor->can('view', $grupo->first()->mantenimiento) ? route('mantenimientos.show', $grupo->first()->mantenimiento) : null,
                'valor' => (int) $grupo->sum(fn ($m) => PresupuestoAnual::centavos($m->monto))])
            ->sortByDesc('valor')->take(5)->values()->all();

        return view('presupuestos-anuales.show', [
            'presupuesto' => $presupuesto,
            'balances' => $balances,
            'movimientos' => $movimientos->values(),
            'filtros' => $filtros,
            'totalCentavos' => PresupuestoAnual::centavos($presupuesto->monto_total),
            'noDistribuido' => $cuentas->sinDistribuir($presupuesto),
            'todas' => $visibles === null,
            'mayoresMantenimientos' => $mayores,
            // Proyectos de infraestructura financiados con este presupuesto (los de infraestructura nueva salen del institucional).
            'proyectos' => ProyectoInfraestructura::query()->visiblePara($actor)->where('presupuesto_anual_id', $presupuesto->id)
                ->with(['infraestructura:id,codigo,nombre', 'supervisor:id,name'])->orderBy('codigo')->get(),
        ]);
    }
}
