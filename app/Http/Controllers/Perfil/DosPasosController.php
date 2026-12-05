<?php

namespace App\Http\Controllers\Perfil;

use App\Actions\Seguridad\GestionDosPasos;
use App\Http\Controllers\Controller;
use App\Support\Qr\CodificadorQr;
use App\Support\Seguridad\Totp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Verificación en 2 pasos de la propia cuenta (D-35): activar, desactivar y regenerar códigos de recuperación. */
class DosPasosController extends Controller
{
    public function show(Request $request): View
    {
        $usuario = $request->user()->refresh();
        $pendiente = ! $usuario->tieneDosPasos() && $usuario->dos_pasos_secreto !== null;
        $secreto = $pendiente ? (string) $usuario->dos_pasos_secreto : null;

        return view('perfil.dos-pasos', [
            'usuario' => $usuario,
            'pendiente' => $pendiente,
            'secreto' => $secreto,
            // QR generado en el servidor con el codificador propio: el secreto nunca sale a un servicio externo.
            'qr' => $secreto ? CodificadorQr::codificar(Totp::uri($secreto, $usuario->email, (string) config('seguridad.dos_pasos.emisor', 'SIGO')))
                ->svg(5, 'Código QR para la aplicación autenticadora') : null,
            'obligatoria' => in_array($usuario->rol, config('seguridad.dos_pasos.obligatoria_para', []), true),
            'restantes' => count($usuario->dos_pasos_recuperacion ?? []),
        ]);
    }

    public function iniciar(Request $request, GestionDosPasos $dosPasos): RedirectResponse
    {
        $dosPasos->iniciar($request->user());

        return redirect()->route('perfil.dos-pasos');
    }

    public function confirmar(Request $request, GestionDosPasos $dosPasos): RedirectResponse
    {
        $codigos = $dosPasos->confirmar($request->user(), $request->input('contrasena_actual'), $request->input('codigo'));

        return redirect()->route('perfil.dos-pasos')->with('status', 'Verificación en 2 pasos activada.')->with('codigos_recuperacion', $codigos);
    }

    public function regenerar(Request $request, GestionDosPasos $dosPasos): RedirectResponse
    {
        $codigos = $dosPasos->regenerarCodigos($request->user(), $request->input('contrasena_actual'), $request->input('codigo'));

        return redirect()->route('perfil.dos-pasos')->with('status', 'Códigos de recuperación nuevos: los anteriores ya no sirven.')->with('codigos_recuperacion', $codigos);
    }

    public function desactivar(Request $request, GestionDosPasos $dosPasos): RedirectResponse
    {
        $dosPasos->desactivar($request->user(), $request->input('contrasena_actual'), $request->input('codigo'));

        return redirect()->route('perfil.dos-pasos')->with('status', 'Verificación en 2 pasos desactivada.');
    }
}
