<?php

namespace App\Actions\Activos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\TipoDocumentoActivo;
use App\Models\Activo;
use App\Models\DocumentoActivo;
use App\Models\User;
use App\Support\ArchivosPrivados;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Documentos del activo (docs/ACTIVOS_DOCUMENTOS_INFORME.md): archivos privados JPG, PNG o PDF de hasta 10 MB con nombre
 * generado. Se suben con tipo, título y vencimiento opcional; se retiran con motivo y nunca se borran (el archivo se
 * conserva para su historia). Auditoría sin contenido, ruta ni motivo.
 */
class GestionDocumentosActivo
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param  array<string, mixed>  $datos  tipo, titulo, vence, token_envio */
    public function subir(User $actor, Activo $activo, array $datos, ?UploadedFile $archivo): DocumentoActivo
    {
        Gate::forUser($actor)->authorize('gestionarDocumentos', $activo);
        $token = is_string($datos['token_envio'] ?? null) && Str::isUuid($datos['token_envio']) ? strtolower($datos['token_envio'])
            : throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.']);
        $tipo = TipoDocumentoActivo::tryFrom((string) ($datos['tipo'] ?? '')) ?? throw ValidationException::withMessages(['tipo' => 'Elige el tipo de documento.']);
        $titulo = trim((string) ($datos['titulo'] ?? ''));
        if (mb_strlen($titulo) < 3 || mb_strlen($titulo) > 150) {
            throw ValidationException::withMessages(['titulo' => 'Indica el título del documento (de 3 a 150 caracteres).']);
        }
        $vence = is_string($datos['vence'] ?? null) && trim($datos['vence']) !== '' ? trim($datos['vence']) : null;
        if ($vence !== null && (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $vence) || ! checkdate((int) substr($vence, 5, 2), (int) substr($vence, 8, 2), (int) substr($vence, 0, 4)))) {
            throw ValidationException::withMessages(['vence' => 'Indica una fecha de vencimiento válida.']);
        }
        if ($archivo === null) {
            throw ValidationException::withMessages(['archivo' => 'Adjunta el archivo (JPG, PNG o PDF de hasta 10 MB).']);
        }
        $guardado = ArchivosPrivados::guardar($archivo, 'activos/'.$activo->id.'/documentos', 'archivo');

        try {
            return DB::transaction(function () use ($actor, $activo, $token, $tipo, $titulo, $vence, $guardado) {
                $previo = DocumentoActivo::query()->where('token_envio', $token)->first();
                if ($previo !== null) {
                    ArchivosPrivados::eliminar([$guardado['ruta']]);

                    return (int) $previo->subido_por_id === $actor->id ? $previo
                        : throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó. Actualiza la página.']);
                }
                $activo = Activo::query()->lockForUpdate()->findOrFail($activo->id);
                Gate::forUser($actor)->authorize('gestionarDocumentos', $activo);
                $documento = (new DocumentoActivo)->forceFill([
                    'activo_id' => $activo->id, 'tipo' => $tipo, 'titulo' => $titulo, 'vence' => $vence, 'ruta' => $guardado['ruta'],
                    'nombre_original' => $guardado['nombre_original'], 'mime' => $guardado['mime'], 'tamano' => $guardado['tamano'],
                    'subido_por_id' => $actor->id, 'token_envio' => $token,
                ]);
                $documento->save();
                $this->auditoria->registrarDocumentoActivo('activo.documento_subido', $documento, $actor, array_values(array_filter(['activo_id', 'tipo', 'titulo', $vence ? 'vence' : null, 'documento'])), [
                    'activo_id' => ['antes' => null, 'despues' => $activo->id], 'tipo' => ['antes' => null, 'despues' => $tipo->value],
                    'estado' => ['antes' => null, 'despues' => 'vigente'],
                ]);

                return $documento;
            });
        } catch (UniqueConstraintViolationException) {
            ArchivosPrivados::eliminar([$guardado['ruta']]);
            throw ValidationException::withMessages(['token_envio' => 'Este envío ya se registró. Actualiza la página.']);
        } catch (\Throwable $e) {
            ArchivosPrivados::eliminar([$guardado['ruta']]);
            throw $e;
        }
    }

    public function retirar(User $actor, DocumentoActivo $documento, ?string $motivo): DocumentoActivo
    {
        $motivo = trim((string) $motivo);
        if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 1000) {
            throw ValidationException::withMessages(['motivo_retiro' => 'Explica por qué se retira (de 10 a 1000 caracteres).']);
        }

        return DB::transaction(function () use ($actor, $documento, $motivo) {
            $documento = DocumentoActivo::query()->with('activo.infraestructura')->lockForUpdate()->findOrFail($documento->id);
            Gate::forUser($actor)->authorize('gestionarDocumentos', $documento->activo);
            if ($documento->retirado_at !== null) {
                throw ValidationException::withMessages(['motivo_retiro' => 'El documento ya fue retirado.']);
            }
            $documento->forceFill(['retirado_por_id' => $actor->id, 'retirado_at' => now(), 'motivo_retiro' => $motivo])->save();
            $this->auditoria->registrarDocumentoActivo('activo.documento_retirado', $documento, $actor, ['estado', 'motivo'], [
                'estado' => ['antes' => 'vigente', 'despues' => 'retirado'],
            ]);

            return $documento;
        });
    }
}
