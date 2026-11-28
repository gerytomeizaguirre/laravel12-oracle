<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoGasto;
use App\Models\ComprobanteGasto;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\User;
use App\Support\Presupuestos\ArchivoComprobante;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * M10.3 §9: comprobante privado de un gasto borrador, en el disco privado y con nombre generado. Un confirmado conserva
 * sus comprobantes (no se sustituyen ni se borran al anular); un mismo archivo (SHA-256) no se registra dos veces en la
 * orden. Si el proceso termina entre la escritura y el commit puede quedar un archivo huérfano sin fila: no es accesible
 * (la descarga resuelve solo filas autorizadas) y se identifica comparando el disco con `comprobantes_gasto.ruta`.
 * La regla de archivo y la compensación son las de ArchivoComprobante (compartidas con los pagos M10.4).
 */
class AdjuntarComprobanteGasto
{
    public function __construct(private BloquearPresupuesto $bloquear, private RegistrarAuditoria $auditoria) {}

    public const TIPOS = ['factura' => 'Factura', 'recibo' => 'Recibo', 'compra' => 'Documento de compra',
        'servicio' => 'Constancia de servicio', 'otro' => 'Otro'];

    public function ejecutar(User $actor, Operacion $orden, int $gastoId, string $tipo, UploadedFile $archivo, string $token): ComprobanteGasto
    {
        if (! Str::isUuid($token) || ! array_key_exists($tipo, self::TIPOS)) {
            throw ValidationException::withMessages(['tipo' => 'Indica un tipo de comprobante válido.']);
        }
        // E2.3D (P6): mismo UUID en cualquier grafía = mismo envío, igual en SQLite y Percona (ver GestionGastos::token).
        $token = GestionGastos::token($token);
        $meta = ArchivoComprobante::inspeccionar($archivo);
        $ruta = ArchivoComprobante::rutaNueva('gastos', $gastoId, $meta['extension']);

        return ArchivoComprobante::conCompensacion($archivo, $ruta, fn (\Closure $escribir) => DB::transaction(function () use ($actor, $orden, $gastoId, $tipo, $token, $meta, $ruta, $escribir) {
            $orden = $this->bloquear->orden($actor, $orden);
            $presupuesto = $this->bloquear->presupuesto($orden);
            $gasto = Gasto::query()->whereKey($gastoId)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail();
            $previo = ComprobanteGasto::query()->where('token_envio', $token)->first();
            if ($previo !== null) {
                if ($previo->gasto_id !== $gasto->id || $previo->registrado_por_id !== $actor->id || $previo->sha256 !== $meta['sha256'] || $previo->tipo !== $tipo) {
                    throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó para otro comprobante.']);
                }

                return $previo;
            }
            if ($gasto->estado !== EstadoGasto::Borrador) {
                throw ValidationException::withMessages(['archivo' => 'Los comprobantes de un gasto confirmado son históricos; corrige mediante anulación y nuevo gasto.']);
            }
            // El mismo documento solo puede respaldar de nuevo la corrección del gasto anulado que ya respaldaba.
            if (ComprobanteGasto::query()->whereHas('gasto', fn ($q) => $q->where('operacion_id', $orden->id))
                ->where('sha256', $meta['sha256'])->when($gasto->corrige_gasto_id !== null, fn ($q) => $q->where('gasto_id', '<>', $gasto->corrige_gasto_id))->exists()) {
                throw ValidationException::withMessages(['archivo' => 'Este comprobante ya está registrado en la orden.']);
            }
            $escribir();
            $comprobante = $gasto->comprobantes()->forceCreate(['token_envio' => $token, 'tipo' => $tipo,
                'nombre_original' => $meta['nombre'], 'ruta' => $ruta, 'mime' => $meta['mime'],
                'tamano' => $meta['tamano'], 'sha256' => $meta['sha256'], 'registrado_por_id' => $actor->id, 'created_at' => now()]);
            // Metadatos y huella: nunca el contenido, el nombre original ni la ruta interna.
            $this->auditoria->registrarGasto('gasto.comprobante_agregado', $gasto, $actor, ['comprobante'], [
                'codigo' => $gasto->codigo, 'operacion_id' => $orden->id, 'comprobante_id' => $comprobante->id,
                'tipo' => $tipo, 'mime' => $meta['mime'], 'tamano' => $meta['tamano'], 'sha256' => $meta['sha256'],
            ]);

            return $comprobante;
        }));
    }
}
