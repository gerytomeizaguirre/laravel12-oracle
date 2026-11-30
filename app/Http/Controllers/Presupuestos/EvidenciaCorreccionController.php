<?php

namespace App\Http\Controllers\Presupuestos;

use App\Http\Controllers\Controller;
use App\Models\EvidenciaCorreccionEconomica;
use App\Models\Operacion;
use App\Support\Presupuestos\ArchivoComprobante;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * B-06/B-07: descarga privada de la evidencia de un acto de corrección económica. La evidencia se resuelve siempre dentro
 * de la orden autorizada (por el pago de la anulación o del reintegro, o por el compromiso de la solicitud): un ID de otra
 * orden responde 404. Mismo permiso que los comprobantes (verDetalleEconomico); nunca un enlace público.
 */
class EvidenciaCorreccionController extends Controller
{
    public function descargar(Operacion $operacion, int $evidencia): StreamedResponse
    {
        Gate::authorize('verDetalleEconomico', $operacion);
        $deLaOrden = fn ($q) => $q->where('operacion_id', $operacion->id);
        $archivo = EvidenciaCorreccionEconomica::query()->whereKey($evidencia)->where(fn ($q) => $q
            ->whereHas('solicitudAnulacionPago.pago', $deLaOrden)
            ->orWhereHas('reintegroPago.pago', $deLaOrden)
            ->orWhereHas('solicitudCierreCompromiso.compromiso', $deLaOrden)
            // B-08: reapertura del cierre (D-20) y ajuste poscierre (D-22), ambos con operacion_id propio.
            ->orWhereHas('reaperturaCierreFinanciero', $deLaOrden)
            ->orWhereHas('ajustePoscierre', $deLaOrden))->firstOrFail();
        abort_unless(Storage::disk(ArchivoComprobante::DISCO)->exists($archivo->ruta), 404);

        return Storage::disk(ArchivoComprobante::DISCO)->download($archivo->ruta, $archivo->nombre_original,
            ['Cache-Control' => 'private, no-store', 'Content-Type' => $archivo->mime, 'X-Content-Type-Options' => 'nosniff']);
    }
}
