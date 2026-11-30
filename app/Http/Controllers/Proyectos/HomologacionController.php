<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\GestionHomologaciones;
use App\Http\Controllers\Controller;
use App\Models\Proveedor;
use App\Models\SolicitudHomologacion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class HomologacionController extends Controller
{
    public function solicitar(Request $request, Proveedor $proveedor, GestionHomologaciones $gestion): RedirectResponse
    {
        Gate::authorize('solicitarHomologacion', $proveedor);
        $gestion->solicitar($request->user(), $proveedor, $request->all());

        return redirect()->route('proveedores.show', $proveedor)->with('status', 'Solicitud de homologación presentada.');
    }

    public function decidir(Request $request, Proveedor $proveedor, SolicitudHomologacion $solicitud,
        GestionHomologaciones $gestion): RedirectResponse
    {
        abort_unless((int) $solicitud->proveedor_id === (int) $proveedor->id, 404);
        Gate::authorize('decidirHomologacion', $proveedor);
        $gestion->decidir($request->user(), $solicitud, $request->all());

        return redirect()->route('proveedores.show', $proveedor)->with('status', 'Decisión de homologación registrada.');
    }
}
