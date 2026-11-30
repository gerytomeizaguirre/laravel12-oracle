<?php

namespace App\Http\Controllers\Acceso;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Requests\Acceso\RecuperarContrasenaSolicitud;
use App\Http\Requests\Acceso\RestablecerContrasenaSolicitud;
use App\Models\User;
use App\Support\Correo\CorreoFallido;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class ContrasenaController extends Controller
{
    public function request(): View
    {
        return view('acceso.recuperar');
    }

    public function email(RecuperarContrasenaSolicitud $request): RedirectResponse
    {
        $credenciales = ['email' => $request->validated('email'), 'activo' => true, 'rol' => array_column(Rol::cases(), 'value')];
        try {
            Password::broker('users')->sendResetLink($credenciales);
        } catch (TransportExceptionInterface $e) {
            // Se registra para diagnóstico y se descarta el enlace no entregado, sin revelar si la cuenta existe.
            $usuario = Password::broker('users')->getUser($credenciales);
            if ($usuario !== null) {
                Password::broker('users')->deleteToken($usuario);
            }
            CorreoFallido::registrar($e, 'acceso.recuperacion_solicitada', $usuario?->getAuthIdentifier());
        }

        // Misma respuesta para cuentas existentes, desconocidas, inactivas y solicitudes repetidas.
        return back()->with('status', 'Si la cuenta tiene acceso a SIGO, recibirás un enlace para restablecer tu contraseña.');
    }

    public function reset(Request $request, string $token): View
    {
        return view('acceso.restablecer', [
            'token' => $token,
            'email' => is_string($request->query('email')) ? $request->query('email') : '',
        ]);
    }

    public function update(RestablecerContrasenaSolicitud $request, RegistrarAuditoria $auditoria): RedirectResponse
    {
        $status = DB::transaction(fn () => Password::broker('users')->reset(
            $request->safe()->only(['email', 'password', 'password_confirmation', 'token']) + [
                'activo' => true,
                'rol' => array_column(Rol::cases(), 'value'),
            ],
            function (User $usuario, string $password) use ($auditoria) {
                // Restablecer también completa una invitación pendiente; su enlace deja de servir.
                $usuario->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                    'contrasena_pendiente' => false,
                ])->save();
                Password::broker('invitaciones')->deleteToken($usuario);
                $auditoria->registrar('contrasena.restablecida', $usuario);
                event(new PasswordReset($usuario));
            },
        ));

        if ($status !== Password::PASSWORD_RESET) {
            return back()->withErrors(['email' => 'El enlace no es válido o ha vencido. Solicita uno nuevo.'])->withInput($request->only('email'));
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Contraseña restablecida. Inicia sesión con tu nueva contraseña.');
    }
}
