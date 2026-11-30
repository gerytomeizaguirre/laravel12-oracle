<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\FacultadEconomica;
use App\Models\CierreFinanciero;
use App\Models\EvidenciaCorreccionEconomica;
use App\Models\Operacion;
use App\Models\ReaperturaCierreFinanciero;
use App\Models\User;
use App\Queries\Notificaciones\DestinatariosAviso;
use App\Queries\Presupuestos\FacultadesEconomicas;
use App\Support\Presupuestos\ArchivoComprobante;
use App\Support\Presupuestos\DecisionesFinancieras;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * D-20: reapertura de un cierre financiero confirmado, como acto nuevo vinculado al cierre original.
 * - solicitar: el gestor económico, con motivo y evidencia privada, sobre el cierre vigente de una orden que todavía no
 *   es terminal (una orden finalizada o cancelada nunca se reabre). Una sola solicitud abierta por cierre.
 * - autorizar / denegar: un conciliador con designación ordinaria vigente, distinto del solicitante (D-21) y, mientras
 *   D-21 no se ratifique, también distinto de quien confirmó el cierre (regla protectora provisional, configurable solo
 *   por código: config/decisiones_financieras.php). Se revalida con filas bloqueadas que el cierre siga vigente, que la
 *   orden no sea terminal y que la solicitud no haya cambiado (huella).
 * - Autorizada: el cierre original conserva todos sus datos y su fotografía certificada, pero deja de estar vigente; la
 *   orden pasa al ciclo de conciliación siguiente, admite de nuevo movimientos ordinarios y el requisito financiero de
 *   la finalización (ControlFinancieroCierre) vuelve a quedar pendiente. Nunca se modifican importes certificados.
 * - retirar: el gestor deja sin efecto una solicitud pendiente, sin borrarla.
 * Orden de bloqueo: operación → cierre → reapertura.
 */
class GestionReaperturaCierre
{
    public function __construct(private BloquearPresupuesto $bloquear, private FacultadesEconomicas $facultades, private RegistrarAuditoria $auditoria,
        private AvisarSinDecisorIndependiente $sinDecisor, private DestinatariosAviso $destinatarios) {}

    public function solicitar(User $actor, Operacion $orden, int $cierreId, ?string $motivo, UploadedFile $evidencia, string $token): ReaperturaCierreFinanciero
    {
        $token = self::token($token);
        $motivo = self::texto($motivo, 'motivo_reapertura', 'Indica el motivo de la reapertura (entre 5 y 2,000 caracteres).');
        $meta = ArchivoComprobante::inspeccionar($evidencia);
        $ruta = ArchivoComprobante::rutaNueva('reaperturas-cierre', $cierreId, $meta['extension']);

        return $this->unico(fn () => ArchivoComprobante::conCompensacion($evidencia, $ruta, fn (\Closure $escribir) => DB::transaction(
            function () use ($actor, $orden, $cierreId, $motivo, $meta, $ruta, $token, $escribir) {
                self::exigirNoTerminal($orden);
                $orden = $this->bloquear->orden($actor, $orden, permitirCerrada: true);
                $cierre = CierreFinanciero::query()->whereKey($cierreId)->where('operacion_id', $orden->id)->lockForUpdate()->firstOrFail();
                if (($previa = ReaperturaCierreFinanciero::query()->where('token_envio', $token)->first()) !== null) {
                    if ($previa->cierre_financiero_id !== $cierre->id || $previa->solicitado_por_id !== (int) $actor->id
                        || $previa->motivo !== $motivo || $previa->evidencia?->sha256 !== $meta['sha256']) {
                        throw ValidationException::withMessages(['token_envio' => 'Este formulario se utilizó con otros datos.']);
                    }

                    return $previa;
                }
                $this->exigirTokenLibre($token);
                if (! $cierre->vigente()) {
                    throw ValidationException::withMessages(['cierre' => 'Solo se reabre el cierre financiero confirmado y vigente de la orden.']);
                }
                if (ReaperturaCierreFinanciero::query()->where('abierta_cierre_id', $cierre->id)->exists()) {
                    throw ValidationException::withMessages(['motivo_reapertura' => 'Ya hay una solicitud de reapertura pendiente para este cierre.']);
                }
                if (EvidenciaCorreccionEconomica::query()->where('sha256', $meta['sha256'])->whereIn('reapertura_cierre_financiero_id',
                    ReaperturaCierreFinanciero::query()->select('id')->where('cierre_financiero_id', $cierre->id)
                        ->where('estado', '<>', ReaperturaCierreFinanciero::RETIRADA))->exists()) {
                    throw ValidationException::withMessages(['archivo' => 'Ese archivo ya es la evidencia de otra reapertura de este cierre: aporta la constancia propia de esta solicitud.']);
                }
                $reapertura = (new ReaperturaCierreFinanciero)->forceFill([
                    'operacion_id' => $orden->id, 'cierre_financiero_id' => $cierre->id, 'abierta_cierre_id' => $cierre->id,
                    'motivo' => $motivo, 'huella' => self::huella($cierre, $motivo), 'estado' => ReaperturaCierreFinanciero::SOLICITADA,
                    'solicitado_por_id' => $actor->id, 'solicitado_at' => now(), 'token_envio' => $token,
                ]);
                $reapertura->save();
                $reapertura->forceFill(['codigo' => sprintf('RCF-%d-%06d', now(Operacion::ZONA)->year, $reapertura->id)])->save();
                $escribir();
                $archivo = (new EvidenciaCorreccionEconomica)->forceFill(['reapertura_cierre_financiero_id' => $reapertura->id,
                    'nombre_original' => $meta['nombre'], 'ruta' => $ruta, 'mime' => $meta['mime'], 'tamano' => $meta['tamano'],
                    'sha256' => $meta['sha256'], 'registrado_por_id' => $actor->id, 'created_at' => now()]);
                $archivo->save();
                $this->auditar('cierre_financiero.reapertura_solicitada', $cierre, $actor, [
                    'reapertura_id' => $reapertura->id, 'evidencia_id' => $archivo->id, 'estado' => ['antes' => null, 'despues' => $reapertura->estado],
                ]);
                $this->sinDecisor->avisarSiFalta($orden, $actor, 'reapertura-cierre-'.$reapertura->id,
                    $this->destinatarios->conciliadoresCierre($orden, self::excluidos($cierre, (int) $actor->id)));

                return $reapertura;
            })));
    }

    public function autorizar(User $actor, Operacion $orden, int $reaperturaId, string $token): ReaperturaCierreFinanciero
    {
        return $this->decidir($actor, $orden, $reaperturaId, $token, null);
    }

    public function denegar(User $actor, Operacion $orden, int $reaperturaId, ?string $motivo, string $token): ReaperturaCierreFinanciero
    {
        return $this->decidir($actor, $orden, $reaperturaId, $token,
            self::texto($motivo, 'motivo_decision', 'Indica el motivo de la denegación (entre 5 y 2,000 caracteres).'));
    }

    public function retirar(User $actor, Operacion $orden, int $reaperturaId, string $token): ReaperturaCierreFinanciero
    {
        $token = self::token($token);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $reaperturaId, $token) {
            $orden = $this->bloquear->orden($actor, $orden, permitirCerrada: true);
            $reapertura = ReaperturaCierreFinanciero::query()->whereKey($reaperturaId)->where('operacion_id', $orden->id)->lockForUpdate()->firstOrFail();
            if ($reapertura->estado === ReaperturaCierreFinanciero::RETIRADA && $reapertura->token_retiro === $token) {
                return $reapertura;
            }
            $this->exigirTokenLibre($token);
            if (! $reapertura->abierta()) {
                throw ValidationException::withMessages(['reapertura' => 'La solicitud de reapertura ya fue resuelta.']);
            }
            $reapertura->forceFill(['estado' => ReaperturaCierreFinanciero::RETIRADA, 'abierta_cierre_id' => null,
                'retirado_por_id' => $actor->id, 'retirado_at' => now(), 'token_retiro' => $token])->save();
            $this->auditar('cierre_financiero.reapertura_retirada', $reapertura->cierre()->firstOrFail(), $actor, [
                'reapertura_id' => $reapertura->id, 'estado' => ['antes' => ReaperturaCierreFinanciero::SOLICITADA, 'despues' => $reapertura->estado],
            ]);

            return $reapertura;
        }));
    }

    /** Autorización ($motivo null) o denegación con motivo, con las mismas condiciones de elegibilidad e independencia. */
    private function decidir(User $actor, Operacion $orden, int $reaperturaId, string $token, ?string $motivo): ReaperturaCierreFinanciero
    {
        $token = self::token($token);
        $destino = $motivo === null ? ReaperturaCierreFinanciero::AUTORIZADA : ReaperturaCierreFinanciero::DENEGADA;

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $reaperturaId, $token, $motivo, $destino) {
            self::exigirNoTerminal($orden);
            $orden = $this->bloquear->orden($actor, $orden, 'decidirCierreFinanciero', permitirCerrada: true);
            $previa = ReaperturaCierreFinanciero::query()->whereKey($reaperturaId)->where('operacion_id', $orden->id)->firstOrFail();
            $cierre = CierreFinanciero::query()->whereKey($previa->cierre_financiero_id)->lockForUpdate()->firstOrFail();
            $reapertura = ReaperturaCierreFinanciero::query()->whereKey($previa->id)->lockForUpdate()->firstOrFail();
            if ($reapertura->estado === $destino && $reapertura->token_decision === $token && $reapertura->decidido_por_id === (int) $actor->id) {
                return $reapertura;
            }
            $this->exigirTokenLibre($token);
            if (! $reapertura->abierta() || ! hash_equals($reapertura->huella, self::huella($cierre, $reapertura->motivo))) {
                throw ValidationException::withMessages(['reapertura' => 'La solicitud de reapertura ya fue resuelta o cambió. Recarga el resumen.']);
            }
            if (! $cierre->vigente()) {
                throw ValidationException::withMessages(['reapertura' => 'El cierre ya no es el vigente de la orden: la solicitud no procede.']);
            }
            // D-21: separación general (solicitante ≠ decisor) y, como regla protectora provisional, sin el confirmador.
            if ($reapertura->solicitado_por_id === (int) $actor->id) {
                throw ValidationException::withMessages(['reapertura' => 'No puedes decidir una reapertura que solicitaste: debe hacerlo otro conciliador designado.']);
            }
            $excluye = DecisionesFinancieras::excluirConfirmadorEnReapertura();
            if ($excluye && (int) $cierre->confirmado_por_id === (int) $actor->id) {
                throw ValidationException::withMessages(['reapertura' => 'Confirmaste este cierre: su reapertura la decide otro conciliador designado'
                    .(DecisionesFinancieras::d21Pendiente() ? ' (regla protectora provisional mientras D-21 no se ratifique).' : '.')]);
            }
            if (! $this->facultades->tiene($actor, $orden, FacultadEconomica::Conciliador)) {
                throw ValidationException::withMessages(['reapertura' => 'No tienes una designación vigente de conciliador para esta orden.']);
            }
            $reapertura->forceFill(['estado' => $destino, 'abierta_cierre_id' => null,
                'reabierto_cierre_id' => $motivo === null ? $cierre->id : null, 'motivo_decision' => $motivo,
                'decidido_por_id' => $actor->id, 'decidido_at' => now(), 'excluye_confirmador' => $excluye, 'token_decision' => $token])->save();
            $this->auditar($motivo === null ? 'cierre_financiero.reabierto' : 'cierre_financiero.reapertura_denegada', $cierre, $actor, [
                'reapertura_id' => $reapertura->id, 'excluye_confirmador' => $excluye,
                'estado' => ['antes' => ReaperturaCierreFinanciero::SOLICITADA, 'despues' => $destino],
                'ciclo_nuevo' => $motivo === null ? CierreFinanciero::cicloActual((int) $orden->id) : null,
            ]);

            return $reapertura;
        }));
    }

    /** @return list<int> quienes no deciden: solicitante y, si la regla D-21 se aplica, el confirmador del cierre */
    public static function excluidos(CierreFinanciero $cierre, int $solicitante): array
    {
        return array_values(array_unique(array_filter([$solicitante,
            DecisionesFinancieras::excluirConfirmadorEnReapertura() ? (int) $cierre->confirmado_por_id : 0])));
    }

    private static function exigirNoTerminal(Operacion $orden): void
    {
        $estado = Operacion::query()->whereKey($orden->getKey())->firstOrFail()->estado;
        if ($estado->terminal()) {
            throw ValidationException::withMessages(['reapertura' => "La orden está «{$estado->etiqueta()}»: una orden finalizada o cancelada no se reabre. "
                .'Un ajuste posterior al cierre es un acto distinto (D-22), pendiente de la facultad institucional (D-23).']);
        }
    }

    private static function huella(CierreFinanciero $cierre, string $motivo): string
    {
        return hash('sha256', json_encode([$cierre->id, $cierre->operacion_id, $cierre->ciclo, $cierre->estado->value, $cierre->huella,
            (string) $cierre->huella_decision, $motivo], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function exigirTokenLibre(string $token): void
    {
        if (ReaperturaCierreFinanciero::query()->where(fn ($q) => $q->where('token_envio', $token)->orWhere('token_decision', $token)
            ->orWhere('token_retiro', $token))->exists()) {
            throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue utilizado para otra operación. Recarga el resumen.']);
        }
    }

    /** Auditoría sobre el cierre original: IDs, estados y la aplicación de la regla D-21; nunca motivos ni evidencias. */
    private function auditar(string $evento, CierreFinanciero $cierre, User $actor, array $valores): void
    {
        $this->auditoria->registrarCierreFinanciero($evento, $cierre, $actor, ['estado'], array_filter($valores, fn ($v) => $v !== null) + [
            'codigo' => $cierre->codigo, 'operacion_id' => $cierre->operacion_id, 'cierre_id' => $cierre->id, 'huella' => $cierre->huella,
            'tipo' => $cierre->tipo, 'ciclo' => $cierre->ciclo,
        ]);
    }

    private static function texto(?string $texto, string $campo, string $mensaje): string
    {
        $texto = trim((string) $texto);
        if (mb_strlen($texto) < 5 || mb_strlen($texto) > 2000) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }

        return $texto;
    }

    private static function token(string $token): string
    {
        if (! Str::isUuid($token)) {
            throw ValidationException::withMessages(['token_envio' => 'Token de envío inválido.']);
        }

        return GestionGastos::token($token);
    }

    private function unico(\Closure $operacion): mixed
    {
        try {
            return $operacion();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['reapertura' => 'Esta operación ya fue registrada por otro envío o ya hay una solicitud pendiente. Recarga el resumen.']);
        }
    }
}
