<?php

namespace App\Actions\Actividades;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Actividad;
use App\Models\ActividadNota;
use App\Models\Evidencia;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Notas y evidencias privadas de una actividad: el responsable o quien gestiona la operación. */
class RegistrarSeguimientoActividad
{
    /** Extensión según el tipo detectado del contenido, nunca según el nombre enviado. */
    private const EXTENSION_POR_MIME = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];

    public function __construct(
        private RegistrarAuditoria $auditoria,
        private BloquearActividad $bloquear,
    ) {}

    public function nota(User $actor, Actividad $actividad, string $contenido): ActividadNota
    {
        return DB::transaction(function () use ($actor, $actividad, $contenido) {
            $actividad = ($this->bloquear)($actividad);
            Gate::forUser($actor)->authorize('agregarSeguimiento', $actividad);

            $nota = $actividad->notas()->forceCreate(['user_id' => $actor->id, 'contenido' => $contenido]);
            // El contenido queda en la actividad; la bitácora solo registra que hubo una nota.
            $this->auditoria->registrarActividad('actividad.nota_agregada', $actividad, $actor, ['nota']);

            return $nota;
        });
    }

    public function evidencia(User $actor, Actividad $actividad, UploadedFile $archivo): Evidencia
    {
        $mime = (string) $archivo->getMimeType();
        if (! isset(self::EXTENSION_POR_MIME[$mime])) {
            throw ValidationException::withMessages(['archivo' => 'Solo se admiten archivos JPG, PNG o PDF.']);
        }
        $ruta = 'evidencias/actividades/'.$actividad->getKey().'/'.Str::uuid().'.'.self::EXTENSION_POR_MIME[$mime];
        $nombre = $this->nombreSeguro($archivo->getClientOriginalName(), self::EXTENSION_POR_MIME[$mime]);
        $tamano = (int) $archivo->getSize();

        // Se autoriza antes de escribir en disco; la transacción vuelve a comprobarlo con bloqueo.
        Gate::forUser($actor)->authorize('agregarSeguimiento', $actividad);
        if (Storage::disk(Evidencia::DISCO)->putFileAs(dirname($ruta), $archivo, basename($ruta)) === false) {
            throw new \RuntimeException('No se pudo guardar la evidencia.');
        }

        try {
            return DB::transaction(function () use ($actor, $actividad, $ruta, $nombre, $mime, $tamano) {
                $actividad = ($this->bloquear)($actividad);
                Gate::forUser($actor)->authorize('agregarSeguimiento', $actividad);

                $evidencia = $actividad->evidencias()->forceCreate([
                    'user_id' => $actor->id,
                    'nombre_original' => $nombre,
                    'ruta' => $ruta,
                    'mime' => $mime,
                    'tamano' => $tamano,
                ]);
                $this->auditoria->registrarActividad('actividad.evidencia_agregada', $actividad, $actor, ['evidencia'], [
                    'evidencia_id' => ['antes' => null, 'despues' => $evidencia->id],
                ]);

                return $evidencia;
            });
        } catch (Throwable $error) {
            // Sin registro no debe quedar un archivo huérfano.
            Storage::disk(Evidencia::DISCO)->delete($ruta);
            throw $error;
        }
    }

    /** Nombre visible: sin rutas ni caracteres de control, con la extensión real del contenido. */
    private function nombreSeguro(string $original, string $extension): string
    {
        $base = pathinfo(str_replace('\\', '/', $original), PATHINFO_FILENAME);
        $base = trim(preg_replace('/[\x00-\x1F\x7F"\/:*?<>|]+/u', '', $base) ?? '');

        return Str::limit($base === '' ? 'evidencia' : $base, 200, '').'.'.$extension;
    }
}
