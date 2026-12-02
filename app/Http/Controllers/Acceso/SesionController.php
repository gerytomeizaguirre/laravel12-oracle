<?php

namespace App\Http\Controllers\Acceso;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Http\Controllers\Controller;
use App\Http\Requests\Acceso\IniciarSesionSolicitud;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SesionController extends Controller
{
    public function create(): View
    {
        return view('acceso.login');
    }

    public function store(IniciarSesionSolicitud $request, RegistrarAuditoria $auditoria): RedirectResponse
    {
        $key = 'login:'.hash('sha256', $request->string('email').'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Demasiados intentos. Inténtalo de nuevo en '.RateLimiter::availableIn($key).' segundos.',
            ]);
        }

        if (! Auth::guard('web')->attemptWhen(
            $request->only('email', 'password'),
            fn (User $user) => $user->puedeAcceder(),
            $request->boolean('remember'),
        )) {
            RateLimiter::hit($key, 60);
            $auditoria->registrar('acceso.fallido');

            throw ValidationException::withMessages([
                'email' => 'Las credenciales ingresadas no son válidas. Verifica tu correo y contraseña.',
            ]);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();
        $usuario = $request->user();
        $request->session()->put('password_hash_web', Auth::guard('web')->hashPasswordForCookie($usuario->password));

        DB::transaction(function () use ($usuario, $auditoria) {
            $usuario->forceFill(['ultimo_acceso_at' => now()])->save();
            $auditoria->registrar('acceso.iniciado', $usuario);
        });

        // RF-030: tras acceder se muestra «¿Qué va a trabajar hoy?» (los cuatro roles consultan procesos).
        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request, RegistrarAuditoria $auditoria): RedirectResponse
    {
        $auditoria->registrar('acceso.cerrado', $request->user());
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Sesión cerrada correctamente.');
    }
}
