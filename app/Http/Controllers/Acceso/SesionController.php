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

        // La contraseña se valida sin abrir la sesión: con verificación en 2 pasos (D-35) la sesión se abre después del
        // segundo paso, de modo que el evento de acceso y sus avisos no ocurren antes.
        $credenciales = $request->only('email', 'password');
        $proveedor = Auth::guard('web')->getProvider();
        $usuario = $proveedor->retrieveByCredentials($credenciales);
        if (! $usuario instanceof User || ! $proveedor->validateCredentials($usuario, $credenciales) || ! $usuario->puedeAcceder()) {
            RateLimiter::hit($key, 60);
            $auditoria->registrar('acceso.fallido');

            throw ValidationException::withMessages([
                'email' => 'Las credenciales ingresadas no son válidas. Verifica tu correo y contraseña.',
            ]);
        }
        $proveedor->rehashPasswordIfRequired($usuario, $credenciales);
        RateLimiter::clear($key);

        if ($usuario->tieneDosPasos()) {
            $request->session()->regenerate();
            $request->session()->put(DesafioDosPasosController::SESION, [
                'usuario' => $usuario->id, 'recordar' => $request->boolean('remember'),
                'expira' => now()->addMinutes((int) config('seguridad.dos_pasos.minutos_desafio', 5))->timestamp,
            ]);

            return redirect()->route('login.dos-pasos');
        }

        return self::abrirSesion($request, $usuario, $request->boolean('remember'), $auditoria);
    }

    /** Abre la sesión ya autenticada (con o sin segundo paso): regenera la sesión, registra el acceso y redirige. */
    public static function abrirSesion(Request $request, User $usuario, bool $recordar, RegistrarAuditoria $auditoria, bool $dosPasos = false): RedirectResponse
    {
        Auth::guard('web')->login($usuario, $recordar);
        $request->session()->regenerate();
        $request->session()->put('password_hash_web', Auth::guard('web')->hashPasswordForCookie($usuario->password));

        DB::transaction(function () use ($usuario, $auditoria, $dosPasos) {
            $usuario->forceFill(['ultimo_acceso_at' => now()])->save();
            $auditoria->registrar('acceso.iniciado', $usuario, $dosPasos ? ['dos_pasos'] : []);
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
