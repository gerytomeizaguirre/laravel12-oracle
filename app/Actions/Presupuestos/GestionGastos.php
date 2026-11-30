<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\ActoDesignacion;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoContrato;
use App\Enums\EstadoGasto;
use App\Enums\FacultadEconomica;
use App\Models\AjustePoscierre;
use App\Models\CompromisoPresupuestario;
use App\Models\Contrato;
use App\Models\Gasto;
use App\Models\MovimientoGasto;
use App\Models\Operacion;
use App\Models\PartidaPresupuesto;
use App\Models\Presupuesto;
use App\Models\SolicitudAnulacionGasto;
use App\Models\User;
use App\Queries\Notificaciones\DestinatariosAviso;
use App\Queries\Presupuestos\FacultadesEconomicas;
use App\Queries\Presupuestos\GastosReales;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * M10.3 (RF-082): gastos reales de una orden. Borrador → confirmado → anulado (D-08: anulación solicitada por el gestor y
 * autorizada por un revisor independiente); la corrección es anulación + gasto nuevo
 * con `corrige_gasto_id` (sin importes negativos ni edición del confirmado). Confirmar exige un compromiso activo de la
 * orden (M10.2), al menos un comprobante privado, fecha no futura y que Σ gastos confirmados del compromiso no supere su
 * importe vigente. Un gasto nunca reduce, libera ni modifica el compromiso, ni registra pagos (M10.4).
 * Orden de bloqueo: operación → presupuesto → contrato → compromiso → gastos del compromiso → gasto → movimientos;
 * el presupuesto serializa las escrituras económicas de la orden y todo se revalida dentro de la transacción.
 * B-07 (D-16): un compromiso cumplido solo respalda el gasto corrector de un gasto anulado de ese mismo compromiso, por
 * un importe no mayor que el original y dentro de su vigente; no admite gastos nuevos.
 */
class GestionGastos
{
    public function __construct(private BloquearPresupuesto $bloquear, private GastosReales $totales,
        private RegistrarAuditoria $auditoria, private GestionPagos $pagos, private FacultadesEconomicas $facultades,
        private RevocarDesignacionesEconomicas $revocaciones, private AvisarSinDecisorIndependiente $sinDecisor,
        private DestinatariosAviso $destinatarios) {}

    public function guardar(User $actor, Operacion $orden, array $datos, ?int $gastoId = null): Gasto
    {
        if (! Str::isUuid((string) ($datos['token_envio'] ?? '')) || mb_strlen(trim((string) ($datos['concepto'] ?? ''))) < 2
            || mb_strlen((string) ($datos['concepto'] ?? '')) > 200 || mb_strlen((string) ($datos['descripcion'] ?? '')) > 3000) {
            throw ValidationException::withMessages(['concepto' => 'Indica un concepto válido y un token de envío.']);
        }
        $datos['token_envio'] = self::token($datos['token_envio']);
        $importe = Dinero::monto($datos['importe'] ?? null)
            ?? throw ValidationException::withMessages(['importe' => 'Indica un importe positivo con hasta dos decimales.']);
        $fecha = (string) ($datos['fecha_incurrido'] ?? '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || ! checkdate((int) substr($fecha, 5, 2), (int) substr($fecha, 8, 2), (int) substr($fecha, 0, 4))) {
            throw ValidationException::withMessages(['fecha_incurrido' => 'Indica una fecha válida.']);
        }
        $huella = hash('sha256', json_encode([$actor->id, $orden->id, $datos['concepto'], $datos['descripcion'] ?? null,
            $fecha, $importe, $datos['compromiso_presupuestario_id'] ?? null, $datos['partida_presupuesto_id'] ?? null,
            $datos['corrige_gasto_id'] ?? null], JSON_THROW_ON_ERROR));

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $datos, $gastoId, $importe, $fecha, $huella) {
            $orden = $this->bloquear->orden($actor, $orden);
            $presupuesto = $this->bloquear->presupuesto($orden)->load('moneda');
            if ($gastoId === null) {
                $previo = Gasto::query()->where('token_envio', $datos['token_envio'])->first();
                if ($previo !== null) {
                    if ($previo->operacion_id !== $orden->id || $previo->creado_por_id !== $actor->id || ! hash_equals($previo->huella_envio, $huella)) {
                        throw ValidationException::withMessages(['token_envio' => 'Este formulario se utilizó con otros datos.']);
                    }

                    return $previo;
                }
            }
            $gasto = $gastoId === null ? null : Gasto::query()->whereKey($gastoId)->where('operacion_id', $orden->id)->lockForUpdate()->firstOrFail();
            if ($gasto !== null && Gasto::query()->where('token_ultima_edicion', $datos['token_envio'])->whereKeyNot($gasto->id)->exists()) {
                throw ValidationException::withMessages(['token_envio' => 'Este formulario pertenece a otro gasto.']);
            }
            if ($gasto !== null && $gasto->token_ultima_edicion === $datos['token_envio']) {
                if ($gasto->editado_por_id !== $actor->id || ! hash_equals($gasto->huella_ultima_edicion, $huella)) {
                    throw ValidationException::withMessages(['token_envio' => 'Este formulario ya se utilizó con otros datos.']);
                }

                return $gasto;
            }
            if ($gasto !== null && ($gasto->estado !== EstadoGasto::Borrador || $gasto->version !== (int) $datos['version'])) {
                throw ValidationException::withMessages(['version' => 'El borrador cambió o ya fue confirmado. Recarga la ficha.']);
            }
            $compromiso = $this->compromiso($presupuesto, $datos['compromiso_presupuestario_id'] ?? null);
            $corrigeCumplido = $compromiso?->estado === EstadoCompromiso::Cumplido && ($datos['corrige_gasto_id'] ?? null) !== null;
            if ($compromiso !== null && $compromiso->estado->terminal() && ! $corrigeCumplido) {
                throw ValidationException::withMessages(['compromiso_presupuestario_id' => "El compromiso {$compromiso->codigo} está «{$compromiso->estado->etiqueta()}»: no respalda gastos nuevos."
                    .($compromiso->estado === EstadoCompromiso::Cumplido ? ' Solo admite la corrección de un gasto anulado del mismo compromiso.' : '')]);
            }
            $partida = $this->partida($presupuesto, $compromiso, $datos['partida_presupuesto_id'] ?? null);
            $correccion = $datos['corrige_gasto_id'] ?? null;
            if ($correccion !== null) {
                $original = Gasto::query()->whereKey($correccion)->where('operacion_id', $orden->id)->firstOrFail();
                if ($original->estado !== EstadoGasto::Anulado) {
                    throw ValidationException::withMessages(['corrige_gasto_id' => 'La corrección requiere un gasto previamente anulado.']);
                }
                if ($original->compromiso_presupuestario_id !== $compromiso?->id || $original->moneda_id !== $presupuesto->moneda_id
                    || $original->contrato_id !== $compromiso?->contrato_id) {
                    throw ValidationException::withMessages(['corrige_gasto_id' => 'La corrección debe conservar el contexto económico original.']);
                }
                if (Gasto::query()->where('corrige_gasto_id', $original->id)->when($gasto !== null, fn ($q) => $q->whereKeyNot($gasto->id))->exists()) {
                    throw ValidationException::withMessages(['corrige_gasto_id' => 'Esta corrección ya tiene un nuevo expediente.']);
                }
                if ($corrigeCumplido && Dinero::mayorQue($importe, $original->importe)) {
                    throw ValidationException::withMessages(['importe' => 'En un compromiso cumplido, el gasto corrector no puede superar el importe del gasto anulado ('.Dinero::formatear($original->importe).').']);
                }
            }
            $atributos = ['concepto' => trim($datos['concepto']), 'descripcion' => trim((string) ($datos['descripcion'] ?? '')) ?: null,
                'fecha_incurrido' => $fecha, 'importe' => $importe, 'compromiso_presupuestario_id' => $compromiso?->id,
                'partida_presupuesto_id' => $partida?->id, 'contrato_id' => $compromiso?->contrato_id,
                'moneda_id' => $presupuesto->moneda_id, 'corrige_gasto_id' => $correccion];
            if ($gasto === null) {
                $gasto = (new Gasto)->forceFill($atributos + ['operacion_id' => $orden->id, 'presupuesto_id' => $presupuesto->id,
                    'estado' => EstadoGasto::Borrador, 'token_envio' => $datos['token_envio'], 'huella_envio' => $huella,
                    'creado_por_id' => $actor->id]);
                $gasto->save();
                $gasto->forceFill(['codigo' => sprintf('GAS-%d-%06d', now(Operacion::ZONA)->year, $gasto->id)])->save();
                $evento = 'gasto.creado';
            } else {
                $gasto->forceFill($atributos + ['version' => $gasto->version + 1, 'token_ultima_edicion' => $datos['token_envio'],
                    'huella_ultima_edicion' => $huella, 'editado_por_id' => $actor->id])->save();
                $evento = 'gasto.borrador_actualizado';
                // D4: la excepción para confirmar la versión anterior no se traslada a la editada.
                $this->revocaciones->agotarActo($actor, ActoDesignacion::ConfirmacionGasto, (int) $gasto->id);
            }
            $this->auditoria->registrarGasto($evento, $gasto, $actor, ['importe', 'estado', 'compromiso_presupuestario_id', 'partida_presupuesto_id', 'fecha_incurrido'],
                ['codigo' => $gasto->codigo, 'operacion_id' => $orden->id, 'compromiso_presupuestario_id' => $compromiso?->id,
                    'partida_presupuesto_id' => $partida?->id, 'contrato_id' => $compromiso?->contrato_id, 'importe' => $importe,
                    'estado' => EstadoGasto::Borrador->value, 'corrige_gasto_id' => $correccion]);
            // D6: sin revisor independiente elegible, el borrador queda pendiente y se avisa al Administrador.
            $this->sinDecisor->avisarSiFalta($orden, $actor, 'gasto-'.$gasto->id.'-v'.$gasto->version,
                $this->destinatarios->revisoresGasto($orden, $this->participantesGasto($gasto)));

            return $gasto;
        }));
    }

    public function confirmar(User $actor, Operacion $orden, int $gastoId, int $version, string $token): Gasto
    {
        $token = self::token($token);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $gastoId, $version, $token) {
            $orden = $this->bloquear->orden($actor, $orden, 'confirmarGasto');
            $presupuesto = $this->bloquear->presupuesto($orden);
            $gasto = Gasto::query()->whereKey($gastoId)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail();
            // D5: quien registró, editó o adjuntó comprobantes al borrador no lo confirma.
            if (in_array((int) $actor->id, $this->participantesGasto($gasto), true)) {
                throw ValidationException::withMessages(['estado' => 'El gasto requiere confirmación de un revisor independiente de quien lo registró, editó o adjuntó sus comprobantes.']);
            }
            $huella = hash('sha256', "confirmar|{$actor->id}|{$orden->id}|{$gasto->id}|{$version}");
            if ($this->repetido($gasto, 'confirmacion', $token, $huella, $actor)) {
                return $gasto;
            }
            if ($gasto->version !== $version) {
                throw ValidationException::withMessages(['version' => 'El borrador cambió. Recarga la ficha.']);
            }
            // Revalidación con filas bloqueadas: designación ordinaria o excepción ligada a esta versión del gasto (D4).
            if (! $this->facultades->tieneParaActo($actor, $orden, ActoDesignacion::ConfirmacionGasto, (int) $gasto->id, (int) $gasto->version)) {
                throw ValidationException::withMessages(['estado' => 'No tienes una designación económica vigente para confirmar este gasto.']);
            }
            if ($gasto->estado !== EstadoGasto::Borrador || $gasto->fecha_incurrido->toDateString() > Operacion::hoy()) {
                throw ValidationException::withMessages(['estado' => 'Solo se confirma un gasto borrador cuya fecha ya ocurrió.']);
            }
            if (! $gasto->comprobantes()->exists()) {
                throw ValidationException::withMessages(['comprobante' => 'Adjunta al menos un comprobante privado antes de confirmar.']);
            }
            $compromiso = $this->compromiso($presupuesto, $gasto->compromiso_presupuestario_id);
            $original = $gasto->corrige_gasto_id === null ? null
                : Gasto::query()->whereKey($gasto->corrige_gasto_id)->where('compromiso_presupuestario_id', $compromiso?->id)->first(['id', 'importe']);
            $corrector = $compromiso?->estado === EstadoCompromiso::Cumplido && $original !== null && ! Dinero::mayorQue($gasto->importe, $original->importe);
            if ($compromiso === null || ($compromiso->estado !== EstadoCompromiso::Activo && ! $corrector)) {
                throw ValidationException::withMessages(['compromiso_presupuestario_id' => 'Se requiere un compromiso activo autorizado de esta orden (o, en uno cumplido, la corrección de su gasto anulado).']);
            }
            if ($gasto->contrato_id !== $compromiso->contrato_id || $gasto->moneda_id !== $compromiso->moneda_id ||
                ($compromiso->partida_presupuesto_id !== null && $gasto->partida_presupuesto_id !== $compromiso->partida_presupuesto_id)) {
                throw ValidationException::withMessages(['compromiso_presupuestario_id' => 'El contexto económico del gasto cambió.']);
            }
            // El contrato (bloqueado en compromiso()) debe seguir vigente para reconocer un costo contractual: uno cancelado
            // no respalda costos nuevos sin una decisión institucional. Terminado sí (costo ya incurrido durante su ejecución).
            // El modelo castea «estado» a EstadoContrato (también con value()): se compara el caso del enum, no su cadena.
            if ($gasto->contrato_id !== null && Contrato::query()->whereKey($gasto->contrato_id)->first(['id', 'estado'])?->estado === EstadoContrato::Cancelado) {
                throw ValidationException::withMessages(['compromiso_presupuestario_id' => 'El contrato del compromiso está cancelado: no respalda costos nuevos.']);
            }
            $gastado = $this->totales->totalCompromiso($compromiso->id, true);
            if (Dinero::mayorQue(Dinero::sumar([$gastado, $gasto->importe]), $compromiso->importe_vigente)) {
                throw ValidationException::withMessages(['importe' => 'El gasto excede el saldo autorizado del compromiso.']);
            }
            $gasto->forceFill(['estado' => EstadoGasto::Confirmado, 'confirmado_por_id' => $actor->id, 'confirmado_at' => now()])->save();
            $this->movimiento($gasto, $actor, 'confirmacion', $token, $huella, EstadoGasto::Borrador);
            $this->revocaciones->agotarActo($actor, ActoDesignacion::ConfirmacionGasto, (int) $gasto->id);

            return $gasto;
        }));
    }

    /**
     * D-08: el gestor solicita la anulación de un gasto confirmado, con motivo. No cambia el gasto: lo anula la
     * autorización independiente (autorizarAnulacion). Una solicitud abierta por gasto.
     */
    public function solicitarAnulacion(User $actor, Operacion $orden, int $gastoId, string $motivo, string $token): SolicitudAnulacionGasto
    {
        $token = self::token($token);
        $motivo = trim($motivo);

        return $this->unicaSolicitud(fn () => DB::transaction(function () use ($actor, $orden, $gastoId, $motivo, $token) {
            $orden = $this->bloquear->orden($actor, $orden, poscierre: [AjustePoscierre::ANULACION_GASTO, $gastoId]);
            $ajuste = $this->bloquear->ajustePoscierre($orden, AjustePoscierre::ANULACION_GASTO, $gastoId);
            $presupuesto = $this->bloquear->presupuesto($orden);
            $gasto = Gasto::query()->whereKey($gastoId)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail();
            $huella = self::huellaAnulacion($gasto, $motivo);
            if (($previa = SolicitudAnulacionGasto::query()->where('token_envio', $token)->first()) !== null) {
                // Reintento: mismo gasto, autor y motivo (el estado pudo cambiar si ya se autorizó).
                if ($previa->gasto_id !== $gasto->id || $previa->solicitado_por_id !== (int) $actor->id || $previa->motivo !== $motivo) {
                    throw ValidationException::withMessages(['token_envio' => 'Este formulario se utilizó con otros datos.']);
                }

                return $previa;
            }
            if (MovimientoGasto::query()->where('token_envio', $token)->exists()) {
                throw ValidationException::withMessages(['token_envio' => 'Este token pertenece a otra operación.']);
            }
            if ($gasto->estado !== EstadoGasto::Confirmado || mb_strlen($motivo) < 5 || mb_strlen($motivo) > 2000) {
                throw ValidationException::withMessages(['motivo_anulacion' => 'Solo puede anularse un gasto confirmado, con motivo de al menos cinco caracteres.']);
            }
            if (SolicitudAnulacionGasto::query()->where('abierta_gasto_id', $gasto->id)->exists()) {
                throw ValidationException::withMessages(['motivo_anulacion' => 'Ya hay una solicitud de anulación pendiente para este gasto.']);
            }
            $this->pagos->exigirSinPagosRegistrados($gasto);
            $solicitud = (new SolicitudAnulacionGasto)->forceFill([
                'gasto_id' => $gasto->id, 'abierta_gasto_id' => $gasto->id, 'motivo' => $motivo, 'huella' => $huella,
                'estado' => SolicitudAnulacionGasto::SOLICITADA, 'solicitado_por_id' => $actor->id, 'solicitado_at' => now(),
                'token_envio' => $token, 'ajuste_poscierre_id' => $ajuste?->id,
            ]);
            $solicitud->save();
            $this->auditoria->registrarGasto('gasto.anulacion_solicitada', $gasto, $actor, ['estado', 'motivo'], [
                'codigo' => $gasto->codigo, 'operacion_id' => $gasto->operacion_id, 'solicitud_id' => $solicitud->id, 'ajuste_poscierre_id' => $ajuste?->id,
            ]);
            // D6: sin revisor independiente elegible, la solicitud queda pendiente y se avisa al Administrador.
            $this->sinDecisor->avisarSiFalta($orden, $actor, 'anulacion-gasto-'.$solicitud->id,
                $this->destinatarios->autorizadoresAnulacionGasto($orden, [(int) $actor->id, ...$this->incompatiblesAnulacion($gasto)]));

            return $solicitud;
        }));
    }

    /**
     * D-08: el revisor independiente autoriza la anulación solicitada y, en la misma transacción, el gasto pasa a anulado
     * (P1: transición registrada; el contenido del gasto no cambia). Revalida con filas bloqueadas la facultad, las
     * incompatibilidades (solicitante, participantes del gasto y, por D-08-bis, quien lo confirmó) y la ausencia de pagos
     * registrados.
     */
    public function autorizarAnulacion(User $actor, Operacion $orden, int $gastoId, int $solicitudId, string $token): Gasto
    {
        $token = self::token($token);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $gastoId, $solicitudId, $token) {
            $orden = $this->bloquear->orden($actor, $orden, 'autorizarAnulacionGasto', poscierre: [AjustePoscierre::ANULACION_GASTO, $gastoId]);
            $ajuste = $this->bloquear->ajustePoscierre($orden, AjustePoscierre::ANULACION_GASTO, $gastoId);
            $presupuesto = $this->bloquear->presupuesto($orden);
            $gasto = Gasto::query()->whereKey($gastoId)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail();
            $solicitud = SolicitudAnulacionGasto::query()->whereKey($solicitudId)->where('gasto_id', $gasto->id)->lockForUpdate()->firstOrFail();
            if ($solicitud->estado === SolicitudAnulacionGasto::AUTORIZADA && $solicitud->token_decision === $token
                && $solicitud->autorizado_por_id === (int) $actor->id) {
                return $gasto;
            }
            if (SolicitudAnulacionGasto::query()->where('token_decision', $token)->exists()
                || MovimientoGasto::query()->where('token_envio', $token)->exists()) {
                throw ValidationException::withMessages(['token_envio' => 'Este token pertenece a otra decisión.']);
            }
            $this->bloquear->exigirMismoAjuste($orden, $ajuste, $solicitud->ajuste_poscierre_id);
            if (! $solicitud->abierta() || $gasto->estado !== EstadoGasto::Confirmado
                || ! hash_equals($solicitud->huella, self::huellaAnulacion($gasto, $solicitud->motivo))) {
                throw ValidationException::withMessages(['solicitud' => 'La solicitud de anulación ya fue resuelta o el gasto cambió. Recarga la ficha.']);
            }
            // D5 y D-08-bis: no autoriza quien la solicitó, quien registró, editó o adjuntó comprobantes del gasto, ni quien
            // lo confirmó (estaría revisando su propia confirmación).
            if ($solicitud->solicitado_por_id === (int) $actor->id || in_array((int) $actor->id, $this->incompatiblesAnulacion($gasto), true)) {
                throw ValidationException::withMessages(['solicitud' => 'La anulación requiere la autorización de un revisor distinto de quien la solicitó, de quien registró, editó o adjuntó comprobantes del gasto y de quien lo confirmó.']);
            }
            if (! $this->facultades->tiene($actor, $orden, FacultadEconomica::Conciliador, $ajuste === null)) {
                throw ValidationException::withMessages(['solicitud' => 'No tienes una designación vigente de revisor para autorizar esta anulación.']);
            }
            // M10.4: con pagos registrados no se anula; los borradores de pago del gasto se cancelan en esta transacción.
            $this->pagos->resolverAnulacionGasto($actor, $gasto);
            $solicitud->forceFill(['estado' => SolicitudAnulacionGasto::AUTORIZADA, 'abierta_gasto_id' => null,
                'autorizado_por_id' => $actor->id, 'autorizado_at' => now(), 'token_decision' => $token])->save();
            $gasto->forceFill(['estado' => EstadoGasto::Anulado, 'anulado_por_id' => $actor->id,
                'anulado_at' => now(), 'motivo_anulacion' => $solicitud->motivo])->save();
            $this->movimiento($gasto, $actor, 'anulacion', $token,
                hash('sha256', "anular|{$actor->id}|{$orden->id}|{$gasto->id}|{$solicitud->id}"), EstadoGasto::Confirmado);
            $this->bloquear->aplicarAjuste($ajuste?->id);

            return $gasto;
        }));
    }

    /** D-08: el gestor retira una solicitud de anulación pendiente; se conserva en el historial. */
    public function retirarAnulacion(User $actor, Operacion $orden, int $gastoId, int $solicitudId, string $token): SolicitudAnulacionGasto
    {
        $token = self::token($token);

        return $this->unicaSolicitud(fn () => DB::transaction(function () use ($actor, $orden, $gastoId, $solicitudId, $token) {
            $orden = $this->bloquear->orden($actor, $orden, poscierre: [AjustePoscierre::ANULACION_GASTO, $gastoId]);
            $ajuste = $this->bloquear->ajustePoscierre($orden, AjustePoscierre::ANULACION_GASTO, $gastoId);
            $presupuesto = $this->bloquear->presupuesto($orden);
            $gasto = Gasto::query()->whereKey($gastoId)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail();
            $solicitud = SolicitudAnulacionGasto::query()->whereKey($solicitudId)->where('gasto_id', $gasto->id)->lockForUpdate()->firstOrFail();
            if ($solicitud->estado === SolicitudAnulacionGasto::RETIRADA && $solicitud->token_retiro === $token) {
                return $solicitud;
            }
            $this->bloquear->exigirMismoAjuste($orden, $ajuste, $solicitud->ajuste_poscierre_id);
            if (! $solicitud->abierta()) {
                throw ValidationException::withMessages(['solicitud' => 'La solicitud de anulación ya fue resuelta.']);
            }
            $solicitud->forceFill(['estado' => SolicitudAnulacionGasto::RETIRADA, 'abierta_gasto_id' => null,
                'retirado_por_id' => $actor->id, 'retirado_at' => now(), 'token_retiro' => $token])->save();
            $this->auditoria->registrarGasto('gasto.anulacion_retirada', $gasto, $actor, ['estado'], [
                'codigo' => $gasto->codigo, 'operacion_id' => $gasto->operacion_id, 'solicitud_id' => $solicitud->id,
            ]);

            return $solicitud;
        }));
    }

    private static function huellaAnulacion(Gasto $gasto, string $motivo): string
    {
        return hash('sha256', json_encode([$gasto->id, $gasto->estado->value, $gasto->version, (string) $gasto->importe, $motivo],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function unicaSolicitud(\Closure $operacion): SolicitudAnulacionGasto
    {
        try {
            return $operacion();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'La solicitud ya se registró. Recarga la ficha.']);
        }
    }

    /**
     * E2.3D (P6): UUID de idempotencia normalizado a minúsculas, como en M10.2 (ServicioCompromisos::token). En Percona
     * las columnas usan utf8mb4_unicode_ci (no distinguen mayúsculas) y en SQLite se comparan bytes: normalizado, un
     * reintento con el mismo UUID se reconoce igual en ambos motores y nunca se guardan dos grafías del mismo UUID.
     */
    /**
     * @return list<int> autor y editores del borrador (el gasto guarda el último; la bitácora, todos) y quienes
     *                   adjuntaron sus comprobantes (B-05: adjuntar el respaldo también modifica el expediente que se confirma).
     */
    public function participantesGasto(Gasto $gasto): array
    {
        $editores = DB::table('eventos_auditoria')->where('entidad_tipo', 'gasto')->where('entidad_id', $gasto->id)
            ->whereIn('accion', ['gasto.creado', 'gasto.borrador_actualizado'])->whereNotNull('actor_id')
            ->distinct()->pluck('actor_id')->map(fn ($id) => (int) $id)->all();
        $adjuntaron = $gasto->comprobantes()->distinct()->pluck('registrado_por_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique(array_filter([(int) $gasto->creado_por_id, (int) $gasto->editado_por_id, ...$editores, ...$adjuntaron])));
    }

    /**
     * D-08 y D-08-bis: personas que no pueden autorizar la anulación del gasto (además del solicitante): los
     * participantes del expediente y quien lo confirmó originalmente.
     *
     * @return list<int>
     */
    public function incompatiblesAnulacion(Gasto $gasto): array
    {
        return array_values(array_unique(array_filter([...$this->participantesGasto($gasto), (int) $gasto->confirmado_por_id])));
    }

    public static function token(string $token): string
    {
        return strtolower($token);
    }

    /** Una carrera sobre un token o una decisión única (UNIQUE) responde como reenvío, no como error del servidor. */
    private function unico(\Closure $operacion): Gasto
    {
        try {
            return $operacion();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Esta operación ya fue registrada por otro envío. Recarga la ficha.']);
        }
    }

    private function compromiso(Presupuesto $presupuesto, ?int $id): ?CompromisoPresupuestario
    {
        if ($id === null) {
            return null;
        }
        $previo = CompromisoPresupuestario::query()->whereKey($id)->where('presupuesto_id', $presupuesto->id)->firstOrFail();
        if ($previo->contrato_id !== null) {
            $contrato = Contrato::query()->with('proyecto:id,operacion_id')->lockForUpdate()->findOrFail($previo->contrato_id);
            if ((int) $contrato->proyecto->operacion_id !== (int) $presupuesto->operacion_id) {
                throw ValidationException::withMessages(['contrato_id' => 'El contrato no corresponde a la orden.']);
            }
        }

        return CompromisoPresupuestario::query()->whereKey($id)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail();
    }

    private function partida(Presupuesto $presupuesto, ?CompromisoPresupuestario $compromiso, ?int $id): ?PartidaPresupuesto
    {
        if ($id === null) {
            // Sin partida indicada, el gasto hereda la del compromiso (referencia histórica por ID de esa versión).
            return $compromiso?->partida_presupuesto_id === null ? null : PartidaPresupuesto::query()->find($compromiso->partida_presupuesto_id);
        }
        $partida = PartidaPresupuesto::query()->whereKey($id)->whereHas('version', fn ($q) => $q->where('presupuesto_id', $presupuesto->id)
            ->where('estado', 'aprobada'))->firstOrFail();
        if ($compromiso?->partida_presupuesto_id !== null && $compromiso->partida_presupuesto_id !== $partida->id) {
            throw ValidationException::withMessages(['partida_presupuesto_id' => 'La partida no coincide con el compromiso.']);
        }

        return $partida;
    }

    private function repetido(Gasto $gasto, string $tipo, string $token, string $huella, User $actor): bool
    {
        if (! Str::isUuid($token)) {
            throw ValidationException::withMessages(['token_envio' => 'Token de envío inválido.']);
        }
        $otro = MovimientoGasto::query()->where('token_envio', $token)->first();
        if ($otro !== null && ($otro->gasto_id !== $gasto->id || $otro->tipo !== $tipo)) {
            throw ValidationException::withMessages(['token_envio' => 'Este token pertenece a otra decisión.']);
        }
        $previo = $gasto->movimientos()->where('tipo', $tipo)->first();
        if ($previo === null) {
            return false;
        }
        if ($previo->token_envio !== $token || $previo->actor_id !== $actor->id || ! hash_equals($previo->huella, $huella)) {
            throw ValidationException::withMessages(['token_envio' => 'La decisión ya fue registrada. Recarga la ficha.']);
        }

        return true;
    }

    /** Decisión única por gasto y tipo, con su evento propio (gasto.confirmado / gasto.anulado); nunca copia el motivo. */
    private function movimiento(Gasto $gasto, User $actor, string $tipo, string $token, string $huella, EstadoGasto $antes): void
    {
        $movimiento = $gasto->movimientos()->forceCreate(['tipo' => $tipo, 'token_envio' => $token, 'huella' => $huella,
            'actor_id' => $actor->id, 'created_at' => now()]);
        $this->auditoria->registrarGasto($tipo === 'confirmacion' ? 'gasto.confirmado' : 'gasto.anulado', $gasto, $actor, ['estado'], [
            'codigo' => $gasto->codigo, 'operacion_id' => $gasto->operacion_id, 'compromiso_presupuestario_id' => $gasto->compromiso_presupuestario_id,
            'contrato_id' => $gasto->contrato_id, 'importe' => (string) Dinero::normalizar($gasto->importe), 'movimiento_id' => $movimiento->id,
            'estado' => ['antes' => $antes->value, 'despues' => $gasto->estado->value],
        ]);
    }
}
