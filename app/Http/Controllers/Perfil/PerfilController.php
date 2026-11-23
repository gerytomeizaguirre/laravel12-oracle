<?php

namespace App\Http\Controllers\Perfil;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Http\Controllers\Controller;
use App\Http\Requests\Perfil\ActualizarPerfilSolicitud;
use App\Http\Requests\Perfil\CambiarContrasenaSolicitud;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PerfilController extends Controller
{
    public function edit(Request $request): View
    {
        return view('perfil.edit', ['usuario' => $request->user()]);
    }

    public function update(ActualizarPerfilSolicitud $request, RegistrarAuditoria $auditoria): RedirectResponse
    {
        $usuario = $request->user();
        DB::transaction(function () use ($request, $usuario, $auditoria) {
            if ($usuario->email !== $request->validated('email')) {
                Password::broker('users')->deleteToken($usuario);
                $usuario->email_verified_at = null;
            }
            $usuario->fill($request->safe()->only(['name', 'email', 'telefono', 'cargo']));
            $campos = array_keys($usuario->getDirty());
            $usuario->save();
            $auditoria->registrar('perfil.actualizado', $usuario, $campos);
        });

        return back()->with('status', 'Información personal actualizada correctamente.');
    }

    public function password(CambiarContrasenaSolicitud $request, RegistrarAuditoria $auditoria): RedirectResponse
    {
        $usuario = $request->user();
        DB::transaction(function () use ($request, $usuario, $auditoria) {
            $usuario->forceFill([
                'password' => $request->validated('password'),
                'remember_token' => Str::random(60),
            ])->save();
            Password::broker('users')->deleteToken($usuario);
            $auditoria->registrar('contrasena.actualizada', $usuario);
        });

        // auth.session conserva esta sesión y rechaza las anteriores por su hash de contraseña.
        $request->session()->regenerate();

        return back()->with('status', 'Contraseña actualizada. Las otras sesiones deberán iniciar sesión de nuevo.');
    }
}
