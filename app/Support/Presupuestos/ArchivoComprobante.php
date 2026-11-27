<?php

namespace App\Support\Presupuestos;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Comprobantes económicos privados (M10.3 gastos, M10.4 pagos): una sola regla de archivo.
 * - PDF/JPG/PNG hasta 10 MB; MIME real por firma del contenido (finfo), coherente con la extensión declarada.
 * - Ruta generada por el servidor con la extensión canónica del MIME; nombre original saneado solo para mostrar/descargar.
 * - Archivo y fila no comparten transacción: si la fila no se confirma, el archivo recién escrito se elimina.
 */
final class ArchivoComprobante
{
    public const DISCO = 'privado';

    public const MAXIMO_BYTES = 10 * 1024 * 1024;

    private const TIPOS_ARCHIVO = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

    private const CANONICA = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    /** @return array{mime: string, extension: string, sha256: string, nombre: string, tamano: int} */
    public static function inspeccionar(UploadedFile $archivo): array
    {
        $extension = strtolower($archivo->getClientOriginalExtension());
        $mime = $archivo->isValid() && is_file((string) $archivo->getRealPath())
            ? (new \finfo(FILEINFO_MIME_TYPE))->file($archivo->getRealPath()) : null;
        if (! isset(self::TIPOS_ARCHIVO[$extension]) || self::TIPOS_ARCHIVO[$extension] !== $mime
            || $archivo->getSize() < 1 || $archivo->getSize() > self::MAXIMO_BYTES) {
            throw ValidationException::withMessages(['archivo' => 'El comprobante debe ser PDF, JPG o PNG válido, de hasta 10 MB, y su contenido debe coincidir con la extensión.']);
        }

        return ['mime' => $mime, 'extension' => self::CANONICA[$mime], 'sha256' => hash_file('sha256', $archivo->getRealPath()),
            'nombre' => self::nombreSeguro($archivo->getClientOriginalName(), self::CANONICA[$mime]), 'tamano' => (int) $archivo->getSize()];
    }

    public static function rutaNueva(string $carpeta, int $id, string $extension): string
    {
        return $carpeta.'/'.$id.'/'.Str::uuid().'.'.$extension;
    }

    /**
     * Ejecuta $registrar (transacción que valida y crea la fila) y le entrega una función que escribe el archivo.
     * Si algo falla después de escribir, el archivo se elimina; una carrera sobre UNIQUE responde como reenvío.
     *
     * @template T
     *
     * @param  Closure(Closure(): void): T  $registrar
     * @return T
     */
    public static function conCompensacion(UploadedFile $archivo, string $ruta, Closure $registrar): mixed
    {
        $escrito = false;
        $escribir = function () use ($archivo, $ruta, &$escrito): void {
            if (! Storage::disk(self::DISCO)->putFileAs(dirname($ruta), $archivo, basename($ruta))) {
                throw ValidationException::withMessages(['archivo' => 'No fue posible guardar el comprobante privado.']);
            }
            $escrito = true;
        };
        try {
            return $registrar($escribir);
        } catch (Throwable $error) {
            if ($escrito) {
                Storage::disk(self::DISCO)->delete($ruta);
            }
            if ($error instanceof UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['token_envio' => 'Este comprobante ya fue registrado por otro envío. Recarga la ficha.']);
            }
            throw $error;
        }
    }

    /** Nombre mostrado y de descarga: sin directorios, controles ni separadores; extensión canónica; máx. 150 caracteres. */
    private static function nombreSeguro(string $original, string $extension): string
    {
        $base = pathinfo(str_replace('\\', '/', $original), PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^\pL\pN _.\-()]+/u', '_', $base), ' ._-');
        $base = mb_substr($base, 0, 140) ?: 'comprobante';

        return $base.'.'.$extension;
    }
}
