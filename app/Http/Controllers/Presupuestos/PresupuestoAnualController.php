<?php

namespace App\Http\Controllers\Presupuestos;

use App\Actions\Presupuestos\GestionPresupuestoAnual;
use App\Enums\TipoMovimientoPresupuesto;
use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Moneda;
use App\Models\PresupuestoAnual;
use App\Policies\PresupuestoAnualPolicy;
use App\Support\Presupuestos\EstadoCuentaPresupuesto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Presupuesto anual: total, distribución porcentual por áreas, balances y estado de cuenta. */
class PresupuestoAnualController extends Controller
{
    public function __construct(private GestionPresupuestoAnual $gestion) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', PresupuestoAnual::class);

        return view('presupuestos-anuales.index', [
            'presupuestos' => PresupuestoAnual::query()->with(['moneda', 'asignaciones', 'movimientos'])->orderByDesc('anio')->get(),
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

        return redirect()->route('presupuestos-anuales.show', $presupuesto)->with('status', 'Presupuesto '.$presupuesto->anio.' creado. Distribuye ahora los porcentajes por área.');
    }

    public function show(Request $request, PresupuestoAnual $presupuesto): View
    {
        Gate::authorize('view', $presupuesto);
        $actor = $request->user();
        $presupuesto->load(['moneda', 'asignaciones.area:id,codigo,nombre', 'historial.area:id,nombre', 'historial.registradoPor:id,name']);
        $presupuesto->load(['movimientos' => fn ($q) => $q->orderBy('fecha')->orderBy('id'),
            'movimientos.area:id,nombre', 'movimientos.mantenimiento:id,codigo,nombre', 'movimientos.proyecto:id,codigo,operacion_id,coordinador_id', 'movimientos.proyecto.operacion', 'movimientos.moneda', 'movimientos.ordenCompra:id,codigo,area_id,proceso_id,solicitud_compra_id']);
        $visibles = PresupuestoAnualPolicy::areasVisibles($actor);
        $filtros = $request->validate([
            'area' => ['nullable', 'integer', 'min:1'],
            'tipo' => ['nullable', Rule::enum(TipoMovimientoPresupuesto::class)],
        ]);
        $areaFiltro = isset($filtros['area']) && ($visibles === null || in_array((int) $filtros['area'], $visibles, true)) ? (int) $filtros['area'] : null;
        $balances = $presupuesto->asignaciones->filter(fn ($a) => $visibles === null || in_array((int) $a->area_id, $visibles, true))
            ->map(fn ($a) => ['asignacion' => $a, 'monto' => $presupuesto->montoArea($a)] + $presupuesto->balanceArea((int) $a->area_id))->values();
        $alcance = $presupuesto->movimientos
            ->filter(fn ($m) => $visibles === null || in_array((int) $m->area_id, $visibles, true))
            ->when($areaFiltro, fn ($c) => $c->where('area_id', $areaFiltro))->values();
        // Fase 1 (G): el saldo acumulado se calcula sobre todos los movimientos del alcance y luego se filtra por tipo.
        $movimientos = EstadoCuentaPresupuesto::filas($alcance)
            ->when($filtros['tipo'] ?? null, fn ($c, $t) => $c->filter(fn ($f) => $f['mov']->tipo->value === $t));
        $sinConciliar = EstadoCuentaPresupuesto::areasSinConciliar($presupuesto->movimientos, $balances);
        // Fase 2 (H.11): mayores gastos reales (solo movimientos de tipo gasto; ni compromisos ni pagos de M10) por
        // mantenimiento y por proyecto, dentro de las áreas visibles para la cuenta.
        $gastosVisibles = $presupuesto->movimientos
            ->filter(fn ($m) => $m->tipo === TipoMovimientoPresupuesto::Gasto && ($visibles === null || in_array((int) $m->area_id, $visibles, true)));
        $mayores = fn (string $relacion, callable $etiqueta, ?string $ruta) => $gastosVisibles->filter(fn ($m) => $m->{$relacion} !== null)
            ->groupBy(fn ($m) => $m->{$relacion}->id)
            ->map(fn ($grupo) => ['clave' => (string) $grupo->first()->{$relacion}->id, 'etiqueta' => $etiqueta($grupo->first()->{$relacion}),
                // Solo se enlaza lo que la cuenta puede abrir; el resto se muestra como texto.
                'url' => $ruta !== null && $actor->can('view', $grupo->first()->{$relacion}) ? route($ruta, $grupo->first()->{$relacion}) : null, 'valor' => (int) $grupo->sum(fn ($m) => PresupuestoAnual::centavos($m->monto))])
            ->sortByDesc('valor')->take(5)->values()->all();
        $totalCentavos = PresupuestoAnual::centavos($presupuesto->monto_total);
        $distribuido = (int) $presupuesto->asignaciones->sum(fn ($a) => $presupuesto->montoArea($a));

        return view('presupuestos-anuales.show', [
            'presupuesto' => $presupuesto,
            'balances' => $balances,
            'movimientos' => $movimientos->values(),
            'sinConciliar' => $sinConciliar,
            'filtros' => $filtros,
            'areas' => Area::query()->where('activo', true)->orderBy('nombre')->get(['id', 'codigo', 'nombre']),
            'totalCentavos' => $totalCentavos,
            // Los retiros de asignación (reasignaciones negativas sin contrapartida) vuelven al saldo institucional.
            'noDistribuido' => $totalCentavos - $distribuido - (int) $presupuesto->movimientos->where('tipo', TipoMovimientoPresupuesto::Reasignacion)
                ->sum(fn ($m) => PresupuestoAnual::centavos($m->monto)),
            'todasLasAreas' => $visibles === null,
            'mayoresMantenimientos' => $mayores('mantenimiento', fn ($m) => $m->codigo.' · '.$m->nombre, 'mantenimientos.show'),
            'mayoresProyectos' => $mayores('proyecto', fn ($p) => 'Proyecto '.$p->codigo, null),
        ]);
    }

    public function distribuir(Request $request, PresupuestoAnual $presupuesto): RedirectResponse
    {
        Gate::authorize('update', $presupuesto);
        $v = $request->validateWithBag('distribucion', [
            'porcentajes' => ['required', 'array'], 'porcentajes.*' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);
        $this->gestion->distribuir($request->user(), $presupuesto, $v['porcentajes'], $v['motivo'] ?? null);

        return back()->with('status', 'Distribución guardada. El historial conserva cada cambio.');
    }

    public function reasignar(Request $request, PresupuestoAnual $presupuesto): RedirectResponse
    {
        Gate::authorize('update', $presupuesto);
        $v = $request->validateWithBag('reasignacion', [
            'desde' => ['required', 'integer', 'min:1'], 'hacia' => ['required', 'integer', 'min:1', 'different:desde'],
            'monto' => ['required', 'numeric', 'min:0.01'], 'motivo' => ['required', 'string', 'min:5', 'max:300'],
        ]);
        $this->gestion->reasignar($request->user(), $presupuesto, (int) $v['desde'], (int) $v['hacia'], (string) $v['monto'], $v['motivo']);

        return back()->with('status', 'Reasignación registrada.');
    }

    public function retirar(Request $request, PresupuestoAnual $presupuesto): RedirectResponse
    {
        Gate::authorize('update', $presupuesto);
        $v = $request->validateWithBag('retiro', [
            'area_id' => ['required', 'integer', 'min:1'], 'monto' => ['required', 'numeric', 'min:0.01'],
            'motivo' => ['required', 'string', 'min:5', 'max:300'],
        ]);
        try {
            $this->gestion->retirar($request->user(), $presupuesto, (int) $v['area_id'], (string) $v['monto'], $v['motivo']);
        } catch (ValidationException $e) {
            throw $e->errorBag('retiro'); // el aviso se muestra en la ventana del área
        }

        return back()->with('status', 'Asignación reducida. El monto vuelve al saldo institucional; gastos, compromisos e historial se conservan.');
    }
}
