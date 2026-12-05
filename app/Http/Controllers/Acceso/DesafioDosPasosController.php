<?php

namespace App\Http\Controllers\Acceso;

use App\Actions\Seguridad\GestionDosPasos;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Segundo paso del acceso (D-35): la contraseña ya se validó; la sesión se abre solo con un código válido de la
 * aplicación autenticadora o de recuperación. El desafío caduca y tiene límite de intentos por cuenta.
 */
class DesafioDosPasosController extends Controller
{
    public const SESION = 'dos_pasos.desafio';

    public const INTENTOS = 5;

    public function create(Request $request): View|RedirectResponse
    {
        return $this->pendiente($request) === null
            ? redirect()->route('login')->withErrors(['email' => 'Vuelve a ingresar tu correo y contraseña.'])
            : view('acceso.dos-pasos');
    }

    public function store(Request $request, GestionDosPasos $dosPasos, RegistrarAuditoria $auditoria): RedirectResponse
    {
        $desafio = $this->pendiente($request);
        $usuario = $desafio === null ? null : User::query()->find($desafio['usuario']);
        if ($usuario === null || ! $usuario->puedeAcceder() || ! $usuario->tieneDosPasos()) {
            $request->session()->forget(self::SESION);

            return redirect()->route('login')->withErrors(['email' => 'Vuelve a ingresar tu correo y contraseña.']);
        }
        $clave = 'dos-pasos:'.$usuario->id;
        if (RateLimiter::tooManyAttempts($clave, self::INTENTOS)) {
            throw ValidationException::withMessages(['codigo' => 'Demasiados intentos. Inténtalo de nuevo en '.RateLimiter::availableIn($clave).' segundos.']);
        }
        $tipo = $dosPasos->verificarAcceso($usuario, (string) $request->input('codigo'));
        if ($tipo === null) {
            RateLimiter::hit($clave, 300);
            $auditoria->registrar('acceso.dos_pasos_fallido', $usuario, ['dos_pasos']);

            throw ValidationException::withMessages(['codigo' => 'El código no es válido o ya se usó.']);
        }
        RateLimiter::clear($clave);
        $request->session()->forget(self::SESION);
        $respuesta = SesionController::abrirSesion($request, $usuario, (bool) $desafio['recordar'], $auditoria, true);

        return $tipo === 'recuperacion'
            ? $respuesta->with('status', 'Usaste un código de recuperación; ya no sirve. Te quedan '.count($usuario->fresh()->dos_pasos_recuperacion ?? []).'.')
            : $respuesta;
    }

    public function cancelar(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SESION);

        return redirect()->route('login');
    }

    /** @return array{usuario: int, recordar: bool, expira: int}|null */
    private function pendiente(Request $request): ?array
    {
        $desafio = $request->session()->get(self::SESION);
        if (! is_array($desafio) || ($desafio['expira'] ?? 0) < now()->timestamp) {
            return null;
        }

        return $desafio;
    }
}
