<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\FacultadEconomica;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\CompromisoPresupuestario;
use App\Models\MovimientoCompromiso;
use App\Models\Operacion;
use App\Models\SolicitudCierreCompromiso;
use App\Models\User;
use App\Queries\Notificaciones\DestinatariosAviso;
use App\Queries\Presupuestos\FacultadesEconomicas;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * D-14 (D-05 §3.2): toda liberación o cancelación de un compromiso, tenga o no gastos, y toda reducción de su importe
 * vigente (liberación parcial, sin gastos confirmados), la solicita el gestor con motivo y
 * la autoriza un aprobador económico independiente con designación ordinaria vigente. La solicitud fija el estado del
 * compromiso que se revisó (huella): si cambia antes de autorizar, la autorización se rechaza. El movimiento resultante
 * lo registra quien autoriza, con el motivo de la solicitud. Orden de bloqueo: operación → presupuesto → compromiso →
 * solicitud.
 */
class GestionCierreCompromiso
{
    public function __construct(private ServicioCompromisos $servicio, private CerrarCompromiso $cerrar, private AjustarCompromiso $ajustar,
        private BloquearPresupuesto $bloquear, private FacultadesEconomicas $facultades, private RegistrarAuditoria $auditoria,
        private AvisarSinDecisorIndependiente $sinDecisor, private DestinatariosAviso $destinatarios) {}

    public function solicitar(User $actor, Operacion $orden, int $compromisoId, TipoMovimientoCompromiso $tipo, ?string $motivo, string $token, mixed $importe = null): SolicitudCierreCompromiso
    {
        $token = $this->token($token);
        $motivo = ServicioCompromisos::motivo($motivo);
        $reduccion = $tipo === TipoMovimientoCompromiso::Reduccion;
        $importe = $reduccion ? ServicioCompromisos::importe($importe) : null;

        return $this->unica(fn () => DB::transaction(function () use ($actor, $orden, $compromisoId, $tipo, $motivo, $token, $reduccion, $importe) {
            [$orden, $presupuesto] = $this->servicio->bloquear($actor, $orden);
            $compromiso = $this->servicio->compromiso($presupuesto, $compromisoId);
            $huella = self::huella($compromiso, $tipo, $motivo, $importe);
            if (($previa = SolicitudCierreCompromiso::query()->where('token_envio', $token)->first()) !== null) {
                // Reintento: mismo compromiso, autor, tipo y motivo (el estado pudo cambiar si ya se autorizó).
                if ($previa->compromiso_presupuestario_id !== $compromiso->id || $previa->solicitado_por_id !== (int) $actor->id
                    || $previa->tipo !== $tipo->value || $previa->motivo !== $motivo
                    || ($previa->importe === null ? null : (string) Dinero::normalizar($previa->importe)) !== $importe) {
                    throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue utilizado para otra operación. Actualiza la página.']);
                }

                return $previa;
            }
            if (MovimientoCompromiso::query()->where('token_envio', $token)->exists()) {
                throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue utilizado para otra operación. Actualiza la página.']);
            }
            $reduccion ? $this->ajustar->exigirReducible($compromiso, $importe) : $this->cerrar->exigirCerrable($compromiso, $tipo);
            if (SolicitudCierreCompromiso::query()->where('abierta_compromiso_presupuestario_id', $compromiso->id)->exists()) {
                throw ValidationException::withMessages(['estado' => "El compromiso {$compromiso->codigo} ya tiene una solicitud de liberación, cancelación o reducción pendiente."]);
            }
            $solicitud = (new SolicitudCierreCompromiso)->forceFill([
                'compromiso_presupuestario_id' => $compromiso->id, 'abierta_compromiso_presupuestario_id' => $compromiso->id,
                'tipo' => $tipo->value, 'importe' => $importe, 'motivo' => $motivo, 'huella' => $huella, 'estado' => SolicitudCierreCompromiso::SOLICITADA,
                'solicitado_por_id' => $actor->id, 'solicitado_at' => now(), 'token_envio' => $token,
            ]);
            $solicitud->save();
            $this->auditar('compromiso.cierre_solicitado', $compromiso, $actor, $solicitud);
            // D6: sin aprobador independiente elegible, la solicitud queda pendiente y se avisa al Administrador.
            $this->sinDecisor->avisarSiFalta($orden, $actor, 'cierre-compromiso-'.$solicitud->id,
                $this->destinatarios->autorizadoresCierreCompromiso($orden, [(int) $actor->id]));

            return $solicitud;
        }));
    }

    public function autorizar(User $actor, Operacion $orden, int $compromisoId, int $solicitudId, string $token): CompromisoPresupuestario
    {
        $token = $this->token($token);

        return $this->unica(fn () => DB::transaction(function () use ($actor, $orden, $compromisoId, $solicitudId, $token) {
            $orden = $this->bloquear->orden($actor, $orden, 'autorizarCierreCompromiso');
            $presupuesto = $this->bloquear->presupuesto($orden);
            $compromiso = $this->servicio->compromiso($presupuesto, $compromisoId);
            $solicitud = SolicitudCierreCompromiso::query()->whereKey($solicitudId)
                ->where('compromiso_presupuestario_id', $compromiso->id)->lockForUpdate()->firstOrFail();
            if ($solicitud->estado === SolicitudCierreCompromiso::AUTORIZADA && $solicitud->token_decision === $token
                && $solicitud->autorizado_por_id === (int) $actor->id) {
                return $compromiso;
            }
            if (SolicitudCierreCompromiso::query()->where('token_decision', $token)->exists()
                || MovimientoCompromiso::query()->where('token_envio', $token)->exists()) {
                throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue utilizado para otra operación. Actualiza la página.']);
            }
            $tipo = TipoMovimientoCompromiso::from($solicitud->tipo);
            $importe = $solicitud->importe === null ? null : (string) Dinero::normalizar($solicitud->importe);
            if (! $solicitud->abierta() || ! hash_equals($solicitud->huella, self::huella($compromiso, $tipo, $solicitud->motivo, $importe))) {
                throw ValidationException::withMessages(['estado' => 'La solicitud ya fue resuelta o el compromiso cambió desde que se solicitó. Recarga la página.']);
            }
            // D5: quien solicitó no autoriza.
            if ($solicitud->solicitado_por_id === (int) $actor->id) {
                throw ValidationException::withMessages(['estado' => 'La liberación, cancelación o reducción requiere la autorización de una persona distinta de quien la solicitó.']);
            }
            if (! $this->facultades->tiene($actor, $orden, FacultadEconomica::Aprobador)) {
                throw ValidationException::withMessages(['estado' => 'No tienes una designación vigente de aprobador económico para esta orden.']);
            }
            // El cierre o la reducción revalidan estado, contrato y gastos confirmados con el compromiso bloqueado.
            $solicitud->forceFill(['estado' => SolicitudCierreCompromiso::AUTORIZADA, 'abierta_compromiso_presupuestario_id' => null,
                'autorizado_por_id' => $actor->id, 'autorizado_at' => now(), 'token_decision' => $token])->save();
            $resultado = $tipo === TipoMovimientoCompromiso::Reduccion
                ? $this->ajustar->reducir($actor, $presupuesto, $compromiso->id, (string) $importe, $solicitud->motivo, $token)
                : $this->cerrar->cerrar($actor, $presupuesto, $compromiso->id, $tipo, $solicitud->motivo, $token);
            $this->auditar('compromiso.cierre_autorizado', $resultado, $actor, $solicitud);

            return $resultado;
        }));
    }

    public function retirar(User $actor, Operacion $orden, int $compromisoId, int $solicitudId, string $token): SolicitudCierreCompromiso
    {
        $token = $this->token($token);

        return $this->unica(fn () => DB::transaction(function () use ($actor, $orden, $compromisoId, $solicitudId, $token) {
            [, $presupuesto] = $this->servicio->bloquear($actor, $orden);
            $compromiso = $this->servicio->compromiso($presupuesto, $compromisoId);
            $solicitud = SolicitudCierreCompromiso::query()->whereKey($solicitudId)
                ->where('compromiso_presupuestario_id', $compromiso->id)->lockForUpdate()->firstOrFail();
            if ($solicitud->estado === SolicitudCierreCompromiso::RETIRADA && $solicitud->token_retiro === $token) {
                return $solicitud;
            }
            if (! $solicitud->abierta()) {
                throw ValidationException::withMessages(['estado' => 'La solicitud ya fue resuelta.']);
            }
            $this->retirarSolicitud($solicitud, $actor, $token);
            $this->auditar('compromiso.cierre_retirado', $compromiso, $actor, $solicitud);

            return $solicitud;
        }));
    }

    /**
     * Cancelación de la orden (CompromisosDeOperacion): la solicitud abierta de un compromiso propuesto que se cancela
     * por esa vía queda retirada en la misma transacción, con constancia (no se autoriza nada).
     */
    public function retirarPorCancelacionDeOrden(User $actor, CompromisoPresupuestario $compromiso): void
    {
        $solicitud = SolicitudCierreCompromiso::query()->where('abierta_compromiso_presupuestario_id', $compromiso->id)->lockForUpdate()->first();
        if ($solicitud === null) {
            return;
        }
        $this->retirarSolicitud($solicitud, $actor, (string) Str::uuid());
        $this->auditar('compromiso.cierre_retirado', $compromiso, $actor, $solicitud);
    }

    public static function huella(CompromisoPresupuestario $compromiso, TipoMovimientoCompromiso $tipo, string $motivo, ?string $importe = null): string
    {
        return hash('sha256', json_encode([$compromiso->id, $compromiso->estado->value, (string) Dinero::normalizar($compromiso->importe_vigente),
            $compromiso->contrato_id, $tipo->value, $motivo, $importe], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function retirarSolicitud(SolicitudCierreCompromiso $solicitud, User $actor, string $token): void
    {
        $solicitud->forceFill(['estado' => SolicitudCierreCompromiso::RETIRADA, 'abierta_compromiso_presupuestario_id' => null,
            'retirado_por_id' => $actor->id, 'retirado_at' => now(), 'token_retiro' => $token])->save();
    }

    private function auditar(string $accion, CompromisoPresupuestario $compromiso, User $actor, SolicitudCierreCompromiso $solicitud): void
    {
        $this->auditoria->registrarCompromiso($accion, $compromiso, $actor, ['estado', 'motivo'], [
            'codigo' => $compromiso->codigo, 'operacion_id' => (int) $compromiso->operacion_id, 'solicitud_id' => $solicitud->id,
            'tipo' => $solicitud->tipo, 'estado' => $compromiso->estado->value,
            'importe' => $solicitud->importe === null ? null : (string) Dinero::normalizar($solicitud->importe),
        ]);
    }

    private function token(string $token): string
    {
        if (! Str::isUuid($token)) {
            throw ValidationException::withMessages(['token_envio' => 'El formulario caducó. Actualiza la página.']);
        }

        return (string) ServicioCompromisos::token($token);
    }

    private function unica(\Closure $operacion): mixed
    {
        try {
            return $operacion();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Esta operación ya fue enviada. Actualiza la página.']);
        }
    }
}
