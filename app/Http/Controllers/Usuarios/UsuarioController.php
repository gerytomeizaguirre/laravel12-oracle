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
use App\Models\User;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Queries\Contabilidad\ResumenSueldos;
use App\Queries\Usuarios\HistorialAuditoriaUsuario;
use App\Queries\Usuarios\ListadoUsuarios;
use App\Support\Contabilidad\AlcanceCostos;
use App\Support\Contabilidad\Importe;
use App\Support\Contabilidad\Jornada;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', User::class);

        return view('usuarios.crear', [
            'usuario' => (new User)->forceFill(['activo' => true, 'rol' => Rol::Operador->value]),
            'roles' => Rol::cases(),
        ]);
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
        $usuario->loadMissing(['creadoPor:id,name', 'infraestructuras:id,codigo,nombre']);

        // C-7: sueldo mensual equivalente y, del mes actual y el anterior, sueldo del período frente al tiempo aplicado.
        $sueldo = null;
        // El sueldo de un Administrador solo lo ve otro Administrador; el resto, quien ve costos.
        $verSueldo = $usuario->rolDefinido() === Rol::Administrador ? $request->user()->rolDefinido() === Rol::Administrador
            : AlcanceCostos::veAlgo($request->user());
        if ($verSueldo) {
            $hoy = CarbonImmutable::now(Zona::ZONA);
            $meses = [];
            foreach ([$hoy->startOfMonth(), $hoy->subMonthNoOverflow()->startOfMonth()] as $inicio) {
                $f = new FiltrosCosto($inicio->toDateString(), $inicio->endOfMonth()->toDateString(), personaId: $usuario->id);
                $meses[] = ['etiqueta' => ucfirst($inicio->locale('es')->isoFormat('MMMM YYYY')),
                    'fila' => app(ResumenSueldos::class)->para($request->user(), $f)->firstWhere('id', $usuario->id)];
            }
            $sueldo = ['mensual' => $usuario->tarifa_hora === null ? null : (int) round(Importe::centavos($usuario->tarifa_hora)
                * Jornada::horasDiarias() * Jornada::diasLaborales($hoy->startOfMonth()->toDateString(), $hoy->endOfMonth()->toDateString())),
                'meses' => $meses];
        }

        return view('usuarios.show', [
            'usuario' => $usuario,
            'rol' => $usuario->rolDefinido(),
            'historial' => $historial->recientes($usuario, lector: $request->user()),
            'sueldo' => $sueldo,
        ]);
    }

    public function edit(User $usuario): View
    {
        Gate::authorize('administrar', $usuario);

        return view('usuarios.editar', [
            'usuario' => $usuario,
            'roles' => Rol::cases(),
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
