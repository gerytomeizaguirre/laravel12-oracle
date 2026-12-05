<?php

namespace App\Http\Controllers\Usuarios;

use App\Actions\Seguridad\GestionDosPasos;
use App\Actions\Usuarios\ActualizarUsuario;
use App\Actions\Usuarios\CambiarEstadoUsuario;
use App\Actions\Usuarios\CrearUsuario;
use App\Actions\Usuarios\EnviarAccesoUsuario;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Requests\Usuarios\ActualizarUsuarioSolicitud;
use App\Http\Requests\Usuarios\GuardarUsuarioSolicitud;
use App\Http\Requests\Usuarios\ListarUsuariosSolicitud;
use App\Models\Area;
use App\Models\User;
use App\Queries\Usuarios\HistorialAuditoriaUsuario;
use App\Queries\Usuarios\ListadoUsuarios;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UsuarioController extends Controller
{
    public function index(ListarUsuariosSolicitud $request, ListadoUsuarios $listado): View
    {
        $filtros = $request->filtros();

        return view('usuarios.index', [
            'usuarios' => $listado->paginar($filtros),
            'contadores' => $listado->contadores(),
            'filtros' => $filtros,
            'roles' => Rol::cases(),
            'areas' => Area::query()->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', User::class);

        return view('usuarios.crear', [
            'usuario' => (new User)->forceFill(['activo' => true, 'rol' => Rol::Operador->value]),
            'roles' => Rol::cases(),
            'areas' => $this->opcionesDeArea(null),
        ]);
    }

    /** Áreas activas, más la actual del usuario aunque esté inactiva, para no perderla al editar. */
    private function opcionesDeArea(?int $actual): Collection
    {
        return Area::query()
            ->where(fn ($q) => $q->where('activo', true)->when($actual !== null, fn ($q) => $q->orWhere('id', $actual)))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'activo']);
    }

    public function store(GuardarUsuarioSolicitud $request, CrearUsuario $crear, EnviarAccesoUsuario $enviarAcceso): RedirectResponse
    {
        $usuario = $crear->ejecutar($request->user(), $request->datos());

        if (! $usuario->activo) {
            return redirect()->route('usuarios.show', $usuario)
                ->with('status', 'Usuario registrado como inactivo. Actívalo y envía la invitación cuando deba acceder.');
        }

        // La invitación se genera después de confirmar el alta.
        try {
            $enviarAcceso->ejecutar($request->user(), $usuario);
            $mensaje = 'Usuario registrado. Se envió una invitación de un solo uso para que establezca su contraseña.';
        } catch (ValidationException) {
            $mensaje = 'Usuario registrado, pero no se pudo enviar la invitación. Reenvíala desde esta página.';
        }

        return redirect()->route('usuarios.show', $usuario)->with('status', $mensaje);
    }

    public function show(Request $request, User $usuario, HistorialAuditoriaUsuario $historial): View
    {
        Gate::authorize('view', $usuario);
        $usuario->loadMissing(['creadoPor:id,name', 'area:id,codigo,nombre,activo', 'areasSupervisadas:id,codigo,nombre,activo']);

        return view('usuarios.show', [
            'usuario' => $usuario,
            'rol' => $usuario->rolDefinido(),
            'historial' => $historial->recientes($usuario, lector: $request->user()),
        ]);
    }

    public function edit(User $usuario): View
    {
        Gate::authorize('administrar', $usuario);

        return view('usuarios.editar', [
            'usuario' => $usuario,
            'roles' => Rol::cases(),
            'areas' => $this->opcionesDeArea($usuario->area_id === null ? null : (int) $usuario->area_id),
        ]);
    }

    public function update(ActualizarUsuarioSolicitud $request, User $usuario, ActualizarUsuario $actualizar): RedirectResponse
    {
        $usuario = $actualizar->ejecutar($request->user(), $usuario, $request->datos());

        // Si el administrador se retiró su propio rol, ya no puede volver a esta sección.
        if (! $request->user()->fresh()->can('viewAny', User::class)) {
            return redirect()->route('perfil.edit')->with('status', 'Tu rol fue actualizado. Ya no administras usuarios.');
        }

        return redirect()->route('usuarios.show', $usuario)->with('status', 'Usuario actualizado correctamente.');
    }

    public function activar(Request $request, User $usuario, CambiarEstadoUsuario $cambiar): RedirectResponse
    {
        Gate::authorize('cambiarEstado', $usuario);
        $cambiar->ejecutar($request->user(), $usuario, true);

        return back()->with('status', "La cuenta de {$usuario->name} fue activada.");
    }

    public function desactivar(Request $request, User $usuario, CambiarEstadoUsuario $cambiar): RedirectResponse
    {
        Gate::authorize('cambiarEstado', $usuario);
        $cambiar->ejecutar($request->user(), $usuario, false);

        return back()->with('status', "La cuenta de {$usuario->name} fue desactivada y sus sesiones dejarán de ser válidas.");
    }

    public function enviarAcceso(Request $request, User $usuario, EnviarAccesoUsuario $enviar): RedirectResponse
    {
        Gate::authorize('enviarAcceso', $usuario);
        $accion = $enviar->ejecutar($request->user(), $usuario);

        return back()->with('status', $accion === 'invitacion.enviada'
            ? 'Se envió una nueva invitación de un solo uso.'
            : 'Se envió un enlace temporal para restablecer la contraseña.');
    }

    /** Verificación en 2 pasos (D-35): restablecerla en otra cuenta (pérdida del teléfono), con motivo. */
    public function restablecerDosPasos(Request $request, User $usuario, GestionDosPasos $dosPasos): RedirectResponse
    {
        Gate::authorize('restablecerDosPasos', $usuario);
        $dosPasos->restablecer($request->user(), $usuario, $request->input('motivo_dos_pasos'));

        return back()->with('status', 'Verificación en 2 pasos restablecida: la persona deberá activarla de nuevo.');
    }
}
