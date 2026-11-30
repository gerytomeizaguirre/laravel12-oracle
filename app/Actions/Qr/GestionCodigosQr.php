<?php

namespace App\Actions\Qr;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Activo;
use App\Models\CodigoQr;
use App\Models\Recurso;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Fase 5 (D-09, B-14): generar, regenerar e invalidar el QR opaco de un activo o recurso. Cada operación bloquea la
 * fila de la ficha (serializa solicitudes concurrentes), vuelve a autorizar con la ficha leída, escribe y audita en
 * la misma transacción. Regenerar invalida el anterior (deja de resolver) y lo conserva. El token nunca se audita.
 */
class GestionCodigosQr
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** Genera el primer QR o lo regenera; regenerar exige motivo. */
    public function generar(User $actor, Activo|Recurso $ficha, ?string $motivo): CodigoQr
    {
        return DB::transaction(function () use ($actor, $ficha, $motivo) {
            $ficha = $this->bloquear($ficha);
            Gate::forUser($actor)->authorize('gestionar', [CodigoQr::class, $ficha]);
            $anterior = $this->vigente($ficha);
            if ($anterior && blank($motivo)) {
                throw ValidationException::withMessages(['motivo' => 'Indica el motivo de la regeneración: el código anterior dejará de funcionar.']);
            }
            if ($anterior) {
                $this->anular($anterior, $actor, (string) $motivo);
            }
            $codigo = new CodigoQr;
            $codigo->forceFill([
                'token' => self::nuevoToken(),
                'activo_id' => $ficha instanceof Activo ? $ficha->id : null,
                'recurso_id' => $ficha instanceof Recurso ? $ficha->id : null,
                'clave_vigente' => CodigoQr::clave($ficha),
                'estado' => CodigoQr::VIGENTE,
                'generado_por_id' => $actor->id,
            ])->save();
            $this->auditar($ficha, $anterior ? 'qr_regenerado' : 'qr_generado', $actor,
                ['codigo_qr_id' => $codigo->id] + ($anterior ? ['codigo_qr_anterior_id' => $anterior->id] : []));

            return $codigo;
        });
    }

    /** Invalida el QR vigente sin sustituirlo (p. ej., etiqueta extraviada o retirada); exige motivo. */
    public function invalidar(User $actor, Activo|Recurso $ficha, string $motivo): void
    {
        DB::transaction(function () use ($actor, $ficha, $motivo) {
            $ficha = $this->bloquear($ficha);
            Gate::forUser($actor)->authorize('gestionar', [CodigoQr::class, $ficha]);
            $vigente = $this->vigente($ficha);
            if (! $vigente) {
                throw ValidationException::withMessages(['motivo' => 'La ficha no tiene un código QR vigente.']);
            }
            $this->anular($vigente, $actor, $motivo);
            $this->auditar($ficha, 'qr_invalidado', $actor, ['codigo_qr_anterior_id' => $vigente->id]);
        });
    }

    /** 32 bytes aleatorios en base64url sin relleno (43 caracteres): no derivan del ID, del código ni de datos personales. */
    public static function nuevoToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function bloquear(Activo|Recurso $ficha): Activo|Recurso
    {
        return $ficha::query()->whereKey($ficha->getKey())->lockForUpdate()->firstOrFail();
    }

    private function vigente(Activo|Recurso $ficha): ?CodigoQr
    {
        return CodigoQr::query()->where('clave_vigente', CodigoQr::clave($ficha))->lockForUpdate()->first();
    }

    private function anular(CodigoQr $codigo, User $actor, string $motivo): void
    {
        $codigo->forceFill([
            'estado' => CodigoQr::INVALIDADO, 'clave_vigente' => null, 'invalidado_por_id' => $actor->id,
            'invalidado_at' => now(), 'motivo_invalidacion' => mb_substr(trim($motivo), 0, 500),
        ])->save();
    }

    private function auditar(Activo|Recurso $ficha, string $accion, User $actor, array $valores): void
    {
        if ($ficha instanceof Activo) {
            $this->auditoria->registrarActivos('activo.'.$accion, $ficha, $actor, ['qr'], $valores);
        } else {
            $this->auditoria->registrarRecurso('recurso.'.$accion, $ficha, $actor, ['qr'], $valores);
        }
    }
}
