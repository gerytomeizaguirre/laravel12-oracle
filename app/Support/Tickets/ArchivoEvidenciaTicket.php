<?php

namespace App\Support\Tickets;

use App\Models\Evidencia;
use App\Models\Ticket;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Guarda una evidencia privada de ticket (JPG, PNG o PDF) con nombre generado en el disco de evidencias. El tipo se
 * comprueba por el contenido; el nombre original se sanea y solo se usa al descargar. Lo usan el seguimiento M7.2 y la
 * propuesta de cierre sin intervención B-20; quien llama crea la fila de evidencias_ticket dentro de su transacción y
 * elimina el archivo si esta falla o resulta un reenvío.
 */
class ArchivoEvidenciaTicket
{
    private const EXTENSION_POR_MIME = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];

    /** @return array{ruta: string, mime: string, nombre_original: string, tamano: int} */
    public function guardar(Ticket $ticket, UploadedFile $archivo, string $campo = 'archivo'): array
    {
        $mime = (string) $archivo->getMimeType();
        if (! isset(self::EXTENSION_POR_MIME[$mime])) {
            throw ValidationException::withMessages([$campo => 'Solo se admiten archivos JPG, PNG o PDF.']);
        }
        $extension = self::EXTENSION_POR_MIME[$mime];
        $ruta = 'evidencias/tickets/'.$ticket->id.'/'.Str::uuid().'.'.$extension;
        $base = pathinfo(str_replace('\\', '/', $archivo->getClientOriginalName()), PATHINFO_FILENAME);
        $base = trim(preg_replace('/[\x00-\x1F\x7F"\/:*?<>|]+/u', '', $base) ?? '');
        $nombre = Str::limit($base === '' ? 'evidencia' : $base, 200, '').'.'.$extension;
        if (Storage::disk(Evidencia::DISCO)->putFileAs(dirname($ruta), $archivo, basename($ruta)) === false) {
            throw new \RuntimeException('No se pudo guardar la evidencia del ticket.');
        }

        return ['ruta' => $ruta, 'mime' => $mime, 'nombre_original' => $nombre, 'tamano' => (int) $archivo->getSize()];
    }

    public function eliminar(?string $ruta): void
    {
        if ($ruta !== null) {
            Storage::disk(Evidencia::DISCO)->delete($ruta);
        }
    }
}
