<?php

namespace App\Http\Controllers\Activos;

use App\Actions\Activos\GestionarIndisponibilidad;
use App\Http\Controllers\Controller;
use App\Http\Requests\Activos\AbrirIndisponibilidadSolicitud;
use App\Http\Requests\Activos\CerrarIndisponibilidadSolicitud;
use App\Http\Requests\Activos\CorregirIndisponibilidadSolicitud;
use App\Models\Activo;
use App\Models\PeriodoIndisponibilidad;
use App\Queries\Activos\ResumenIndisponibilidad;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class IndisponibilidadController extends Controller
{
    public function index(Request $request, Activo $activo, ResumenIndisponibilidad $resumen): View
    {
        Gate::authorize('view', $activo);

        return view('activos.indisponibilidad', [
            'activo' => $activo,
            'periodos' => $activo->periodosIndisponibilidad()->with(['registradoPor:id,name', 'restablecidoPor:id,name', 'correcciones',
                // B-26: intervenciones vinculadas con el código de su orden (el enlace respeta la Policy de la orden).
                'intervenciones' => fn ($q) => $q->with('operacion')->orderBy('id')])
                ->orderByDesc('inicio_real_at')->paginate(15),
            'abierto' => $activo->periodosIndisponibilidad()->whereNull('fin_real_at')->first(),
            'resumen' => $resumen->calcular($activo),
        ]);
    }

    public function store(AbrirIndisponibilidadSolicitud $request, Activo $activo, GestionarIndisponibilidad $gestion): RedirectResponse
    {
        $gestion->abrir($request->user(), $activo, $request->validated());

        return redirect()->route('activos.indisponibilidad.index', $activo)->with('status', 'Período de indisponibilidad abierto.');
    }

    public function cerrar(CerrarIndisponibilidadSolicitud $request, Activo $activo, PeriodoIndisponibilidad $periodo,
        GestionarIndisponibilidad $gestion): RedirectResponse
    {
        $gestion->cerrar($request->user(), $activo, $periodo, $request->validated('token_cierre'));

        return redirect()->route('activos.indisponibilidad.index', $activo)->with('status', 'Restablecimiento registrado.');
    }

    public function corregir(CorregirIndisponibilidadSolicitud $request, Activo $activo, PeriodoIndisponibilidad $periodo,
        GestionarIndisponibilidad $gestion): RedirectResponse
    {
        $gestion->corregir($request->user(), $activo, $periodo, $request->validated());

        return redirect()->route('activos.indisponibilidad.index', $activo)->with('status', 'Corrección registrada en el historial.');
    }
}
