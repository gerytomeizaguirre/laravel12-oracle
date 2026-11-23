<?php

namespace App\Http\Controllers\Acceso;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Requests\Acceso\RestablecerContrasenaSolicitud;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;

class InvitacionController extends Controller
{
    public function show(Request $request, string $token): View
    {
        return view('acceso.activar', [
            'token' => $token,
            'email' => is_string($request->query('email')) ? $request->query('email') : '',
        ]);
    }

    public function store(RestablecerContrasenaSolicitud $request, RegistrarAuditoria $auditoria): RedirectResponse
    {
        $estado = DB::transaction(fn () => Password::broker('invitaciones')->reset(
            $request->safe()->only(['email', 'password', 'password_confirmation', 'token']) + [
                'activo' => true,
                'rol' => Rol::valores(),
                'contrasena_pendiente' => true,
            ],
            function (User $usuario, string $password) use ($auditoria) {
                $usuario->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                    'contrasena_pendiente' => false,
                    // Usar el enlace recibido en el correo demuestra el control de esa dirección.
                    'email_verified_at' => now(),
                ])->save();
                Password::broker('users')->deleteToken($usuario);
                $auditoria->registrar('invitacion.aceptada', $usuario);
                event(new PasswordReset($usuario));
            },
        ));

        if ($estado !== Password::PASSWORD_RESET) {
            return back()->withErrors(['email' => 'El enlace no es válido o ha vencido. Solicita una nueva invitación al administrador.'])
                ->withInput($request->only('email'));
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Contraseña establecida. Ya puedes iniciar sesión en SIGO.');
    }
}
