<?php

namespace App\Http\Controllers\Finanzas;

use App\Actions\Finanzas\GestionFinanzas;
use App\Enums\EstadoInfraestructura;
use App\Http\Controllers\Controller;
use App\Models\AsignacionPresupuestoInfraestructura;
use App\Models\InfraestructuraCritica;
use App\Models\PresupuestoAnual;
use App\Models\ReasignacionPresupuesto;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Zona;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Finanzas por infraestructura: distribución, estado de cuenta, reasignaciones y cierre anual (versión reducida). */
class FinanzasController extends Controller
{
    public function __construct(private GestionFinanzas $gestion) {}

    public function index(Request $request, EstadoCuentaInfraestructura $cuentas): View
    {
        Gate::authorize('finanzas.ver');
        $actor = $request->user();
        $presupuestos = PresupuestoAnual::query()->with('moneda')->orderByDesc('anio')->get();
        // Por defecto, el ejercicio del año en curso (no el más reciente: puede existir ya el del año próximo).
        $anioActual = (int) now(Zona::ZONA)->year;
        $presupuesto = $presupuestos->firstWhere('id', $request->integer('presupuesto'))
            ?? $presupuestos->firstWhere('anio', $anioActual) ?? $presupuestos->first();
        $todas = $actor->can('finanzas.gestionar');
        $infraestructuras = InfraestructuraCritica::query()->where('estado', '!=', EstadoInfraestructura::DadaDeBaja->value)
            ->when(! $todas, fn ($q) => $q->whereIn('id', app(AlcanceInfraestructura::class)->gestionadas($actor) ?: [0]))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre']);

        return view('finanzas.index', [
            'presupuestos' => $presupuestos, 'presupuesto' => $presupuesto, 'infraestructuras' => $infraestructuras,
            'cuentas' => $presupuesto ? $infraestructuras->mapWithKeys(fn ($i) => [$i->id => $cuentas->calcular($presupuesto, $i->id)]) : collect(),
            'devoluciones' => $presupuesto ? AsignacionPresupuestoInfraestructura::query()->where('presupuesto_anual_id', $presupuesto->id)->pluck('saldo_devuelto', 'infraestructura_id') : collect(),
            'sinDistribuir' => $presupuesto ? $cuentas->sinDistribuir($presupuesto) : 0,
            'reasignaciones' => $presupuesto ? ReasignacionPresupuesto::query()->where('presupuesto_anual_id', $presupuesto->id)
                ->when(! $todas, fn ($q) => $q->where(fn ($w) => $w->whereIn('origen_infraestructura_id', $infraestructuras->pluck('id'))
                    ->orWhereIn('destino_infraestructura_id', $infraestructuras->pluck('id'))))
                ->with(['origen:id,codigo', 'destino:id,codigo'])->orderByDesc('id')->get() : collect(),
            'gestiona' => $actor->can('finanzas.gestionar'),
        ]);
    }

    public function distribuir(Request $request, PresupuestoAnual $presupuesto): RedirectResponse
    {
        $v = $request->validate(['infraestructura_id' => ['required', 'integer'], 'monto' => ['required', 'string', 'max:20']]);
        $this->gestion->distribuir($request->user(), $presupuesto, (int) $v['infraestructura_id'], $v['monto']);

        return back()->with('status', 'Distribución guardada.');
    }

    public function proponer(Request $request, PresupuestoAnual $presupuesto): RedirectResponse
    {
        $v = $request->validate(['origen_infraestructura_id' => ['required', 'integer'], 'destino_infraestructura_id' => ['required', 'integer'],
            'monto' => ['required', 'string', 'max:20'], 'motivo' => ['required', 'string', 'max:1000']]);
        $r = $this->gestion->proponer($request->user(), $presupuesto, (int) $v['origen_infraestructura_id'], (int) $v['destino_infraestructura_id'], $v['monto'], $v['motivo']);

        return back()->with('status', 'Reasignación '.$r->codigo.' propuesta al Supervisor de origen.');
    }

    public function decidir(Request $request, ReasignacionPresupuesto $reasignacion): RedirectResponse
    {
        $v = $request->validate(['monto_aprobado' => ['required', 'string', 'max:20'], 'motivo_decision' => ['nullable', 'string', 'max:1000']]);
        $r = $this->gestion->decidir($request->user(), $reasignacion, $v['monto_aprobado'], $v['motivo_decision'] ?? null);

        return back()->with('status', 'Reasignación '.mb_strtolower($r->estado->etiqueta()).'.');
    }

    public function ejecutar(Request $request, ReasignacionPresupuesto $reasignacion): RedirectResponse
    {
        $this->gestion->ejecutar($request->user(), $reasignacion);

        return back()->with('status', 'Reasignación ejecutada.');
    }

    public function cierre(Request $request, PresupuestoAnual $presupuesto): RedirectResponse
    {
        $p = $this->gestion->avanzarCierre($request->user(), $presupuesto);

        return back()->with('status', $p->estado === 'cerrado' ? 'Ejercicio cerrado: los saldos volvieron al presupuesto institucional.' : 'Ejercicio en cierre.');
    }
}
