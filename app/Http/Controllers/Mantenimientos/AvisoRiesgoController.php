<?php

namespace App\Http\Controllers\Mantenimientos;

use App\Actions\Mantenimientos\GestionAvisosRiesgo;
use App\Http\Controllers\Controller;
use App\Models\AvisoRiesgo;
use App\Models\Mantenimiento;
use App\Queries\Contabilidad\CostoPreventivoCorrectivo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Avisos de riesgo predictivo: el Supervisor del activo programa un mantenimiento predictivo o descarta el aviso. */
class AvisoRiesgoController extends Controller
{
    public function __construct(private GestionAvisosRiesgo $gestion) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Mantenimiento::class);

        $avisos = AvisoRiesgo::query()->visiblePara($request->user())
            ->with(['activo:id,codigo,nombre,activo,infraestructura_id,tipo_activo_id', 'activo.infraestructura:id,codigo,nombre', 'medidor:id,nombre', 'mantenimiento:id,codigo'])
            ->orderByRaw("case estado when 'abierto' then 0 else 1 end")->orderBy('fecha_estimada')->paginate(25);

        // Plan v4: «actuar ahora vs esperar la falla» con el costo promedio de preventivos y correctivos (quien ve importes).
        return view('avisos-riesgo.index', ['avisos' => $avisos, 'costos' => app(CostoPreventivoCorrectivo::class)->para($request->user(),
            $avisos->getCollection()->where('estado', AvisoRiesgo::ABIERTO)->pluck('activo')->filter()->unique('id')->values())]);
    }

    public function evaluar(Request $request): RedirectResponse
    {
        $evaluados = $this->gestion->evaluarAlcance($request->user());

        return back()->with('status', $evaluados === 0
            ? 'No hay medidores con umbral para evaluar. Registra un medidor con umbral máximo o mínimo en el activo.'
            : ($evaluados === 1 ? 'Se evaluó 1 medidor.' : "Se evaluaron {$evaluados} medidores.").' Los avisos abiertos aparecen en esta lista.');
    }

    public function programar(Request $request, AvisoRiesgo $aviso): RedirectResponse
    {
        $v = $request->validate(['fecha_programada' => ['required', 'date_format:Y-m-d'], 'responsable_id' => ['nullable', 'integer']]);
        $m = $this->gestion->programar($request->user(), $aviso, $v['fecha_programada'], isset($v['responsable_id']) ? (int) $v['responsable_id'] : null);

        return redirect()->route('mantenimientos.show', $m)->with('status', 'Mantenimiento predictivo '.$m->codigo.' programado desde el aviso '.$aviso->codigo.'.');
    }

    public function descartar(Request $request, AvisoRiesgo $aviso): RedirectResponse
    {
        $v = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:1000']]);
        $this->gestion->descartar($request->user(), $aviso, $v['motivo']);

        return back()->with('status', 'Aviso descartado.');
    }
}
