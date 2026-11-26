<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * M8.4: almacenamiento privado común de evidencias de entregables y documentos de garantías, con la misma propuesta
 * MVP de M5/M7 (JPG, PNG y PDF hasta 10 MB, pendiente de ratificar). La extensión guardada se deriva del MIME real
 * del contenido, nunca del nombre; el nombre interno es un UUID; la descarga es privada, sin caché y nosniff.
 */
final class ArchivosPrivados
{
    public const DISCO = 'privado';

    public const EXTENSION_POR_MIME = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];

    public const TAMANO_MAXIMO_KB = 10240;

    /** @return list<string> */
    public static function reglas(): array
    {
        return ['file', 'extensions:jpg,jpeg,png,pdf', 'mimes:jpg,jpeg,png,pdf',
            'mimetypes:'.implode(',', array_keys(self::EXTENSION_POR_MIME)), 'max:'.self::TAMANO_MAXIMO_KB];
    }

    /** @return array<string, string> mensajes en español para el atributo indicado (p. ej. «archivos.*»). */
    public static function mensajes(string $atributo): array
    {
        return [
            "{$atributo}.extensions" => 'Solo se admiten archivos JPG, PNG o PDF.',
            "{$atributo}.mimes" => 'Solo se admiten archivos JPG, PNG o PDF.',
            "{$atributo}.mimetypes" => 'El contenido del archivo no corresponde a un JPG, PNG o PDF.',
            "{$atributo}.max" => 'Cada archivo puede ocupar como máximo 10 MB.',
            "{$atributo}.file" => 'Adjunta un archivo válido.',
            "{$atributo}.uploaded" => 'El archivo no pudo subirse. Comprueba que no supere 10 MB.',
        ];
    }

    /**
     * Guarda el archivo con nombre generado bajo $directorio y devuelve sus metadatos. Quien llama debe borrar las
     * rutas devueltas si la transacción posterior falla (compensación).
     *
     * @return array{ruta: string, nombre_original: string, mime: string, tamano: int}
     */
    public static function guardar(UploadedFile $archivo, string $directorio, string $campo): array
    {
        $mime = (string) $archivo->getMimeType();
        $extension = self::EXTENSION_POR_MIME[$mime] ?? null;
        if ($extension === null) {
            throw ValidationException::withMessages([$campo => 'El contenido del archivo no corresponde a un JPG, PNG o PDF.']);
        }
        $ruta = trim($directorio, '/').'/'.Str::uuid().'.'.$extension;
        if (Storage::disk(self::DISCO)->putFileAs(dirname($ruta), $archivo, basename($ruta)) === false) {
            throw new RuntimeException('No se pudo guardar el archivo privado.');
        }

        return ['ruta' => $ruta, 'nombre_original' => self::nombreSeguro($archivo->getClientOriginalName(), $extension),
            'mime' => $mime, 'tamano' => (int) $archivo->getSize()];
    }

    /** @param  list<string>  $rutas */
    public static function eliminar(array $rutas): void
    {
        if ($rutas !== []) {
            Storage::disk(self::DISCO)->delete($rutas);
        }
    }

    public static function descargar(string $ruta, string $nombre, string $mime): StreamedResponse
    {
        $disco = Storage::disk(self::DISCO);
        abort_unless($disco->exists($ruta), 404);

        return $disco->download($ruta, $nombre, [
            'Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Nombre mostrado: sin rutas ni caracteres de control, con la extensión real. */
    private static function nombreSeguro(string $original, string $extension): string
    {
        $base = pathinfo(str_replace(['\\', '/'], '_', $original), PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^\pL\pN ._-]+/u', '_', $base), ' ._');

        return mb_substr($base === '' ? 'archivo' : $base, 0, 120).'.'.$extension;
    }
}
