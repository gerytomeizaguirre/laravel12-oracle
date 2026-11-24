<?php

namespace App\Http\Controllers\Procesos;

use App\Actions\Procesos\CambiarAcceso;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Requests\Procesos\AccesoProcesoSolicitud;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class AccesoProcesoController extends Controller
{
    public function index(AccesoProcesoSolicitud $request, Proceso $proceso): View
    {
        $q = trim($request->validated('q') ?? '');
        $usuarios = User::query()->whereIn('rol', Rol::valores())->where('rol', '!=', Rol::Administrador->value)
            ->when($q !== '', fn ($consulta) => $consulta->whereLike('name', '%'.$q.'%'))
            ->with(['procesos' => fn ($consulta) => $consulta->where('procesos.id', $proceso->id)])
            ->orderBy('name')->orderBy('id')->paginate(15, ['id', 'name', 'rol', 'activo'])->withQueryString();

        return view('procesos.accesos', compact('proceso', 'usuarios', 'q'));
    }

    public function store(AccesoProcesoSolicitud $request, Proceso $proceso, CambiarAcceso $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $proceso, User::query()->findOrFail($request->validated('usuario_id')), true);

        return back()->with('status', 'Acceso explícito concedido.');
    }

    public function revocar(Request $request, Proceso $proceso, User $usuario, CambiarAcceso $cambiar): RedirectResponse
    {
        Gate::authorize('update', $proceso);
        $cambiar->ejecutar($request->user(), $proceso, $usuario, false);

        return back()->with('status', 'Acceso revocado. Se conserva su registro.');
    }
}
