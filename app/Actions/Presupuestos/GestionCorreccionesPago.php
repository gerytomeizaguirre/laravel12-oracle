<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoPago;
use App\Enums\FacultadEconomica;
use App\Models\AjustePoscierre;
use App\Models\ComprobanteGasto;
use App\Models\ComprobantePago;
use App\Models\EvidenciaCorreccionEconomica;
use App\Models\Gasto;
use App\Models\MovimientoPago;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\ReintegroPago;
use App\Models\SolicitudAnulacionPago;
use App\Models\SolicitudPago;
use App\Models\User;
use App\Queries\Notificaciones\DestinatariosAviso;
use App\Queries\Presupuestos\FacultadesEconomicas;
use App\Queries\Presupuestos\PagosRealizados;
use App\Support\Presupuestos\ArchivoComprobante;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * B-06: correcciones de un pago registrado mediante actos nuevos (P1, P3, P4), sin pagos negativos ni movimientos
 * bancarios: SIGO registra lo que ocurrió; no transfiere ni reclama dinero.
 * - Anulación acreditada (D-01): el desembolso no ocurrió o se registró por error. El gestor la solicita con motivo y
 *   evidencia; la autoriza un aprobador económico independiente y, en la misma transacción, el pago pasa a «anulado»
 *   (conserva todos sus datos y deja de contar como pagado). No autoriza quien solicitó, quien preparó, editó o
 *   registró el pago, ni quien autorizó su solicitud de pago original (D-02). Un pago con reintegros no se anula: el
 *   dinero salió.
 * - Reintegro (D-05): el dinero salió y vuelve, total o parcialmente. El gestor lo solicita con la evidencia del ingreso;
 *   lo autoriza un aprobador independiente (no quien solicitó, preparó, editó o registró el pago). Solo reduce el pagado
 *   neto; no cambia el gasto, el compromiso ni la disponibilidad. Si además disminuyó la obligación, el gasto se corrige
 *   por separado (D-06), sin automatismo.
 * - Corrección (D-03): anulación autorizada más un pago sustituto (`corrige_pago_id`) que sigue el circuito ordinario de
 *   GestionPagos y TramitarSolicitudPago.
 * Designación ordinaria de aprobador revalidada en cada transacción; las excepciones de otros actos no la sustituyen.
 * Orden de bloqueo: operación → presupuesto → gasto → pagos del gasto → pago → solicitud/reintegro.
 * D-22: en una orden terminal estos mismos actos solo proceden con un ajuste poscierre autorizado para ese pago y acto
 * (BloquearPresupuesto); se enlazan a él y, al autorizarse, lo marcan aplicado. No hay una segunda lógica económica.
 */
class GestionCorreccionesPago
{
    public function __construct(private BloquearPresupuesto $bloquear, private PagosRealizados $pagos, private FacultadesEconomicas $facultades,
        private RegistrarAuditoria $auditoria, private AvisarSinDecisorIndependiente $sinDecisor, private DestinatariosAviso $destinatarios) {}

    public function solicitarAnulacion(User $actor, Operacion $orden, int $pagoId, ?string $motivo, UploadedFile $evidencia, string $token): SolicitudAnulacionPago
    {
        $token = $this->token($token);
        $motivo = self::motivo($motivo, 'motivo_anulacion');
        $meta = ArchivoComprobante::inspeccionar($evidencia);
        $ruta = ArchivoComprobante::rutaNueva('correcciones-pago', $pagoId, $meta['extension']);

        return $this->unico(fn () => ArchivoComprobante::conCompensacion($evidencia, $ruta, fn (\Closure $escribir) => DB::transaction(
            function () use ($actor, $orden, $pagoId, $motivo, $meta, $ruta, $token, $escribir) {
                $orden = $this->bloquear->orden($actor, $orden, poscierre: [AjustePoscierre::ANULACION_PAGO, $pagoId]);
                $ajuste = $this->bloquear->ajustePoscierre($orden, AjustePoscierre::ANULACION_PAGO, $pagoId);
                $presupuesto = $this->bloquear->presupuesto($orden);
                [, $pago] = $this->pagoBloqueado($presupuesto->id, $pagoId);
                if (($previa = SolicitudAnulacionPago::query()->where('token_envio', $token)->first()) !== null) {
                    if ($previa->pago_id !== $pago->id || $previa->solicitado_por_id !== (int) $actor->id || $previa->motivo !== $motivo
                        || $previa->evidencia?->sha256 !== $meta['sha256']) {
                        throw ValidationException::withMessages(['token_envio' => 'Este formulario se utilizó con otros datos.']);
                    }

                    return $previa;
                }
                $this->exigirTokenLibre($token);
                if ($pago->estado !== EstadoPago::Registrado) {
                    throw ValidationException::withMessages(['motivo_anulacion' => 'Solo se anula un pago registrado como efectuado. Un borrador se cancela.']);
                }
                if (SolicitudAnulacionPago::query()->where('abierta_pago_id', $pago->id)->exists()) {
                    throw ValidationException::withMessages(['motivo_anulacion' => 'Ya hay una solicitud de anulación pendiente para este pago.']);
                }
                $this->exigirSinReintegros($pago);
                $this->exigirEvidencia($orden, $pago, $meta['sha256']);
                $solicitud = (new SolicitudAnulacionPago)->forceFill([
                    'pago_id' => $pago->id, 'abierta_pago_id' => $pago->id, 'motivo' => $motivo, 'huella' => self::huellaAnulacion($pago, $motivo),
                    'estado' => SolicitudAnulacionPago::SOLICITADA, 'solicitado_por_id' => $actor->id, 'solicitado_at' => now(), 'token_envio' => $token,
                    'ajuste_poscierre_id' => $ajuste?->id,
                ]);
                $solicitud->save();
                $evidencia = $this->guardarEvidencia($escribir, $actor, $meta, $ruta, ['solicitud_anulacion_pago_id' => $solicitud->id]);
                $this->auditar('pago.anulacion_solicitada', $pago, $actor, ['solicitud_id' => $solicitud->id, 'evidencia_id' => $evidencia->id,
                    'ajuste_poscierre_id' => $ajuste?->id]);
                // D6: sin aprobador independiente elegible, la solicitud queda pendiente y se avisa al Administrador.
                $this->sinDecisor->avisarSiFalta($orden, $actor, 'anulacion-pago-'.$solicitud->id,
                    $this->destinatarios->autorizadoresCorreccionPago($orden, [(int) $actor->id, ...self::incompatibles($pago, true)]));

                return $solicitud;
            })));
    }

    public function autorizarAnulacion(User $actor, Operacion $orden, int $pagoId, int $solicitudId, string $token): Pago
    {
        $token = $this->token($token);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $pagoId, $solicitudId, $token) {
            $orden = $this->bloquear->orden($actor, $orden, 'autorizarCorreccionPago', poscierre: [AjustePoscierre::ANULACION_PAGO, $pagoId]);
            $ajuste = $this->bloquear->ajustePoscierre($orden, AjustePoscierre::ANULACION_PAGO, $pagoId);
            $presupuesto = $this->bloquear->presupuesto($orden);
            [, $pago] = $this->pagoBloqueado($presupuesto->id, $pagoId);
            $solicitud = SolicitudAnulacionPago::query()->whereKey($solicitudId)->where('pago_id', $pago->id)->lockForUpdate()->firstOrFail();
            if ($solicitud->estado === SolicitudAnulacionPago::AUTORIZADA && $solicitud->token_decision === $token
                && $solicitud->autorizado_por_id === (int) $actor->id) {
                return $pago;
            }
            $this->exigirTokenLibre($token);
            $this->bloquear->exigirMismoAjuste($orden, $ajuste, $solicitud->ajuste_poscierre_id);
            if (! $solicitud->abierta() || $pago->estado !== EstadoPago::Registrado
                || ! hash_equals($solicitud->huella, self::huellaAnulacion($pago, $solicitud->motivo))) {
                throw ValidationException::withMessages(['solicitud' => 'La solicitud de anulación ya fue resuelta o el pago cambió. Recarga la ficha.']);
            }
            $this->exigirIndependiente($actor, $solicitud->solicitado_por_id, self::incompatibles($pago, true),
                'La anulación requiere un aprobador distinto de quien la solicitó, de quien preparó, editó o registró el pago y de quien autorizó su solicitud de pago.');
            if (! $this->facultades->tiene($actor, $orden, FacultadEconomica::Aprobador, $ajuste === null)) {
                throw ValidationException::withMessages(['solicitud' => 'No tienes una designación vigente de aprobador económico para esta orden.']);
            }
            $this->exigirSinReintegros($pago);
            $solicitud->forceFill(['estado' => SolicitudAnulacionPago::AUTORIZADA, 'abierta_pago_id' => null,
                'autorizado_por_id' => $actor->id, 'autorizado_at' => now(), 'token_decision' => $token])->save();
            // P1: transición registrada; el contenido del pago no cambia (el modelo protege el registrado, por eso se escribe aquí).
            $afectadas = Pago::query()->whereKey($pago->id)->where('estado', EstadoPago::Registrado->value)->toBase()
                ->update(['estado' => EstadoPago::Anulado->value, 'anulado_por_id' => $actor->id, 'anulado_at' => now(), 'updated_at' => now()]);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['solicitud' => 'El pago cambió mientras se procesaba. Recarga la ficha.']);
            }
            $pago->refresh();
            $movimiento = $pago->movimientos()->forceCreate(['tipo' => 'anulacion', 'token_envio' => $token,
                'huella' => hash('sha256', "anular-pago|{$actor->id}|{$orden->id}|{$pago->id}|{$solicitud->id}"), 'actor_id' => $actor->id, 'created_at' => now()]);
            $this->bloquear->aplicarAjuste($ajuste?->id);
            $this->auditar('pago.anulado', $pago, $actor, ['solicitud_id' => $solicitud->id, 'movimiento_id' => $movimiento->id,
                'estado' => ['antes' => EstadoPago::Registrado->value, 'despues' => EstadoPago::Anulado->value], 'ajuste_poscierre_id' => $ajuste?->id]);

            return $pago;
        }));
    }

    public function retirarAnulacion(User $actor, Operacion $orden, int $pagoId, int $solicitudId, string $token): SolicitudAnulacionPago
    {
        $token = $this->token($token);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $pagoId, $solicitudId, $token) {
            $orden = $this->bloquear->orden($actor, $orden, poscierre: [AjustePoscierre::ANULACION_PAGO, $pagoId]);
            $ajuste = $this->bloquear->ajustePoscierre($orden, AjustePoscierre::ANULACION_PAGO, $pagoId);
            $presupuesto = $this->bloquear->presupuesto($orden);
            [, $pago] = $this->pagoBloqueado($presupuesto->id, $pagoId);
            $solicitud = SolicitudAnulacionPago::query()->whereKey($solicitudId)->where('pago_id', $pago->id)->lockForUpdate()->firstOrFail();
            if ($solicitud->estado === SolicitudAnulacionPago::RETIRADA && $solicitud->token_retiro === $token) {
                return $solicitud;
            }
            $this->exigirTokenLibre($token);
            $this->bloquear->exigirMismoAjuste($orden, $ajuste, $solicitud->ajuste_poscierre_id);
            if (! $solicitud->abierta()) {
                throw ValidationException::withMessages(['solicitud' => 'La solicitud de anulación ya fue resuelta.']);
            }
            $solicitud->forceFill(['estado' => SolicitudAnulacionPago::RETIRADA, 'abierta_pago_id' => null,
                'retirado_por_id' => $actor->id, 'retirado_at' => now(), 'token_retiro' => $token])->save();
            $this->auditar('pago.anulacion_retirada', $pago, $actor, ['solicitud_id' => $solicitud->id]);

            return $solicitud;
        }));
    }

    /** @param  array{importe?: mixed, fecha_ingreso?: mixed, referencia_ingreso?: mixed, motivo?: mixed}  $datos */
    public function solicitarReintegro(User $actor, Operacion $orden, int $pagoId, array $datos, UploadedFile $evidencia, string $token): ReintegroPago
    {
        $token = $this->token($token);
        $importe = Dinero::monto($datos['importe'] ?? null)
            ?? throw ValidationException::withMessages(['importe' => 'Indica un importe positivo con hasta dos decimales.']);
        $fecha = self::fecha($datos['fecha_ingreso'] ?? null);
        $referencia = self::referencia($datos['referencia_ingreso'] ?? null);
        $motivo = self::motivo($datos['motivo'] ?? null, 'motivo');
        $meta = ArchivoComprobante::inspeccionar($evidencia);
        $ruta = ArchivoComprobante::rutaNueva('correcciones-pago', $pagoId, $meta['extension']);

        return $this->unico(fn () => ArchivoComprobante::conCompensacion($evidencia, $ruta, fn (\Closure $escribir) => DB::transaction(
            function () use ($actor, $orden, $pagoId, $importe, $fecha, $referencia, $motivo, $meta, $ruta, $token, $escribir) {
                $orden = $this->bloquear->orden($actor, $orden, poscierre: [AjustePoscierre::REINTEGRO_PAGO, $pagoId]);
                $ajuste = $this->bloquear->ajustePoscierre($orden, AjustePoscierre::REINTEGRO_PAGO, $pagoId);
                $presupuesto = $this->bloquear->presupuesto($orden);
                [, $pago] = $this->pagoBloqueado($presupuesto->id, $pagoId);
                if (($previo = ReintegroPago::query()->where('token_envio', $token)->first()) !== null) {
                    if ($previo->pago_id !== $pago->id || $previo->solicitado_por_id !== (int) $actor->id || $previo->motivo !== $motivo
                        || ! Dinero::iguales($previo->importe, $importe) || $previo->fecha_ingreso->toDateString() !== $fecha
                        || $previo->referencia_ingreso !== $referencia || $previo->evidencia?->sha256 !== $meta['sha256']) {
                        throw ValidationException::withMessages(['token_envio' => 'Este formulario se utilizó con otros datos.']);
                    }

                    return $previo;
                }
                $this->exigirTokenLibre($token);
                if ($pago->estado !== EstadoPago::Registrado) {
                    throw ValidationException::withMessages(['importe' => 'Solo se registra un reintegro de un pago registrado como efectuado y no anulado.']);
                }
                if (ReintegroPago::query()->where('abierto_pago_id', $pago->id)->exists()
                    || SolicitudAnulacionPago::query()->where('abierta_pago_id', $pago->id)->exists()) {
                    throw ValidationException::withMessages(['importe' => 'El pago tiene un reintegro o una anulación pendiente de autorización: resuélvelo antes.']);
                }
                $this->exigirFechaIngreso($pago, $fecha);
                $neto = $this->pagos->resumenPago($pago, true)['neto'];
                if (Dinero::mayorQue($importe, $neto)) {
                    throw ValidationException::withMessages(['importe' => 'El reintegro supera el neto reintegrable del pago ('.Dinero::formatear($neto).').']);
                }
                $this->exigirEvidencia($orden, $pago, $meta['sha256']);
                $reintegro = (new ReintegroPago)->forceFill([
                    'pago_id' => $pago->id, 'abierto_pago_id' => $pago->id, 'importe' => $importe, 'fecha_ingreso' => $fecha,
                    'referencia_ingreso' => $referencia, 'motivo' => $motivo, 'huella' => self::huellaReintegro($pago, $neto, $importe, $fecha, $referencia, $motivo),
                    'estado' => ReintegroPago::SOLICITADO, 'solicitado_por_id' => $actor->id, 'solicitado_at' => now(), 'token_envio' => $token,
                    'ajuste_poscierre_id' => $ajuste?->id,
                ]);
                $reintegro->save();
                $evidencia = $this->guardarEvidencia($escribir, $actor, $meta, $ruta, ['reintegro_pago_id' => $reintegro->id]);
                $this->auditar('pago.reintegro_solicitado', $pago, $actor, ['reintegro_id' => $reintegro->id, 'importe_reintegro' => $importe,
                    'evidencia_id' => $evidencia->id, 'ajuste_poscierre_id' => $ajuste?->id]);
                $this->sinDecisor->avisarSiFalta($orden, $actor, 'reintegro-pago-'.$reintegro->id,
                    $this->destinatarios->autorizadoresCorreccionPago($orden, [(int) $actor->id, ...self::incompatibles($pago, false)]));

                return $reintegro;
            })));
    }

    public function autorizarReintegro(User $actor, Operacion $orden, int $pagoId, int $reintegroId, string $token): ReintegroPago
    {
        $token = $this->token($token);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $pagoId, $reintegroId, $token) {
            $orden = $this->bloquear->orden($actor, $orden, 'autorizarCorreccionPago', poscierre: [AjustePoscierre::REINTEGRO_PAGO, $pagoId]);
            $ajuste = $this->bloquear->ajustePoscierre($orden, AjustePoscierre::REINTEGRO_PAGO, $pagoId);
            $presupuesto = $this->bloquear->presupuesto($orden);
            [, $pago] = $this->pagoBloqueado($presupuesto->id, $pagoId);
            $reintegro = ReintegroPago::query()->whereKey($reintegroId)->where('pago_id', $pago->id)->lockForUpdate()->firstOrFail();
            if ($reintegro->estado === ReintegroPago::AUTORIZADO && $reintegro->token_decision === $token
                && $reintegro->autorizado_por_id === (int) $actor->id) {
                return $reintegro;
            }
            $this->exigirTokenLibre($token);
            $this->bloquear->exigirMismoAjuste($orden, $ajuste, $reintegro->ajuste_poscierre_id);
            $neto = $this->pagos->resumenPago($pago, true)['neto'];
            $importe = (string) Dinero::normalizar($reintegro->importe);
            if (! $reintegro->abierto() || $pago->estado !== EstadoPago::Registrado
                || ! hash_equals($reintegro->huella, self::huellaReintegro($pago, $neto, $importe, $reintegro->fecha_ingreso->toDateString(),
                    $reintegro->referencia_ingreso, $reintegro->motivo))) {
                throw ValidationException::withMessages(['reintegro' => 'El reintegro ya fue resuelto o el pago cambió desde la solicitud. Recarga la ficha.']);
            }
            $this->exigirIndependiente($actor, $reintegro->solicitado_por_id, self::incompatibles($pago, false),
                'El reintegro requiere un aprobador distinto de quien lo solicitó y de quien preparó, editó o registró el pago.', 'reintegro');
            if (! $this->facultades->tiene($actor, $orden, FacultadEconomica::Aprobador, $ajuste === null)) {
                throw ValidationException::withMessages(['reintegro' => 'No tienes una designación vigente de aprobador económico para esta orden.']);
            }
            if (Dinero::mayorQue($importe, $neto)) {
                throw ValidationException::withMessages(['reintegro' => 'El reintegro supera el neto reintegrable del pago ('.Dinero::formatear($neto).').']);
            }
            $reintegro->forceFill(['estado' => ReintegroPago::AUTORIZADO, 'abierto_pago_id' => null,
                'autorizado_por_id' => $actor->id, 'autorizado_at' => now(), 'token_decision' => $token])->save();
            $this->bloquear->aplicarAjuste($ajuste?->id);
            $this->auditar('pago.reintegro_autorizado', $pago, $actor, ['reintegro_id' => $reintegro->id, 'importe_reintegro' => $importe,
                'ajuste_poscierre_id' => $ajuste?->id]);

            return $reintegro;
        }));
    }

    public function retirarReintegro(User $actor, Operacion $orden, int $pagoId, int $reintegroId, string $token): ReintegroPago
    {
        $token = $this->token($token);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $pagoId, $reintegroId, $token) {
            $orden = $this->bloquear->orden($actor, $orden, poscierre: [AjustePoscierre::REINTEGRO_PAGO, $pagoId]);
            $ajuste = $this->bloquear->ajustePoscierre($orden, AjustePoscierre::REINTEGRO_PAGO, $pagoId);
            $presupuesto = $this->bloquear->presupuesto($orden);
            [, $pago] = $this->pagoBloqueado($presupuesto->id, $pagoId);
            $reintegro = ReintegroPago::query()->whereKey($reintegroId)->where('pago_id', $pago->id)->lockForUpdate()->firstOrFail();
            if ($reintegro->estado === ReintegroPago::RETIRADO && $reintegro->token_retiro === $token) {
                return $reintegro;
            }
            $this->exigirTokenLibre($token);
            $this->bloquear->exigirMismoAjuste($orden, $ajuste, $reintegro->ajuste_poscierre_id);
            if (! $reintegro->abierto()) {
                throw ValidationException::withMessages(['reintegro' => 'El reintegro ya fue resuelto.']);
            }
            $reintegro->forceFill(['estado' => ReintegroPago::RETIRADO, 'abierto_pago_id' => null,
                'retirado_por_id' => $actor->id, 'retirado_at' => now(), 'token_retiro' => $token])->save();
            $this->auditar('pago.reintegro_retirado', $pago, $actor, ['reintegro_id' => $reintegro->id]);

            return $reintegro;
        }));
    }

    /**
     * Personas que no deciden la corrección del pago, además del solicitante: quienes lo prepararon o editaron, quien lo
     * registró y, en la anulación (D-02), quien autorizó su solicitud de pago.
     *
     * @return list<int>
     */
    public static function incompatibles(Pago $pago, bool $conAutorizadores): array
    {
        $ids = [...TramitarSolicitudPago::participantesPago($pago), (int) $pago->registrado_por_id];
        if ($conAutorizadores) {
            $ids = [...$ids, ...SolicitudPago::query()->where('pago_id', $pago->id)->whereNotNull('autorizado_por_id')
                ->pluck('autorizado_por_id')->map(fn ($id) => (int) $id)->all()];
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /** @return array{0: Gasto, 1: Pago} gasto y pago de este presupuesto, bloqueados en ese orden (un ID ajeno responde 404) */
    private function pagoBloqueado(int $presupuestoId, int $pagoId): array
    {
        $previo = Pago::query()->whereKey($pagoId)->where('presupuesto_id', $presupuestoId)->firstOrFail();
        $gasto = Gasto::query()->whereKey($previo->gasto_id)->lockForUpdate()->firstOrFail();
        Pago::query()->where('gasto_id', $gasto->id)->where('estado', EstadoPago::Registrado->value)->orderBy('id')->lockForUpdate()->get(['id']);

        return [$gasto, Pago::query()->whereKey($pagoId)->where('presupuesto_id', $presupuestoId)->lockForUpdate()->firstOrFail()];
    }

    private function exigirIndependiente(User $actor, int $solicitante, array $incompatibles, string $mensaje, string $campo = 'solicitud'): void
    {
        if ($solicitante === (int) $actor->id || in_array((int) $actor->id, $incompatibles, true)) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }
    }

    private function exigirSinReintegros(Pago $pago): void
    {
        if (ReintegroPago::query()->where('pago_id', $pago->id)->whereIn('estado', [ReintegroPago::SOLICITADO, ReintegroPago::AUTORIZADO])->exists()) {
            throw ValidationException::withMessages(['motivo_anulacion' => 'El pago tiene reintegros: el desembolso ocurrió, así que no corresponde una anulación. Registra o completa el reintegro.']);
        }
    }

    private function exigirFechaIngreso(Pago $pago, string $fecha): void
    {
        if ($fecha > Operacion::hoy() || $fecha < $pago->fecha_pago->toDateString()) {
            throw ValidationException::withMessages(['fecha_ingreso' => 'La fecha del ingreso no puede ser futura ni anterior a la del pago.']);
        }
    }

    /** La evidencia no puede ser un comprobante de la orden ni la de otro acto vigente (no retirado) de este pago. */
    private function exigirEvidencia(Operacion $orden, Pago $pago, string $sha256): void
    {
        $actos = EvidenciaCorreccionEconomica::query()->where('sha256', $sha256)->where(fn ($q) => $q
            ->whereIn('solicitud_anulacion_pago_id', SolicitudAnulacionPago::query()->select('id')->where('pago_id', $pago->id)
                ->where('estado', '<>', SolicitudAnulacionPago::RETIRADA))
            ->orWhereIn('reintegro_pago_id', ReintegroPago::query()->select('id')->where('pago_id', $pago->id)
                ->where('estado', '<>', ReintegroPago::RETIRADO)));
        if (ComprobanteGasto::query()->where('sha256', $sha256)->whereHas('gasto', fn ($q) => $q->where('operacion_id', $orden->id))->exists()
            || ComprobantePago::query()->where('sha256', $sha256)->whereHas('pago', fn ($q) => $q->where('operacion_id', $orden->id))->exists()
            || $actos->exists()) {
            throw ValidationException::withMessages(['archivo' => 'Ese archivo ya es un comprobante de la orden o la evidencia de otro acto del pago: aporta la constancia propia de esta corrección.']);
        }
    }

    /** @param  array<string, int>  $acto */
    private function guardarEvidencia(\Closure $escribir, User $actor, array $meta, string $ruta, array $acto): EvidenciaCorreccionEconomica
    {
        $escribir();
        $evidencia = (new EvidenciaCorreccionEconomica)->forceFill($acto + ['nombre_original' => $meta['nombre'], 'ruta' => $ruta,
            'mime' => $meta['mime'], 'tamano' => $meta['tamano'], 'sha256' => $meta['sha256'], 'registrado_por_id' => $actor->id, 'created_at' => now()]);
        $evidencia->save();

        return $evidencia;
    }

    /** Un token de corrección no se reutiliza en otro acto de pago (solicitud, decisión, retiro o movimiento). */
    private function exigirTokenLibre(string $token): void
    {
        $usado = MovimientoPago::query()->where('token_envio', $token)->exists();
        foreach ([SolicitudAnulacionPago::class, ReintegroPago::class] as $modelo) {
            $usado = $usado || $modelo::query()->where(fn ($q) => $q->where('token_envio', $token)->orWhere('token_decision', $token)
                ->orWhere('token_retiro', $token))->exists();
        }
        if ($usado) {
            throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue utilizado para otra operación. Recarga la ficha.']);
        }
    }

    private static function huellaAnulacion(Pago $pago, string $motivo): string
    {
        return hash('sha256', json_encode([$pago->id, $pago->estado->value, (string) Dinero::normalizar($pago->importe), $motivo],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private static function huellaReintegro(Pago $pago, string $neto, string $importe, string $fecha, ?string $referencia, string $motivo): string
    {
        return hash('sha256', json_encode([$pago->id, $pago->estado->value, (string) Dinero::normalizar($pago->importe), $neto,
            $importe, $fecha, $referencia, $motivo], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Auditoría con IDs, importes exactos y transición; nunca el motivo, la referencia ni el contenido de la evidencia. */
    private function auditar(string $evento, Pago $pago, User $actor, array $valores): void
    {
        $this->auditoria->registrarPago($evento, $pago, $actor, ['estado'], $valores + [
            'codigo' => $pago->codigo, 'operacion_id' => $pago->operacion_id, 'gasto_id' => $pago->gasto_id,
            'importe' => (string) Dinero::normalizar($pago->importe), 'estado_pago' => $pago->estado->value,
        ]);
    }

    private static function motivo(?string $motivo, string $campo): string
    {
        $motivo = trim((string) $motivo);
        if (mb_strlen($motivo) < 5 || mb_strlen($motivo) > 2000) {
            throw ValidationException::withMessages([$campo => 'Indica el motivo (entre 5 y 2,000 caracteres).']);
        }

        return $motivo;
    }

    private static function fecha(mixed $valor): string
    {
        $fecha = (string) $valor;
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || ! checkdate((int) substr($fecha, 5, 2), (int) substr($fecha, 8, 2), (int) substr($fecha, 0, 4))) {
            throw ValidationException::withMessages(['fecha_ingreso' => 'Indica una fecha válida.']);
        }

        return $fecha;
    }

    private static function referencia(mixed $valor): ?string
    {
        $referencia = trim((string) $valor);
        if ($referencia === '') {
            return null;
        }
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9 .\/_-]{2,59}$/', $referencia)) {
            throw ValidationException::withMessages(['referencia_ingreso' => 'La referencia admite de 3 a 60 letras, números, espacios y . / _ -']);
        }

        return $referencia;
    }

    private function token(string $token): string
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
            throw ValidationException::withMessages(['token_envio' => 'Esta operación ya fue registrada por otro envío. Recarga la ficha.']);
        }
    }
}
