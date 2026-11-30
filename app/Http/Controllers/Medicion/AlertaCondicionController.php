<?php

namespace App\Http\Controllers\Medicion;

use App\Actions\Medicion\GestionarAlertaCondicion;
use App\Enums\EstadoAlertaCondicion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Medicion\AnotarAlertaSolicitud;
use App\Http\Requests\Medicion\DecidirAlertaSolicitud;
use App\Models\Activo;
use App\Models\AlertaCondicion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Fase 4 (D-08 §3.3): alertas internas de condición. Solo los activos visibles para la cuenta. */
class AlertaCondicionController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', AlertaCondicion::class);
        $filtros = $request->validate(['estado' => ['nullable', Rule::enum(EstadoAlertaCondicion::class)]]);
        $estado = $filtros['estado'] ?? EstadoAlertaCondicion::Abierta->value;
        $alertas = AlertaCondicion::query()->whereIn('activo_id', Activo::query()->visiblePara($request->user())->select('id'))
            ->where('estado', $estado)->with(['variable', 'activoMedido:id,codigo,nombre', 'medidor:id,nombre'])
            ->orderByDesc('id')->paginate(20)->withQueryString();

        return view('medicion.alertas.index', ['alertas' => $alertas, 'estado' => $estado]);
    }

    public function show(AlertaCondicion $alerta): View
    {
        Gate::authorize('view', $alerta);
        $alerta->load(['variable', 'activoMedido:id,codigo,nombre', 'medidor', 'lectura', 'decididaPor:id,name', 'seguimientos.autor:id,name', 'ticket:id,codigo', 'operacion:id,codigo']);

        return view('medicion.alertas.show', ['alerta' => $alerta]);
    }

    public function anotar(AnotarAlertaSolicitud $request, AlertaCondicion $alerta, GestionarAlertaCondicion $gestion): RedirectResponse
    {
        $gestion->anotar($request->user(), $alerta, $request->validated('texto'));

        return redirect()->route('alertas-condicion.show', $alerta)->with('status', 'Nota de seguimiento registrada.');
    }

    public function decidir(DecidirAlertaSolicitud $request, AlertaCondicion $alerta, GestionarAlertaCondicion $gestion): RedirectResponse
    {
        $gestion->decidir($request->user(), $alerta, $request->validated('decision'), $request->validated('motivo'), $request->validated('vinculo_id'));

        return redirect()->route('alertas-condicion.show', $alerta)->with('status', 'Decisión registrada. No se creó trabajo automáticamente.');
    }
}
