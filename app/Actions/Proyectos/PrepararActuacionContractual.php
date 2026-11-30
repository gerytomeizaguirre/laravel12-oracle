<?php

namespace App\Actions\Proyectos;

use App\Actions\Presupuestos\BloquearPresupuesto;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\ActuacionContractual;
use App\Models\CompromisoPresupuestario;
use App\Models\Contrato;
use App\Models\DocumentoContrato;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\User;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Prepara evidencia D-17/D-18/D-27 sin crear conformidad, extinción ni decisión institucional. */
class PrepararActuacionContractual
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Contrato $contrato, array $datos): ActuacionContractual
    {
        Gate::forUser($actor)->authorize('documentar', $contrato);
        $token = strtolower((string) ($datos['token_envio'] ?? ''));
        if (! Str::isUuid($token)) {
            throw ValidationException::withMessages(['token_envio' => 'Se requiere un token UUID válido.']);
        }
        $previa = ActuacionContractual::query()->where('token_envio', $token)->first();
        if ($previa !== null) {
            return $this->mismoEnvio($previa, $actor, $contrato, $datos);
        }

        try {
            return DB::transaction(function () use ($actor, $contrato, $datos, $token) {
                $operacionId = $contrato->proyecto()->value('operacion_id');
                $orden = Operacion::query()->whereKey($operacionId)->lockForUpdate()->firstOrFail();
                BloquearPresupuesto::exigirSinCierreConfirmado($orden);
                $actual = Contrato::query()->whereKey($contrato->id)->lockForUpdate()->firstOrFail();
                $actual->load('proyecto.operacion');
                Gate::forUser($actor)->authorize('documentar', $actual);
                $version = (int) ($datos['version_contrato'] ?? 0);
                if ($version !== (int) $actual->version || (int) $actual->proyecto->operacion_id !== (int) $orden->id
                    || $orden->proceso_id === null) {
                    throw ValidationException::withMessages(['version_contrato' => 'El contrato o su orden cambió. Recarga el expediente.']);
                }
                $tipo = (string) ($datos['tipo'] ?? '');
                if (! in_array($tipo, ['conformidad', 'fundamento_liberacion', 'sin_obligaciones'], true)) {
                    throw ValidationException::withMessages(['tipo' => 'Tipo de expediente no permitido.']);
                }
                $motivo = trim((string) ($datos['motivo'] ?? ''));
                if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 2000) {
                    throw ValidationException::withMessages(['motivo' => 'Explica el fundamento documental en 10 a 2,000 caracteres.']);
                }
                $documento = DocumentoContrato::query()->whereKey($datos['documento_contrato_id'] ?? 0)
                    ->where('contrato_id', $actual->id)->where('version_contrato', $version)
                    ->lockForUpdate()->first();
                if ($documento === null || ! in_array($documento->tipo, ['acta', 'anexo', 'modificacion'], true)) {
                    throw ValidationException::withMessages(['documento_contrato_id' => 'Selecciona un acta, anexo o modificación privada de esta versión.']);
                }
                $stream = Storage::disk(DocumentoContrato::DISCO)->readStream($documento->ruta);
                if (! is_resource($stream)) {
                    throw ValidationException::withMessages(['documento_contrato_id' => 'La evidencia privada no está disponible.']);
                }
                try {
                    $hash = hash_init('sha256');
                    hash_update_stream($hash, $stream);
                    $sha256 = hash_final($hash);
                } finally {
                    fclose($stream);
                }
                $compromiso = null;
                $importe = null;
                $naturaleza = null;
                if ($tipo === 'fundamento_liberacion') {
                    $compromiso = CompromisoPresupuestario::query()->whereKey($datos['compromiso_presupuestario_id'] ?? 0)
                        ->where('contrato_id', $actual->id)->where('operacion_id', $orden->id)->lockForUpdate()->first();
                    $importe = Dinero::monto($datos['importe_declarado'] ?? null);
                    $naturaleza = trim((string) ($datos['naturaleza_acto'] ?? ''));
                    if ($compromiso === null || $importe === null || ! Dinero::esPositivo($importe)
                        || Dinero::mayorQue($importe, $compromiso->importe_vigente)
                        || mb_strlen($naturaleza) < 5 || mb_strlen($naturaleza) > 120) {
                        throw ValidationException::withMessages(['compromiso_presupuestario_id' => 'El acto debe identificar un compromiso de esta orden, importe vigente y naturaleza documentada.']);
                    }
                } elseif (($datos['compromiso_presupuestario_id'] ?? null) !== null
                    || ($datos['importe_declarado'] ?? null) !== null || ($datos['naturaleza_acto'] ?? null) !== null) {
                    throw ValidationException::withMessages(['tipo' => 'Estos campos solo corresponden al fundamento propuesto de liberación.']);
                }
                if ($tipo === 'sin_obligaciones' && (CompromisoPresupuestario::query()->where('contrato_id', $actual->id)
                    ->where('operacion_id', $orden->id)->exists() || Gasto::query()->where('contrato_id', $actual->id)
                    ->where('operacion_id', $orden->id)->exists() || Pago::query()->where('contrato_id', $actual->id)
                    ->where('operacion_id', $orden->id)->exists())) {
                    throw ValidationException::withMessages(['tipo' => 'Existen registros económicos imputados a esta orden y contrato.']);
                }

                $actuacion = (new ActuacionContractual)->forceFill([
                    'token_envio' => $token, 'tipo' => $tipo, 'contrato_id' => $actual->id,
                    'version_contrato' => $version, 'proyecto_id' => $actual->proyecto_id,
                    'operacion_id' => $orden->id, 'area_id' => $orden->area_id, 'proceso_id' => $orden->proceso_id,
                    'documento_contrato_id' => $documento->id,
                    'compromiso_presupuestario_id' => $compromiso?->id, 'importe_declarado' => $importe,
                    'naturaleza_acto' => $naturaleza, 'motivo' => $motivo, 'sha256' => $sha256,
                    'preparada_por_id' => $actor->id, 'created_at' => now(),
                ]);
                $actuacion->save();
                $this->auditoria->registrarContrato('contrato.actuacion_preparada', $actual, $actor,
                    ['version', 'documento'], ['version' => $version, 'documento_id' => $documento->id]);

                return $actuacion;
            });
        } catch (UniqueConstraintViolationException $error) {
            $previa = ActuacionContractual::query()->where('token_envio', $token)->first();
            if ($previa === null) {
                throw $error;
            }

            return $this->mismoEnvio($previa, $actor, $contrato, $datos);
        }
    }

    private function mismoEnvio(ActuacionContractual $previa, User $actor, Contrato $contrato, array $datos): ActuacionContractual
    {
        if ((int) $previa->contrato_id !== (int) $contrato->id || (int) $previa->preparada_por_id !== (int) $actor->id
            || (int) $previa->version_contrato !== (int) ($datos['version_contrato'] ?? 0)
            || $previa->tipo !== ($datos['tipo'] ?? null)
            || (int) $previa->documento_contrato_id !== (int) ($datos['documento_contrato_id'] ?? 0)
            || $previa->motivo !== trim((string) ($datos['motivo'] ?? ''))
            || (int) $previa->compromiso_presupuestario_id !== (int) ($datos['compromiso_presupuestario_id'] ?? 0)
            || (($previa->importe_declarado === null) !== (($datos['importe_declarado'] ?? null) === null))
            || ($previa->importe_declarado !== null && ! Dinero::iguales($previa->importe_declarado, $datos['importe_declarado'] ?? null))
            || $previa->naturaleza_acto !== ($datos['naturaleza_acto'] ?? null)) {
            throw ValidationException::withMessages(['token_envio' => 'El token pertenece a otra actuación contractual.']);
        }

        return $previa;
    }
}
