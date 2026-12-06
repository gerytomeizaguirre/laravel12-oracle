<?php

namespace App\Http\Controllers\Organizacion;

use App\Actions\Organizacion\GestionOrganizacion;
use App\Actions\Organizacion\GestionSustituciones;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\InfraestructuraCritica;
use App\Models\SustitucionSupervisor;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Versión reducida, etapa 1b: organización por infraestructura. El Administrador designa al Supervisor responsable,
 * la infraestructura base de cada operador, el Supervisor financiero y las sustituciones temporales; el Auditor consulta.
 * Las reglas y la auditoría viven en las acciones (GestionOrganizacion, GestionSustituciones).
 */
class OrganizacionController extends Controller
{
    public function index(Request $request, AlcanceInfraestructura $alcance): View
    {
        $actor = $request->user();
        abort_unless($actor->activo && in_array($actor->rol, [Rol::Administrador->value, Rol::Auditor->value], true), 403);

        return view('organizacion.index', [
            'infraestructuras' => InfraestructuraCritica::query()->with(['supervisor:id,name', 'operadores' => fn ($q) => $q->orderBy('name')->select(['id', 'name', 'infraestructura_base_id'])])
                ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'estado', 'supervisor_id']),
            'sustituciones' => SustitucionSupervisor::query()->with(['infraestructura:id,codigo,nombre', 'titular:id,name', 'sustituto:id,name'])
                ->orderByDesc('inicio')->limit(50)->get(),
            'supervisores' => User::query()->where('rol', Rol::Supervisor->value)->where('activo', true)->orderBy('name')->get(['id', 'name', 'email', 'supervisor_financiero']),
            'operadores' => User::query()->where('rol', Rol::Operador->value)->where('activo', true)->with('infraestructuraBase:id,codigo,nombre')
                ->orderBy('name')->get(['id', 'name', 'infraestructura_base_id']),
            'esAdmin' => $actor->rol === Rol::Administrador->value,
            'alcance' => $alcance,
        ]);
    }

    public function responsable(Request $request, InfraestructuraCritica $infraestructura, GestionOrganizacion $gestion): RedirectResponse
    {
        $datos = $request->validate(['supervisor_id' => ['required', 'integer', 'min:1']]);
        $gestion->designarSupervisor($request->user(), $infraestructura, (int) $datos['supervisor_id']);

        return back()->with('status', "Responsable de {$infraestructura->codigo} actualizado.");
    }

    public function base(Request $request, User $usuario, GestionOrganizacion $gestion): RedirectResponse
    {
        $datos = $request->validate(['infraestructura_base_id' => ['nullable', 'integer', 'min:1']]);
        $gestion->asignarBase($request->user(), $usuario, isset($datos['infraestructura_base_id']) ? (int) $datos['infraestructura_base_id'] : null);

        return back()->with('status', "Infraestructura base de {$usuario->name} actualizada.");
    }

    public function financiero(Request $request, User $usuario, GestionOrganizacion $gestion): RedirectResponse
    {
        $datos = $request->validate(['designar' => ['required', 'boolean']]);
        $gestion->designarFinanciero($request->user(), $usuario, (bool) $datos['designar']);

        return back()->with('status', $datos['designar'] ? "{$usuario->name} es ahora Supervisor financiero." : "{$usuario->name} dejó de ser Supervisor financiero.");
    }

    public function sustituir(Request $request, GestionSustituciones $gestion): RedirectResponse
    {
        $datos = $request->validate([
            'infraestructura_id' => ['required', 'integer', 'min:1'], 'sustituto_id' => ['required', 'integer', 'min:1'], 'inicio' => ['required', 'date'], 'fin' => ['required', 'date'],
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $infraestructura = InfraestructuraCritica::query()->findOrFail($datos['infraestructura_id']);
        $gestion->designar($request->user(), $infraestructura, (int) $datos['sustituto_id'], $datos['inicio'], $datos['fin'], $datos['motivo']);

        return back()->with('status', "Sustitución de {$infraestructura->codigo} registrada.");
    }

    public function prorrogar(Request $request, SustitucionSupervisor $sustitucion, GestionSustituciones $gestion): RedirectResponse
    {
        $datos = $request->validate(['fin' => ['required', 'date']]);
        $gestion->prorrogar($request->user(), $sustitucion, $datos['fin']);

        return back()->with('status', 'Sustitución prorrogada.');
    }

    public function terminar(Request $request, SustitucionSupervisor $sustitucion, GestionSustituciones $gestion): RedirectResponse
    {
        $datos = $request->validate(['motivo_termino' => ['required', 'string', 'min:5', 'max:500']]);
        $gestion->terminar($request->user(), $sustitucion, $datos['motivo_termino']);

        return back()->with('status', 'Sustitución terminada: las facultades vuelven al titular.');
    }
}
