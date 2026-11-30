<?php

namespace App\Http\Controllers\Presupuestos;

use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Http\Controllers\Controller;
use App\Http\Requests\Presupuestos\DesignarEconomicaSolicitud;
use App\Http\Requests\Presupuestos\RevocarDesignacionEconomicaSolicitud;
use App\Models\Area;
use App\Models\DesignacionEconomica;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DesignacionEconomicaController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->tienePermiso('usuarios.administrar'), 403);

        return view('presupuestos.designaciones', [
            'designaciones' => DesignacionEconomica::query()->with(['usuario', 'eventos'])->orderByDesc('id')->paginate(20),
            'usuarios' => User::query()->where('activo', true)->where('rol', 'supervisor')->orderBy('name')->get(['id', 'name']),
            'areas' => Area::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre']),
            'procesos' => Proceso::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre', 'area_id']),
        ]);
    }

    public function store(DesignarEconomicaSolicitud $request, GestionarDesignacionEconomica $gestionar): RedirectResponse
    {
        $gestionar->designar($request->user(), $request->validated());

        return redirect()->route('designaciones-economicas.index')->with('status', 'Designación registrada con historial.');
    }

    public function revocar(RevocarDesignacionEconomicaSolicitud $request, DesignacionEconomica $designacion, GestionarDesignacionEconomica $gestionar): RedirectResponse
    {
        $gestionar->revocar($request->user(), $designacion, $request->validated('motivo'));

        return redirect()->route('designaciones-economicas.index')->with('status', 'Designación revocada; se conserva el historial.');
    }
}
