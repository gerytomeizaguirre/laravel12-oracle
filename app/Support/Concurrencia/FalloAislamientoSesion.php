<?php

namespace App\Support\Concurrencia;

use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** La causa queda encadenada para el llamador, pero nunca se vuelca al log ni a HTTP. */
final class FalloAislamientoSesion extends RuntimeException
{
    public function report(): bool
    {
        // TransaccionAcotada ya registró el tipo de error sin SQL ni parámetros.
        return true;
    }

    public function render(Request $request): Response
    {
        $mensaje = 'No se pudo completar la solicitud. Comprueba el estado antes de volver a intentarlo.';
        $cabeceras = ['Cache-Control' => 'no-store, private'];

        return $request->expectsJson()
            ? response()->json(['message' => $mensaje], 500, $cabeceras)
            : response($mensaje, 500, $cabeceras);
    }
}
