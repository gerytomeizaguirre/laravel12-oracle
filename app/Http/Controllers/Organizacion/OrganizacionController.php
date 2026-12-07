<?php

namespace App\Http\Controllers\Organizacion;

use App\Actions\Organizacion\GestionOrganizacion;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\InfraestructuraCritica;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Organización por infraestructura (ajuste del asesor): el Administrador asigna los Supervisores de cada
 * infraestructura (pueden ser varios) y las infraestructuras de cada operador. Las reglas y la auditoría viven en
 * GestionOrganizacion.
 */
class OrganizacionController extends Controller
{
    public function index(Request $request): View
    {
        $actor = $request->user();
        abort_unless($actor->activo && $actor->rol === Rol::Administrador->value, 403);

        return view('organizacion.index', [
            'infraestructuras' => InfraestructuraCritica::query()->with([
                'supervisores' => fn ($q) => $q->select(['users.id', 'users.name']),
                'operadores' => fn ($q) => $q->orderBy('name')->select(['users.id', 'users.name']),
            ])->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'estado']),
            'supervisores' => User::query()->where('rol', Rol::Supervisor->value)->where('activo', true)->orderBy('name')->get(['id', 'name']),
            'operadores' => User::query()->where('rol', Rol::Operador->value)->where('activo', true)->with('infraestructuras:id,codigo,nombre')
                ->orderBy('name')->get(['id', 'name']),
            'esAdmin' => true,
        ]);
    }

    public function supervisores(Request $request, InfraestructuraCritica $infraestructura, GestionOrganizacion $gestion): RedirectResponse
    {
        $datos = $request->validate(['supervisores' => ['nullable', 'array', 'max:50'], 'supervisores.*' => ['integer', 'min:1']]);
        $gestion->asignarSupervisores($request->user(), $infraestructura, array_map('intval', $datos['supervisores'] ?? []));

        return back()->with('status', "Supervisores de {$infraestructura->codigo} actualizados.");
    }

    public function infraestructurasOperador(Request $request, User $usuario, GestionOrganizacion $gestion): RedirectResponse
    {
        $datos = $request->validate(['infraestructuras' => ['nullable', 'array', 'max:100'], 'infraestructuras.*' => ['integer', 'min:1']]);
        $gestion->asignarInfraestructuras($request->user(), $usuario, array_map('intval', $datos['infraestructuras'] ?? []));

        return back()->with('status', "Infraestructuras de {$usuario->name} actualizadas.");
    }
}
