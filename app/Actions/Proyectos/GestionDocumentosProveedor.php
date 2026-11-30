<?php

namespace App\Actions\Proyectos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\DocumentoProveedor;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\ArchivosPrivados;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

class GestionDocumentosProveedor
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function registrar(User $actor, Proveedor $proveedor, array $datos, UploadedFile $archivo): DocumentoProveedor
    {
        Gate::forUser($actor)->authorize('update', $proveedor);
        $previo = DocumentoProveedor::query()->where('token_envio', $datos['token_envio'])->first();
        if ($previo) {
            return $this->mismoEnvio($previo, $actor, $proveedor, $datos);
        }
        $guardado = ArchivosPrivados::guardar($archivo, 'proveedores/'.$proveedor->id, 'archivo');
        try {
            return DB::transaction(function () use ($actor, $proveedor, $datos, $guardado) {
                $actual = Proveedor::query()->whereKey($proveedor->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor)->authorize('update', $actual);
                if ((int) $actual->version !== (int) $datos['version']) {
                    throw ValidationException::withMessages(['version' => 'El proveedor cambió desde que abriste el formulario.']);
                }
                $documento = (new DocumentoProveedor)->forceFill($guardado + [
                    'token_envio' => $datos['token_envio'], 'proveedor_id' => $actual->id,
                    'version_proveedor' => $actual->version, 'tipo' => trim($datos['tipo']),
                    'registrado_por_id' => $actor->id, 'created_at' => now(),
                ]);
                $documento->save();
                $this->auditoria->registrarProveedor('proveedor.documentado', $actual, $actor,
                    ['version'], ['documento_id' => $documento->id, 'version' => $actual->version]);

                return $documento;
            });
        } catch (Throwable $error) {
            ArchivosPrivados::eliminar([$guardado['ruta']]);
            if ($error instanceof UniqueConstraintViolationException
                && ($previo = DocumentoProveedor::query()->where('token_envio', $datos['token_envio'])->first())) {
                return $this->mismoEnvio($previo, $actor, $proveedor, $datos);
            }
            throw $error;
        }
    }

    private function mismoEnvio(DocumentoProveedor $previo, User $actor, Proveedor $proveedor, array $datos): DocumentoProveedor
    {
        if ((int) $previo->proveedor_id !== (int) $proveedor->id
            || (int) $previo->registrado_por_id !== (int) $actor->id
            || (int) $previo->version_proveedor !== (int) $datos['version']
            || $previo->tipo !== trim($datos['tipo'])) {
            throw ValidationException::withMessages(['token_envio' => 'El token corresponde a otro documento.']);
        }

        return $previo;
    }
}
