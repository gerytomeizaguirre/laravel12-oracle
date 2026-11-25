<?php

namespace App\Http\Controllers\Mantenimiento;

use App\Actions\Mantenimiento\GuardarIntervencion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Mantenimiento\GuardarIntervencionSolicitud;
use App\Models\Operacion;
use App\Queries\Mantenimiento\OpcionesIntervencion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** M6.3: registro y corrección de la intervención técnica de una orden de trabajo. */
class IntervencionController extends Controller
{
    public function create(Operacion $operacion, OpcionesIntervencion $opciones): View|RedirectResponse
    {
        Gate::authorize('registrarIntervencion', $operacion);
        if ($operacion->intervencion()->exists()) {
            return redirect()->route('operaciones.intervencion.edit', $operacion);
        }

        return view('mantenimiento.intervenciones.formulario', [
            'operacion' => $operacion->load(['activo:id,codigo,nombre,activo', 'ocurrenciaPreventiva.plan:id,codigo', 'ordenCorrectiva']),
            'intervencion' => null,
            ...$opciones->consultar($operacion),
        ]);
    }

    public function store(GuardarIntervencionSolicitud $request, Operacion $operacion, GuardarIntervencion $guardar): RedirectResponse
    {
        $guardar->ejecutar($request->user(), $operacion, $request->validated(), false);

        return redirect()->to(route('operaciones.show', $operacion).'#intervencion')->with('status', 'Intervención registrada. Forma parte del trabajo que certifica la recepción técnica.');
    }

    public function edit(Operacion $operacion, OpcionesIntervencion $opciones): View|RedirectResponse
    {
        Gate::authorize('registrarIntervencion', $operacion);
        $intervencion = $operacion->intervencion()->first();
        if ($intervencion === null) {
            return redirect()->route('operaciones.intervencion.create', $operacion);
        }

        return view('mantenimiento.intervenciones.formulario', [
            'operacion' => $operacion->load(['activo:id,codigo,nombre,activo', 'ocurrenciaPreventiva.plan:id,codigo', 'ordenCorrectiva']),
            'intervencion' => $intervencion,
            ...$opciones->consultar($operacion, $intervencion),
        ]);
    }

    public function update(GuardarIntervencionSolicitud $request, Operacion $operacion, GuardarIntervencion $guardar): RedirectResponse
    {
        $intervencion = $guardar->ejecutar($request->user(), $operacion, $request->validated(), true);

        return redirect()->to(route('operaciones.show', $operacion).'#intervencion')
            ->with('status', "Intervención corregida (revisión {$intervencion->revision}). La versión anterior se conserva en su historial.");
    }
}
