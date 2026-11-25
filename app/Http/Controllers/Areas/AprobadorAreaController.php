<?php

namespace App\Http\Controllers\Areas;

use App\Actions\Areas\GestionarAprobadorArea;
use App\Http\Controllers\Controller;
use App\Http\Requests\Areas\DesignarAprobadorSolicitud;
use App\Models\Area;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** M5.3: designación y revocación de aprobadores técnicos de órdenes del área (solo Administrador). */
class AprobadorAreaController extends Controller
{
    public function store(DesignarAprobadorSolicitud $request, Area $area, GestionarAprobadorArea $gestionar): RedirectResponse
    {
        $gestionar->designar($request->user(), $area, $request->usuarioId());

        return redirect()->to(route('areas.show', $area).'#aprobadores')->with('status', 'Aprobador técnico designado.');
    }

    public function revocar(Request $request, Area $area, User $usuario, GestionarAprobadorArea $gestionar): RedirectResponse
    {
        Gate::authorize('gestionarAprobadores', $area);
        $gestionar->revocar($request->user(), $area, $usuario);

        return redirect()->to(route('areas.show', $area).'#aprobadores')->with('status', 'Designación de aprobador revocada; se conserva en el historial.');
    }
}
