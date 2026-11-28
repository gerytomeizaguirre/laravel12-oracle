<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoPago;
use App\Models\ComprobanteGasto;
use App\Models\ComprobantePago;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\User;
use App\Support\Presupuestos\ArchivoComprobante;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * M10.4 §13: evidencia privada del desembolso de un borrador de pago (misma regla de archivo que M10.3).
 * - Un comprobante de gasto (factura, recibo de compra) de la orden no se acepta como prueba de pago.
 * - El mismo archivo no respalda dos pagos vigentes de la orden; solo puede reutilizarse si el pago anterior se canceló.
 * - Los comprobantes de un pago registrado o cancelado son históricos: no se agregan ni se sustituyen.
 */
class AdjuntarComprobantePago
{
    public function __construct(private BloquearPresupuesto $bloquear, private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Operacion $orden, int $pagoId, string $tipo, UploadedFile $archivo, string $token): ComprobantePago
    {
        if (! Str::isUuid($token) || ! array_key_exists($tipo, ComprobantePago::TIPOS)) {
            throw ValidationException::withMessages(['tipo' => 'Indica un tipo de evidencia de pago válido.']);
        }
        // E2.3D (P6): mismo UUID en cualquier grafía = mismo envío, igual en SQLite y Percona (ver GestionGastos::token).
        $token = GestionGastos::token($token);
        $meta = ArchivoComprobante::inspeccionar($archivo);
        $ruta = ArchivoComprobante::rutaNueva('pagos', $pagoId, $meta['extension']);

        return ArchivoComprobante::conCompensacion($archivo, $ruta, fn (\Closure $escribir) => DB::transaction(function () use ($actor, $orden, $pagoId, $tipo, $token, $meta, $ruta, $escribir) {
            $orden = $this->bloquear->orden($actor, $orden);
            $presupuesto = $this->bloquear->presupuesto($orden);
            $pago = Pago::query()->whereKey($pagoId)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail();
            $previo = ComprobantePago::query()->where('token_envio', $token)->first();
            if ($previo !== null) {
                if ($previo->pago_id !== $pago->id || $previo->registrado_por_id !== $actor->id || $previo->sha256 !== $meta['sha256'] || $previo->tipo !== $tipo) {
                    throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó para otro comprobante.']);
                }

                return $previo;
            }
            if ($pago->estado !== EstadoPago::Borrador) {
                throw ValidationException::withMessages(['archivo' => 'La evidencia de un pago registrado o cancelado es histórica y no se modifica.']);
            }
            if (ComprobanteGasto::query()->whereHas('gasto', fn ($q) => $q->where('operacion_id', $orden->id))->where('sha256', $meta['sha256'])->exists()) {
                throw ValidationException::withMessages(['archivo' => 'Ese archivo es un comprobante del gasto: una factura o recibo de compra no acredita el desembolso.']);
            }
            if (ComprobantePago::query()->where('sha256', $meta['sha256'])
                ->whereHas('pago', fn ($q) => $q->where('operacion_id', $orden->id)->where('estado', '<>', EstadoPago::Cancelado->value))->exists()) {
                throw ValidationException::withMessages(['archivo' => 'Esta evidencia ya respalda otro pago vigente de la orden.']);
            }
            $escribir();
            $comprobante = $pago->comprobantes()->forceCreate(['token_envio' => $token, 'tipo' => $tipo,
                'nombre_original' => $meta['nombre'], 'ruta' => $ruta, 'mime' => $meta['mime'],
                'tamano' => $meta['tamano'], 'sha256' => $meta['sha256'], 'registrado_por_id' => $actor->id, 'created_at' => now()]);
            $this->auditoria->registrarPago('pago.comprobante_agregado', $pago, $actor, ['comprobante'], [
                'codigo' => $pago->codigo, 'operacion_id' => $orden->id, 'gasto_id' => $pago->gasto_id, 'comprobante_id' => $comprobante->id,
                'tipo' => $tipo, 'mime' => $meta['mime'], 'tamano' => $meta['tamano'], 'sha256' => $meta['sha256'],
            ]);

            return $comprobante;
        }));
    }
}
