<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoGasto;
use App\Models\ComprobanteGasto;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * M10.3 §9: comprobante privado de un gasto borrador, en el disco privado y con nombre generado. Un confirmado conserva
 * sus comprobantes (no se sustituyen ni se borran al anular); un mismo archivo (SHA-256) no se registra dos veces en la
 * orden. Si el proceso termina entre la escritura y el commit puede quedar un archivo huérfano sin fila: no es accesible
 * (la descarga resuelve solo filas autorizadas) y se identifica comparando el disco con `comprobantes_gasto.ruta`.
 */
class AdjuntarComprobanteGasto
{
    public function __construct(private BloquearPresupuesto $bloquear, private RegistrarAuditoria $auditoria) {}

    /** Extensión declarada → MIME real (finfo) admitido; la ruta usa la extensión canónica del MIME, nunca la del cliente. */
    private const TIPOS_ARCHIVO = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

    private const CANONICA = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public const TIPOS = ['factura' => 'Factura', 'recibo' => 'Recibo', 'compra' => 'Documento de compra',
        'servicio' => 'Constancia de servicio', 'otro' => 'Otro'];

    public function ejecutar(User $actor, Operacion $orden, int $gastoId, string $tipo, UploadedFile $archivo, string $token): ComprobanteGasto
    {
        if (! Str::isUuid($token) || ! array_key_exists($tipo, self::TIPOS)) {
            throw ValidationException::withMessages(['tipo' => 'Indica un tipo de comprobante válido.']);
        }
        $extension = strtolower($archivo->getClientOriginalExtension());
        // MIME real por firma del contenido (finfo sobre el archivo), nunca el declarado por el cliente ni el deducido del nombre.
        $mime = $archivo->isValid() && is_file((string) $archivo->getRealPath())
            ? (new \finfo(FILEINFO_MIME_TYPE))->file($archivo->getRealPath()) : null;
        if (! isset(self::TIPOS_ARCHIVO[$extension]) || self::TIPOS_ARCHIVO[$extension] !== $mime
            || $archivo->getSize() < 1 || $archivo->getSize() > 10 * 1024 * 1024) {
            throw ValidationException::withMessages(['archivo' => 'El comprobante debe ser PDF, JPG o PNG válido, de hasta 10 MB, y su contenido debe coincidir con la extensión.']);
        }
        $hash = hash_file('sha256', $archivo->getRealPath());
        $nombre = $this->nombreSeguro($archivo->getClientOriginalName(), self::CANONICA[$mime]);
        $ruta = 'gastos/'.$gastoId.'/'.Str::uuid().'.'.self::CANONICA[$mime];
        $escrito = false;
        try {
            return DB::transaction(function () use ($actor, $orden, $gastoId, $tipo, $archivo, $token, $hash, $ruta, $mime, $nombre, &$escrito) {
                $orden = $this->bloquear->orden($actor, $orden);
                $presupuesto = $this->bloquear->presupuesto($orden);
                $gasto = Gasto::query()->whereKey($gastoId)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail();
                $previo = ComprobanteGasto::query()->where('token_envio', $token)->first();
                if ($previo !== null) {
                    if ($previo->gasto_id !== $gasto->id || $previo->registrado_por_id !== $actor->id || $previo->sha256 !== $hash || $previo->tipo !== $tipo) {
                        throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó para otro comprobante.']);
                    }

                    return $previo;
                }
                if ($gasto->estado !== EstadoGasto::Borrador) {
                    throw ValidationException::withMessages(['archivo' => 'Los comprobantes de un gasto confirmado son históricos; corrige mediante anulación y nuevo gasto.']);
                }
                // El mismo documento solo puede respaldar de nuevo la corrección del gasto anulado que ya respaldaba.
                if (ComprobanteGasto::query()->whereHas('gasto', fn ($q) => $q->where('operacion_id', $orden->id))
                    ->where('sha256', $hash)->when($gasto->corrige_gasto_id !== null, fn ($q) => $q->where('gasto_id', '<>', $gasto->corrige_gasto_id))->exists()) {
                    throw ValidationException::withMessages(['archivo' => 'Este comprobante ya está registrado en la orden.']);
                }
                if (! Storage::disk(ComprobanteGasto::DISCO)->putFileAs(dirname($ruta), $archivo, basename($ruta))) {
                    throw ValidationException::withMessages(['archivo' => 'No fue posible guardar el comprobante privado.']);
                }
                $escrito = true;
                $comprobante = $gasto->comprobantes()->forceCreate(['token_envio' => $token, 'tipo' => $tipo,
                    'nombre_original' => $nombre, 'ruta' => $ruta, 'mime' => $mime,
                    'tamano' => $archivo->getSize(), 'sha256' => $hash, 'registrado_por_id' => $actor->id, 'created_at' => now()]);
                // Metadatos y huella: nunca el contenido, el nombre original ni la ruta interna.
                $this->auditoria->registrarGasto('gasto.comprobante_agregado', $gasto, $actor, ['comprobante'], [
                    'codigo' => $gasto->codigo, 'operacion_id' => $orden->id, 'comprobante_id' => $comprobante->id,
                    'tipo' => $tipo, 'mime' => $mime, 'tamano' => (int) $archivo->getSize(), 'sha256' => $hash,
                ]);

                return $comprobante;
            });
        } catch (Throwable $error) {
            // Archivo y fila no comparten transacción: si la fila no se confirmó, el archivo escrito se compensa aquí.
            if ($escrito) {
                Storage::disk(ComprobanteGasto::DISCO)->delete($ruta);
            }
            if ($error instanceof UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['token_envio' => 'Este comprobante ya fue registrado por otro envío. Recarga la ficha.']);
            }
            throw $error;
        }
    }

    /** Nombre mostrado y de descarga: sin directorios, controles ni separadores; extensión canónica; máx. 150 caracteres. */
    private function nombreSeguro(string $original, string $extension): string
    {
        $base = pathinfo(str_replace('\\', '/', $original), PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^\pL\pN _.\-()]+/u', '_', $base), ' ._-');
        $base = mb_substr($base, 0, 140) ?: 'comprobante';

        return $base.'.'.$extension;
    }
}
