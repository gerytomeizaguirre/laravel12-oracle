<?php

namespace App\Http\Controllers\Adquisiciones;

use App\Actions\Adquisiciones\GestionFacturasCompra;
use App\Http\Controllers\Controller;
use App\Models\FacturaCompra;
use App\Models\OrdenCompra;
use App\Support\ArchivosPrivados;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Adquisiciones, etapa 2: facturas del proveedor y pagos. Pagar no crea un segundo gasto. */
class FacturaCompraController extends Controller
{
    public function store(Request $request, OrdenCompra $orden, GestionFacturasCompra $facturas): RedirectResponse
    {
        Gate::authorize('facturar', $orden);
        try {
            $request->validate(['documento' => ['nullable', ...ArchivosPrivados::reglas()]], ArchivosPrivados::mensajes('documento'));
            $factura = $facturas->registrar($request->user(), $orden, $request->only(['numero', 'fecha_emision', 'importe', 'token_envio']) + ['final' => $request->boolean('final')], $request->file('documento'));
        } catch (ValidationException $e) {
            throw $e->errorBag('factura');
        }

        return redirect()->route('ordenes-compra.show', $orden)->with('status', "Factura {$factura->numero} registrada ({$factura->codigo}); queda por pagar.");
    }

    public function pagar(Request $request, FacturaCompra $factura, GestionFacturasCompra $facturas): RedirectResponse
    {
        Gate::authorize('pagar', $factura);
        try {
            $pago = $facturas->pagar($request->user(), $factura, $request->only(['fecha', 'importe', 'referencia', 'token_envio']));
        } catch (ValidationException $e) {
            throw $e->errorBag('pago-'.$factura->id);
        }

        return redirect()->route('ordenes-compra.show', $factura->orden_compra_id)->with('status', "Pago {$pago->codigo} registrado.");
    }

    public function anular(Request $request, FacturaCompra $factura, GestionFacturasCompra $facturas): RedirectResponse
    {
        Gate::authorize('anular', $factura);
        try {
            $facturas->anular($request->user(), $factura, $request->input('motivo_anulacion'));
        } catch (ValidationException $e) {
            throw $e->errorBag('anular-'.$factura->id);
        }

        return redirect()->route('ordenes-compra.show', $factura->orden_compra_id)->with('status', "Factura {$factura->numero} anulada.");
    }

    public function documento(FacturaCompra $factura): StreamedResponse
    {
        Gate::authorize('view', $factura);
        abort_if($factura->documento_ruta === null, 404);

        return ArchivosPrivados::descargar($factura->documento_ruta, $factura->documento_nombre ?? basename($factura->documento_ruta), $factura->documento_mime);
    }
}
