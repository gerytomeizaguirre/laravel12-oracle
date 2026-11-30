<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\GestionarDesignacionContractual;
use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\DesignacionContractual;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DesignacionContractualController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->tienePermiso('usuarios.administrar'), 403);

        return view('contratos.designaciones', [
            'designaciones' => DesignacionContractual::query()->with('eventos')->orderByDesc('id')->paginate(20),
            'supervisores' => User::query()->where('activo', true)->where('rol', 'supervisor')->orderBy('name')->get(['id', 'name']),
            'areas' => Area::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre']),
            'procesos' => Proceso::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre', 'area_id']),
        ]);
    }

    public function store(Request $request, GestionarDesignacionContractual $gestion): RedirectResponse
    {
        $gestion->designar($request->user(), $request->all());

        return redirect()->route('designaciones-contractuales.index')->with('status', 'Designación registrada.');
    }

    public function revocar(Request $request, DesignacionContractual $designacion, GestionarDesignacionContractual $gestion): RedirectResponse
    {
        $gestion->revocar($request->user(), $designacion, (string) $request->input('motivo'));

        return redirect()->route('designaciones-contractuales.index')->with('status', 'Designación revocada.');
    }
}
