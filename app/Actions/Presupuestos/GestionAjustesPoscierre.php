<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoGasto;
use App\Enums\EstadoPago;
use App\Models\AjustePoscierre;
use App\Models\CierreFinanciero;
use App\Models\EvidenciaCorreccionEconomica;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\User;
use App\Queries\Notificaciones\DestinatariosAviso;
use App\Queries\Presupuestos\FacultadesEconomicas;
use App\Support\Presupuestos\ArchivoComprobante;
use App\Support\Presupuestos\DecisionesFinancieras;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * D-22: ajuste económico posterior al cierre de una orden terminal (finalizada, o cancelada con cierre de cancelación).
 * El cierre certificado no cambia: ni su huella, ni sus importes, ni su fecha ni sus participantes. El ajuste es un acto
 * nuevo que lo referencia, con motivo, evidencia y autorización propia, y que habilita UN acto ya existente de
 * B-05/B-06 (anulación acreditada de pago, reintegro o anulación de gasto). Ese acto conserva todas sus reglas,
 * incompatibilidades y su autorización ordinaria (GestionCorreccionesPago, GestionGastos): no hay otra lógica económica.
 * No se admiten presupuestos, versiones ni compromisos ordinarios nuevos tras la finalización.
 *
 * D-23 (pendiente): quién autoriza el ajuste. Sin decisión ratificada (DecisionesFinancieras) no se solicita ni se
 * autoriza ningún ajuste. El mecanismo ya aplica: designación ordinaria vigente de la facultad ratificada (no basta ser
 * Supervisor) y separación respecto del solicitante, de los participantes del registro ajustado y de quienes
 * solicitaron o confirmaron el cierre certificado.
 * Orden de bloqueo: operación → cierre → pago o gasto → ajuste.
 */
class GestionAjustesPoscierre
{
    public function __construct(private BloquearPresupuesto $bloquear, private FacultadesEconomicas $facultades, private RegistrarAuditoria $auditoria,
        private AvisarSinDecisorIndependiente $sinDecisor, private DestinatariosAviso $destinatarios,
        private GestionGastos $gastos) {}

    public function solicitar(User $actor, Operacion $orden, string $acto, int $objetivoId, ?string $motivo, UploadedFile $evidencia, string $token): AjustePoscierre
    {
        $facultad = DecisionesFinancieras::exigirAjustesPoscierre();
        if (! array_key_exists($acto, AjustePoscierre::ACTOS)) {
            throw ValidationException::withMessages(['acto' => 'Elige un acto de ajuste admitido.']);
        }
        $token = self::token($token);
        $motivo = self::texto($motivo, 'motivo_ajuste', 'Indica el motivo del ajuste (entre 5 y 2,000 caracteres).');
        $meta = ArchivoComprobante::inspeccionar($evidencia);
        $ruta = ArchivoComprobante::rutaNueva('ajustes-poscierre', $objetivoId, $meta['extension']);

        return $this->unico(fn () => ArchivoComprobante::conCompensacion($evidencia, $ruta, fn (\Closure $escribir) => DB::transaction(
            function () use ($actor, $orden, $acto, $objetivoId, $motivo, $meta, $ruta, $token, $escribir, $facultad) {
                $orden = $this->bloquear->orden($actor, $orden, 'solicitarAjustePoscierre', permitirCerrada: true);
                $cierre = $this->cierreVigente($orden);
                $objetivo = $this->objetivo($orden, $acto, $objetivoId);
                if (($previo = AjustePoscierre::query()->where('token_envio', $token)->first()) !== null) {
                    if ($previo->acto !== $acto || $previo->objetivo() !== (int) $objetivo->id || $previo->solicitado_por_id !== (int) $actor->id
                        || $previo->motivo !== $motivo || $previo->evidencia?->sha256 !== $meta['sha256']) {
                        throw ValidationException::withMessages(['token_envio' => 'Este formulario se utilizó con otros datos.']);
                    }

                    return $previo;
                }
                $this->exigirTokenLibre($token);
                if (AjustePoscierre::query()->where('abierto_clave', AjustePoscierre::clave($acto, (int) $objetivo->id))->exists()) {
                    throw ValidationException::withMessages(['acto' => 'Ya hay un ajuste pendiente o autorizado sin aplicar para este mismo registro y acto.']);
                }
                if (EvidenciaCorreccionEconomica::query()->where('sha256', $meta['sha256'])->whereIn('ajuste_poscierre_id',
                    AjustePoscierre::query()->select('id')->where('cierre_financiero_id', $cierre->id)->where('estado', '<>', AjustePoscierre::RETIRADO))->exists()) {
                    throw ValidationException::withMessages(['archivo' => 'Ese archivo ya es la evidencia de otro ajuste de este cierre: aporta la constancia propia.']);
                }
                $ajuste = (new AjustePoscierre)->forceFill([
                    'operacion_id' => $orden->id, 'cierre_financiero_id' => $cierre->id, 'acto' => $acto,
                    'pago_id' => $objetivo instanceof Pago ? $objetivo->id : null, 'gasto_id' => $objetivo instanceof Gasto ? $objetivo->id : null,
                    'abierto_clave' => AjustePoscierre::clave($acto, (int) $objetivo->id), 'motivo' => $motivo,
                    'huella' => self::huella($cierre, $acto, $objetivo, $motivo), 'estado' => AjustePoscierre::SOLICITADO,
                    'solicitado_por_id' => $actor->id, 'solicitado_at' => now(), 'token_envio' => $token,
                ]);
                $ajuste->save();
                $ajuste->forceFill(['codigo' => sprintf('APC-%d-%06d', now(Operacion::ZONA)->year, $ajuste->id)])->save();
                $escribir();
                $archivo = (new EvidenciaCorreccionEconomica)->forceFill(['ajuste_poscierre_id' => $ajuste->id, 'nombre_original' => $meta['nombre'],
                    'ruta' => $ruta, 'mime' => $meta['mime'], 'tamano' => $meta['tamano'], 'sha256' => $meta['sha256'],
                    'registrado_por_id' => $actor->id, 'created_at' => now()]);
                $archivo->save();
                $this->auditar('cierre_financiero.ajuste_solicitado', $cierre, $actor, $ajuste, ['evidencia_id' => $archivo->id,
                    'estado' => ['antes' => null, 'despues' => $ajuste->estado]]);
                $this->sinDecisor->avisarSiFalta($orden, $actor, 'ajuste-poscierre-'.$ajuste->id,
                    $this->destinatarios->autorizadoresAjustePoscierre($orden, [(int) $actor->id, ...$this->incompatibles($cierre, $objetivo)], $facultad));

                return $ajuste;
            })));
    }

    public function autorizar(User $actor, Operacion $orden, int $ajusteId, string $token): AjustePoscierre
    {
        return $this->decidir($actor, $orden, $ajusteId, $token, null);
    }

    public function denegar(User $actor, Operacion $orden, int $ajusteId, ?string $motivo, string $token): AjustePoscierre
    {
        return $this->decidir($actor, $orden, $ajusteId, $token, self::texto($motivo, 'motivo_decision', 'Indica el motivo de la denegación (entre 5 y 2,000 caracteres).'));
    }

    public function retirar(User $actor, Operacion $orden, int $ajusteId, string $token): AjustePoscierre
    {
        DecisionesFinancieras::exigirAjustesPoscierre();
        $token = self::token($token);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $ajusteId, $token) {
            $orden = $this->bloquear->orden($actor, $orden, 'solicitarAjustePoscierre', permitirCerrada: true);
            $ajuste = AjustePoscierre::query()->whereKey($ajusteId)->where('operacion_id', $orden->id)->lockForUpdate()->firstOrFail();
            if ($ajuste->estado === AjustePoscierre::RETIRADO && $ajuste->token_retiro === $token) {
                return $ajuste;
            }
            $this->exigirTokenLibre($token);
            if ($ajuste->estado !== AjustePoscierre::SOLICITADO) {
                throw ValidationException::withMessages(['ajuste' => 'El ajuste ya fue resuelto: solo se retira uno pendiente de autorización.']);
            }
            $ajuste->forceFill(['estado' => AjustePoscierre::RETIRADO, 'abierto_clave' => null, 'retirado_por_id' => $actor->id,
                'retirado_at' => now(), 'token_retiro' => $token])->save();
            $this->auditar('cierre_financiero.ajuste_retirado', $ajuste->cierre()->firstOrFail(), $actor, $ajuste,
                ['estado' => ['antes' => AjustePoscierre::SOLICITADO, 'despues' => $ajuste->estado]]);

            return $ajuste;
        }));
    }

    private function decidir(User $actor, Operacion $orden, int $ajusteId, string $token, ?string $motivo): AjustePoscierre
    {
        $facultad = DecisionesFinancieras::exigirAjustesPoscierre();
        $token = self::token($token);
        $destino = $motivo === null ? AjustePoscierre::AUTORIZADO : AjustePoscierre::DENEGADO;

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $ajusteId, $token, $motivo, $destino, $facultad) {
            $orden = $this->bloquear->orden($actor, $orden, 'autorizarAjustePoscierre', permitirCerrada: true);
            $previo = AjustePoscierre::query()->whereKey($ajusteId)->where('operacion_id', $orden->id)->firstOrFail();
            $cierre = CierreFinanciero::query()->whereKey($previo->cierre_financiero_id)->lockForUpdate()->firstOrFail();
            $objetivo = $this->objetivo($orden, $previo->acto, $previo->objetivo(), false);
            $ajuste = AjustePoscierre::query()->whereKey($previo->id)->lockForUpdate()->firstOrFail();
            if ($ajuste->estado === $destino && $ajuste->token_decision === $token && $ajuste->decidido_por_id === (int) $actor->id) {
                return $ajuste;
            }
            $this->exigirTokenLibre($token);
            if ($ajuste->estado !== AjustePoscierre::SOLICITADO || ! hash_equals($ajuste->huella, self::huella($cierre, $ajuste->acto, $objetivo, $ajuste->motivo))) {
                throw ValidationException::withMessages(['ajuste' => 'El ajuste ya fue resuelto o el registro cambió desde la solicitud. Recarga el resumen.']);
            }
            if (! $cierre->vigente()) {
                throw ValidationException::withMessages(['ajuste' => 'El cierre que referencia el ajuste ya no está vigente.']);
            }
            if ($ajuste->solicitado_por_id === (int) $actor->id || in_array((int) $actor->id, $this->incompatibles($cierre, $objetivo), true)) {
                throw ValidationException::withMessages(['ajuste' => 'El ajuste lo decide una persona distinta de quien lo solicitó, de quienes participaron en el registro ajustado y de quienes solicitaron o confirmaron el cierre.']);
            }
            if (! $this->facultades->tiene($actor, $orden, $facultad, soloNoTerminal: false)) {
                throw ValidationException::withMessages(['ajuste' => "No tienes una designación vigente de {$facultad->etiqueta()} para esta orden."]);
            }
            $ajuste->forceFill(['estado' => $destino, 'abierto_clave' => $motivo === null ? $ajuste->abierto_clave : null,
                'decidido_por_id' => $actor->id, 'decidido_at' => now(), 'motivo_decision' => $motivo,
                'facultad_autorizacion' => $facultad->value, 'token_decision' => $token])->save();
            $this->auditar($motivo === null ? 'cierre_financiero.ajuste_autorizado' : 'cierre_financiero.ajuste_denegado', $cierre, $actor, $ajuste,
                ['facultad' => $facultad->value, 'estado' => ['antes' => AjustePoscierre::SOLICITADO, 'despues' => $destino]]);

            return $ajuste;
        }));
    }

    /**
     * @return list<int> participantes del registro ajustado (mismas exclusiones que su acto B-05/B-06) y quienes solicitaron
     *                   o confirmaron el cierre certificado
     */
    public function incompatibles(CierreFinanciero $cierre, Pago|Gasto $objetivo): array
    {
        $registro = $objetivo instanceof Pago ? GestionCorreccionesPago::incompatibles($objetivo, true) : $this->gastos->incompatiblesAnulacion($objetivo);

        return array_values(array_unique(array_filter([...$registro, (int) $cierre->solicitado_por_id, (int) $cierre->confirmado_por_id])));
    }

    private function cierreVigente(Operacion $orden): CierreFinanciero
    {
        $vigente = CierreFinanciero::vigenteDe((int) $orden->id);
        if ($vigente === null || ! $orden->estado->terminal()) {
            throw ValidationException::withMessages(['ajuste' => 'El ajuste posterior al cierre exige una orden finalizada o cancelada con su cierre vigente.']);
        }

        return CierreFinanciero::query()->whereKey($vigente->id)->lockForUpdate()->firstOrFail();
    }

    /** Pago registrado o gasto confirmado de esta orden (un ID ajeno responde 404), bloqueado. */
    private function objetivo(Operacion $orden, string $acto, int $id, bool $exigirEstado = true): Pago|Gasto
    {
        $objetivo = $acto === AjustePoscierre::ANULACION_GASTO
            ? Gasto::query()->whereKey($id)->where('operacion_id', $orden->id)->lockForUpdate()->firstOrFail()
            : Pago::query()->whereKey($id)->where('operacion_id', $orden->id)->lockForUpdate()->firstOrFail();
        if ($exigirEstado && ($objetivo instanceof Pago ? $objetivo->estado !== EstadoPago::Registrado : $objetivo->estado !== EstadoGasto::Confirmado)) {
            throw ValidationException::withMessages(['acto' => 'El ajuste solo procede sobre un pago registrado o un gasto confirmado.']);
        }

        return $objetivo;
    }

    private static function huella(CierreFinanciero $cierre, string $acto, Pago|Gasto $objetivo, string $motivo): string
    {
        return hash('sha256', json_encode([$cierre->id, $cierre->ciclo, (string) $cierre->huella_decision, $acto, $objetivo::class, $objetivo->id,
            $objetivo->estado->value, (string) Dinero::normalizar($objetivo->importe), $motivo], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function exigirTokenLibre(string $token): void
    {
        if (AjustePoscierre::query()->where(fn ($q) => $q->where('token_envio', $token)->orWhere('token_decision', $token)
            ->orWhere('token_retiro', $token))->exists()) {
            throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue utilizado para otra operación. Recarga el resumen.']);
        }
    }

    private function auditar(string $evento, CierreFinanciero $cierre, User $actor, AjustePoscierre $ajuste, array $valores): void
    {
        $this->auditoria->registrarCierreFinanciero($evento, $cierre, $actor, ['estado'], $valores + [
            'codigo' => $cierre->codigo, 'operacion_id' => $cierre->operacion_id, 'cierre_id' => $cierre->id, 'huella' => $cierre->huella,
            'tipo' => $cierre->tipo, 'ciclo' => $cierre->ciclo, 'ajuste_id' => $ajuste->id, 'acto' => $ajuste->acto,
            'pago_id' => $ajuste->pago_id, 'gasto_id' => $ajuste->gasto_id,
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
            throw ValidationException::withMessages(['ajuste' => 'Esta operación ya fue registrada por otro envío o ya hay un ajuste abierto. Recarga el resumen.']);
        }
    }
}
