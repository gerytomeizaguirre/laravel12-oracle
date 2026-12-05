<?php

namespace App\Http\Controllers\Adquisiciones;

use App\Actions\Adquisiciones\GestionCotizaciones;
use App\Http\Controllers\Controller;
use App\Models\CotizacionCompra;
use App\Models\SolicitudCompra;
use App\Support\ArchivosPrivados;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Adquisiciones, etapa 2: cotizaciones de una solicitud aprobada (privadas: solo quien ve costos). */
class CotizacionCompraController extends Controller
{
    public function store(Request $request, SolicitudCompra $solicitud, GestionCotizaciones $cotizaciones): RedirectResponse
    {
        Gate::authorize('cotizar', $solicitud);
        try {
            $request->validate(['documento' => ['nullable', ...ArchivosPrivados::reglas()]], ArchivosPrivados::mensajes('documento'));
            $cotizacion = $cotizaciones->registrar($request->user(), $solicitud,
                $request->only(['proveedor_id', 'validez', 'plazo_entrega_dias', 'precios', 'observaciones', 'token_envio']), $request->file('documento'));
        } catch (ValidationException $e) {
            throw $e->errorBag('cotizacion');
        }

        return redirect()->route('solicitudes-compra.show', $solicitud)->with('status', "Cotización {$cotizacion->codigo} registrada.");
    }

    public function descartar(Request $request, CotizacionCompra $cotizacion, GestionCotizaciones $cotizaciones): RedirectResponse
    {
        Gate::authorize('descartar', $cotizacion);
        try {
            $cotizaciones->descartar($request->user(), $cotizacion, $request->input('motivo_descarte'));
        } catch (ValidationException $e) {
            throw $e->errorBag('descarte');
        }

        return redirect()->route('solicitudes-compra.show', $cotizacion->solicitud_compra_id)->with('status', "Cotización {$cotizacion->codigo} descartada.");
    }

    public function documento(CotizacionCompra $cotizacion): StreamedResponse
    {
        Gate::authorize('view', $cotizacion);
        abort_if($cotizacion->documento_ruta === null, 404);

        return ArchivosPrivados::descargar($cotizacion->documento_ruta, $cotizacion->documento_nombre ?? basename($cotizacion->documento_ruta), $cotizacion->documento_mime);
    }
}
