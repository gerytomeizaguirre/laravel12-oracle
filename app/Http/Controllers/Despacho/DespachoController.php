<?php

namespace App\Http\Controllers\Despacho;

use App\Http\Controllers\Controller;
use App\Http\Requests\Despacho\SeleccionDespachoSolicitud;
use App\Queries\Despacho\ContextoDespacho;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * F1.4 «¿Qué va a trabajar hoy?». Navegación sin escrituras de negocio: el contexto elegido se guarda
 * en la sesión del usuario (POST → redirección) y se revalida completo en cada GET. Desde M5.2 la acción
 * «Crear orden de trabajo» abre el formulario de operaciones, que relee y revalida este contexto.
 */
class DespachoController extends Controller
{
    private const SESION = ContextoDespacho::SESION;

    public function index(Request $request, ContextoDespacho $despacho): View
    {
        $actor = $request->user();
        $contexto = $despacho->resolver($actor, $request->session()->get(self::SESION, []));
        $request->session()->put(self::SESION, $contexto['estado']);

        $pedido = $request->query('paso');
        $indice = is_string($pedido) && in_array($pedido, ContextoDespacho::PASOS, true)
            ? min(array_search($pedido, ContextoDespacho::PASOS, true), $contexto['alcanzado']) : $contexto['alcanzado'];
        if ($indice === 1 && $contexto['subareaOmitida']) {
            $indice = 2;
        }
        $paso = ContextoDespacho::PASOS[$indice];
        $buscar = is_string($request->query('buscar')) ? mb_substr(trim($request->query('buscar')), 0, 100) : null;

        return view('despacho.index', [
            'contexto' => $contexto,
            'paso' => $paso,
            'indice' => $indice,
            'buscar' => $buscar,
            'procesos' => $paso === 'proceso' ? $despacho->opcionesProcesos($actor) : null,
            'subareas' => $paso === 'subarea' ? $despacho->opcionesSubareas($actor, $contexto['proceso']) : null,
            'activos' => $paso === 'activo' ? $despacho->opcionesActivos($actor, $contexto, $buscar ?: null) : null,
            'actividades' => $paso === 'actividad' ? $despacho->opcionesActividades($actor, $contexto) : null,
            'acciones' => $paso === 'accion' ? $despacho->acciones($actor, $contexto) : null,
        ]);
    }

    public function seleccionar(SeleccionDespachoSolicitud $request, ContextoDespacho $despacho): RedirectResponse
    {
        try {
            [$estado, $siguiente] = $despacho->seleccionar($request->user(), $request->session()->get(self::SESION, []), $request->validated());
        } catch (ValidationException $e) {
            throw $e->redirectTo(SeleccionDespachoSolicitud::urlDelPaso($request->validated('paso')));
        }
        $request->session()->put(self::SESION, $estado);

        return redirect()->route('despacho', ['paso' => $siguiente]);
    }

    public function reiniciar(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SESION);

        return redirect()->route('despacho')->with('status', 'Selección reiniciada.');
    }
}
