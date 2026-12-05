<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verificación en 2 pasos obligatoria por rol (D-35, `seguridad.dos_pasos.obligatoria_para`): sin activarla, la cuenta
 * solo puede abrir su página de verificación y cerrar sesión. Con la lista vacía (valor actual) no restringe nada.
 */
class ExigirDosPasos
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();
        if ($usuario !== null && ! $usuario->tieneDosPasos()
            && in_array($usuario->rol, config('seguridad.dos_pasos.obligatoria_para', []), true)
            && ! $request->routeIs('perfil.dos-pasos*', 'logout')) {
            return redirect()->route('perfil.dos-pasos')->with('status', 'Tu rol exige la verificación en 2 pasos: actívala para continuar.');
        }

        return $next($request);
    }
}
