<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\ActoDesignacion;
use App\Enums\EstadoGasto;
use App\Enums\EstadoPago;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\SolicitudPago;
use App\Models\User;
use App\Queries\Notificaciones\DestinatariosAviso;
use App\Queries\Presupuestos\FacultadesEconomicas;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** D-05: solicitud y autorización independientes ligadas a los datos económicos del borrador. */
class TramitarSolicitudPago
{
    public function __construct(private BloquearPresupuesto $bloquear, private FacultadesEconomicas $facultades,
        private RegistrarAuditoria $auditoria, private RevocarDesignacionesEconomicas $revocaciones,
        private AvisarSinDecisorIndependiente $sinDecisor, private DestinatariosAviso $destinatarios) {}

    public static function huella(Pago $pago): string
    {
        return hash('sha256', json_encode([
            $pago->id, $pago->operacion_id, $pago->gasto_id, $pago->version, $pago->importe, $pago->moneda_id,
            $pago->fecha_pago->toDateString(), $pago->metodo->value, $pago->proveedor_id,
            $pago->referencia, $pago->observacion,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function solicitar(User $actor, Operacion $orden, int $pagoId, int $version, string $token): SolicitudPago
    {
        $token = $this->token($token);

        try {
            return DB::transaction(function () use ($actor, $orden, $pagoId, $version, $token) {
                $orden = $this->bloquear->orden($actor, $orden);
                $presupuesto = $this->bloquear->presupuesto($orden);
                $pago = Pago::query()->whereKey($pagoId)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail();
                $huella = self::huella($pago);
                if (($previa = SolicitudPago::query()->where('token_envio', $token)->first()) !== null) {
                    if ($previa->pago_id !== $pago->id || $previa->solicitado_por_id !== $actor->id || ! hash_equals($previa->huella, $huella)) {
                        throw ValidationException::withMessages(['token_envio' => 'Este formulario se utilizó con otros datos.']);
                    }

                    return $previa;
                }
                if ($pago->estado !== EstadoPago::Borrador || $pago->version !== $version
                    || $pago->gasto()->where('estado', EstadoGasto::Confirmado->value)->doesntExist()) {
                    throw ValidationException::withMessages(['version' => 'El borrador o su gasto cambiaron. Recarga el expediente.']);
                }
                if (SolicitudPago::query()->where('abierta_pago_id', $pago->id)->exists()) {
                    throw ValidationException::withMessages(['pago' => 'Ya hay una solicitud vigente para este borrador.']);
                }
                $solicitud = (new SolicitudPago)->forceFill([
                    'pago_id' => $pago->id, 'abierta_pago_id' => $pago->id, 'version_pago' => $version,
                    'huella' => $huella, 'estado' => 'solicitada', 'solicitado_por_id' => $actor->id,
                    'solicitado_at' => now(), 'token_envio' => $token,
                ]);
                $solicitud->save();
                $this->auditoria->registrarPago('pago.autorizacion_solicitada', $pago, $actor, ['estado'], [
                    'solicitud_pago_id' => $solicitud->id, 'version_pago' => $version, 'huella' => $huella,
                ]);
                // D6: sin aprobador independiente elegible, la solicitud queda pendiente y se avisa al Administrador.
                $this->sinDecisor->avisarSiFalta($orden, $actor, 'solicitud-pago-'.$solicitud->id,
                    $this->destinatarios->decisoresPago($orden, [(int) $actor->id, ...self::participantesPago($pago)]));

                return $solicitud;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['pago' => 'La solicitud ya se registró. Recarga el expediente.']);
        }
    }

    public function autorizar(User $actor, Operacion $orden, int $pagoId, int $solicitudId, string $token): SolicitudPago
    {
        $token = $this->token($token);

        try {
            return DB::transaction(function () use ($actor, $orden, $pagoId, $solicitudId, $token) {
                $orden = $this->bloquear->orden($actor, $orden, 'autorizarPago');
                $presupuesto = $this->bloquear->presupuesto($orden);
                $pago = Pago::query()->whereKey($pagoId)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail();
                $solicitud = SolicitudPago::query()->whereKey($solicitudId)->where('pago_id', $pago->id)->lockForUpdate()->firstOrFail();
                if ($solicitud->estado === 'autorizada' && $solicitud->token_decision === $token && $solicitud->autorizado_por_id === $actor->id) {
                    return $solicitud;
                }
                if ($solicitud->estado !== 'solicitada' || $solicitud->abierta_pago_id !== $pago->id
                    || $pago->estado !== EstadoPago::Borrador || $pago->version !== $solicitud->version_pago
                    || ! hash_equals($solicitud->huella, self::huella($pago))) {
                    throw ValidationException::withMessages(['solicitud' => 'La solicitud ya fue decidida o cambió el borrador. Solicita una nueva autorización.']);
                }
                // D5 (B-06): no autoriza quien solicitó, creó o editó el borrador (participación registrada en la bitácora).
                if ($solicitud->solicitado_por_id === $actor->id || in_array((int) $actor->id, self::participantesPago($pago), true)) {
                    throw ValidationException::withMessages(['solicitud' => 'La autorización requiere una persona distinta de quien solicitó, preparó o editó el pago.']);
                }
                // Revalidación con filas bloqueadas: designación ordinaria o excepción ligada a esta solicitud (D4).
                if (! $this->facultades->tieneParaActo($actor, $orden, ActoDesignacion::SolicitudPago, (int) $solicitud->id)) {
                    throw ValidationException::withMessages(['solicitud' => 'No tienes una designación económica vigente para autorizar este pago.']);
                }
                $solicitud->forceFill(['estado' => 'autorizada', 'autorizado_por_id' => $actor->id,
                    'autorizado_at' => now(), 'token_decision' => $token])->save();
                $this->auditoria->registrarPago('pago.autorizado', $pago, $actor, ['estado'], [
                    'solicitud_pago_id' => $solicitud->id, 'version_pago' => $pago->version, 'huella' => $solicitud->huella,
                ]);
                $this->revocaciones->agotarActo($actor, ActoDesignacion::SolicitudPago, (int) $solicitud->id);

                return $solicitud;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'La decisión ya se registró. Recarga el expediente.']);
        }
    }

    /** @return list<int> autor y editores del borrador de pago (el pago guarda el último; la bitácora, todos). */
    public static function participantesPago(Pago $pago): array
    {
        $editores = DB::table('eventos_auditoria')->where('entidad_tipo', 'pago')->where('entidad_id', $pago->id)
            ->whereIn('accion', ['pago.creado', 'pago.borrador_actualizado'])->whereNotNull('actor_id')
            ->distinct()->pluck('actor_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique(array_filter([(int) $pago->creado_por_id, (int) $pago->editado_por_id, ...$editores])));
    }

    public function exigirAutorizacion(Pago $pago): SolicitudPago
    {
        $solicitud = SolicitudPago::query()->where('abierta_pago_id', $pago->id)->lockForUpdate()->first();
        if ($solicitud === null || $solicitud->estado !== 'autorizada' || $solicitud->version_pago !== $pago->version
            || ! hash_equals($solicitud->huella, self::huella($pago))) {
            throw ValidationException::withMessages(['solicitud' => 'El desembolso requiere una autorización independiente vigente para esta versión del pago.']);
        }

        return $solicitud;
    }

    public function invalidar(Pago $pago, User $actor): void
    {
        $solicitud = SolicitudPago::query()->where('abierta_pago_id', $pago->id)->lockForUpdate()->first();
        if ($solicitud === null) {
            return;
        }
        $solicitud->forceFill(['estado' => 'desactualizada', 'abierta_pago_id' => null, 'desactualizado_at' => now()])->save();
        $this->auditoria->registrarPago('pago.autorizacion_desactualizada', $pago, $actor, ['estado'], [
            'solicitud_pago_id' => $solicitud->id,
        ]);
        // D4: la excepción no se traslada a la nueva solicitud que sustituya a esta.
        $this->revocaciones->agotarActo($actor, ActoDesignacion::SolicitudPago, (int) $solicitud->id);
    }

    private function token(string $token): string
    {
        if (! Str::isUuid($token)) {
            throw ValidationException::withMessages(['token_envio' => 'Token de envío inválido.']);
        }

        return GestionGastos::token($token);
    }
}
