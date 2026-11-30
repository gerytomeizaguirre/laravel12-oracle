<?php

namespace App\Http\Controllers\Medicion;

use App\Actions\Medicion\GuardarVariableMedicion;
use App\Enums\TipoVariableMedicion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Medicion\GuardarVariableMedicionSolicitud;
use App\Models\VariableMedicion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** D-03 §2.2: catálogo de variables y unidades de medición (solo Administrador). */
class VariableMedicionController extends Controller
{
    public function index(): View
    {
        return view('medicion.variables.index', ['variables' => VariableMedicion::query()->withCount('medidores')->orderBy('tipo')->orderBy('nombre')->get()]);
    }

    public function create(): View
    {
        Gate::authorize('create', VariableMedicion::class);

        return view('medicion.variables.formulario', ['variable' => (new VariableMedicion)->forceFill(['tipo' => TipoVariableMedicion::Condicion, 'decimales' => 1]), 'enUso' => false]);
    }

    public function store(GuardarVariableMedicionSolicitud $request, GuardarVariableMedicion $guardar): RedirectResponse
    {
        $variable = $guardar->ejecutar($request->user(), $request->validated());

        return redirect()->route('variables-medicion.index')->with('status', "Variable «{$variable->nombre}» registrada.");
    }

    public function edit(VariableMedicion $variable): View
    {
        Gate::authorize('update', $variable);

        return view('medicion.variables.formulario', ['variable' => $variable, 'enUso' => $variable->enUso()]);
    }

    public function update(GuardarVariableMedicionSolicitud $request, VariableMedicion $variable, GuardarVariableMedicion $guardar): RedirectResponse
    {
        $guardar->ejecutar($request->user(), $request->validated(), $variable);

        return redirect()->route('variables-medicion.index')->with('status', 'Variable actualizada.');
    }

    public function activar(Request $request, VariableMedicion $variable, GuardarVariableMedicion $guardar): RedirectResponse
    {
        $guardar->cambiarEstado($request->user(), $variable, true);

        return redirect()->route('variables-medicion.index')->with('status', 'Variable activada.');
    }

    public function desactivar(Request $request, VariableMedicion $variable, GuardarVariableMedicion $guardar): RedirectResponse
    {
        $guardar->cambiarEstado($request->user(), $variable, false);

        return redirect()->route('variables-medicion.index')->with('status', 'Variable desactivada: no admite medidores ni lecturas nuevas; su historial se conserva.');
    }
}
