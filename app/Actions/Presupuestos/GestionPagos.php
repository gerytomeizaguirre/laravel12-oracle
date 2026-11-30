<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoGasto;
use App\Enums\EstadoPago;
use App\Enums\MetodoPago;
use App\Models\Contrato;
use App\Models\Gasto;
use App\Models\MovimientoPago;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\Presupuesto;
use App\Models\User;
use App\Queries\Presupuestos\PagosRealizados;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * M10.4 (RF-083, RF-068): pagos sobre gastos confirmados. Borrador → registrado como efectuado (definitivo) | cancelado.
 * - Un pago liquida un gasto confirmado de la orden; orden, presupuesto, compromiso, contrato y moneda se toman del gasto.
 *   No crea gastos, no reduce ni libera compromisos, no modifica contratos y no concilia con el banco.
 * - Registrar exige: gasto confirmado y vigente, saldo pendiente suficiente (Σ registrados + importe ≤ gasto), fecha ya
 *   ocurrida y no anterior al costo (un pago previo al costo sería un anticipo, sin política aprobada), comprobante del
 *   desembolso, referencia en transferencia/cheque y que esa referencia no esté ya registrada en su contexto.
 * - B-06: un pago registrado no se edita ni se revierte aquí. Su anulación acreditada y sus reintegros son actos propios
 *   (GestionCorreccionesPago); la corrección es anulación autorizada + pago sustituto (`corrige_pago_id`, D-03), que
 *   sigue este mismo circuito: mismo gasto, contexto del gasto, solicitud y autorización independientes y saldo neto.
 * Orden de bloqueo: operación → presupuesto → contrato → compromiso → gasto → pagos registrados del gasto → pago → movimientos.
 */
class GestionPagos
{
    public function __construct(private BloquearPresupuesto $bloquear, private PagosRealizados $pagos,
        private RegistrarAuditoria $auditoria, private TramitarSolicitudPago $solicitudes) {}

    public function guardar(User $actor, Operacion $orden, array $datos, ?int $pagoId = null): Pago
    {
        if (! Str::isUuid((string) ($datos['token_envio'] ?? ''))) {
            throw ValidationException::withMessages(['token_envio' => 'Token de envío inválido.']);
        }
        // E2.3D (P6): UUID en minúsculas, igual que en gastos: el mismo envío se reconoce igual en SQLite y Percona.
        $datos['token_envio'] = GestionGastos::token($datos['token_envio']);
        $importe = Dinero::monto($datos['importe'] ?? null)
            ?? throw ValidationException::withMessages(['importe' => 'Indica un importe positivo con hasta dos decimales.']);
        $fecha = $this->fecha($datos['fecha_pago'] ?? null);
        $metodo = MetodoPago::tryFrom((string) ($datos['metodo'] ?? ''))
            ?? throw ValidationException::withMessages(['metodo' => 'Selecciona un método de pago del catálogo.']);
        $referencia = $this->referencia($datos['referencia'] ?? null);
        $observacion = trim((string) ($datos['observacion'] ?? '')) ?: null;
        if ($observacion !== null && mb_strlen($observacion) > 1000) {
            throw ValidationException::withMessages(['observacion' => 'La observación admite hasta 1000 caracteres.']);
        }
        $gastoId = (int) ($datos['gasto_id'] ?? 0);
        $proveedorId = isset($datos['proveedor_id']) && $datos['proveedor_id'] !== '' ? (int) $datos['proveedor_id'] : null;
        $corrigeId = isset($datos['corrige_pago_id']) && $datos['corrige_pago_id'] !== '' ? (int) $datos['corrige_pago_id'] : null;
        $huella = hash('sha256', json_encode([$actor->id, $orden->id, $gastoId, $importe, $fecha, $metodo->value,
            $referencia, $proveedorId, $observacion, ...($corrigeId === null ? [] : [$corrigeId])], JSON_THROW_ON_ERROR));

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $datos, $pagoId, $importe, $fecha, $metodo,
            $referencia, $observacion, $gastoId, $proveedorId, $corrigeId, $huella) {
            $orden = $this->bloquear->orden($actor, $orden);
            $presupuesto = $this->bloquear->presupuesto($orden);
            if ($pagoId === null && ($previo = Pago::query()->where('token_envio', $datos['token_envio'])->first()) !== null) {
                if ($previo->operacion_id !== $orden->id || $previo->creado_por_id !== $actor->id || ! hash_equals($previo->huella_envio, $huella)) {
                    throw ValidationException::withMessages(['token_envio' => 'Este formulario se utilizó con otros datos.']);
                }

                return $previo;
            }
            $actual = $pagoId === null ? null : Pago::query()->whereKey($pagoId)->where('presupuesto_id', $presupuesto->id)->firstOrFail();
            if ($actual !== null && $actual->gasto_id !== $gastoId) {
                throw ValidationException::withMessages(['gasto_id' => 'El gasto de un borrador de pago no cambia; cancela el borrador y crea otro.']);
            }
            if ($actual !== null && $corrigeId !== null && $actual->corrige_pago_id !== $corrigeId) {
                throw ValidationException::withMessages(['corrige_pago_id' => 'El pago que sustituye un borrador no cambia; cancela el borrador y crea otro.']);
            }
            [$gasto, $contrato] = $this->contexto($presupuesto, $gastoId);
            $pago = $actual === null ? null : Pago::query()->whereKey($actual->id)->lockForUpdate()->firstOrFail();
            if ($pago !== null) {
                if (Pago::query()->where('token_ultima_edicion', $datos['token_envio'])->whereKeyNot($pago->id)->exists()) {
                    throw ValidationException::withMessages(['token_envio' => 'Este formulario pertenece a otro pago.']);
                }
                if ($pago->token_ultima_edicion === $datos['token_envio']) {
                    if ($pago->editado_por_id !== $actor->id || ! hash_equals((string) $pago->huella_ultima_edicion, $huella)) {
                        throw ValidationException::withMessages(['token_envio' => 'Este formulario ya se utilizó con otros datos.']);
                    }

                    return $pago;
                }
                if ($pago->estado !== EstadoPago::Borrador || $pago->version !== (int) ($datos['version'] ?? 0)) {
                    throw ValidationException::withMessages(['version' => 'El borrador de pago cambió o ya no es editable. Recarga la ficha.']);
                }
            }
            if ($actual === null && $corrigeId !== null) {
                $this->exigirSustituible($presupuesto, $gasto, $corrigeId);
            }
            $this->exigirProveedor($contrato, $proveedorId);
            if ($fecha < $gasto->fecha_incurrido->toDateString()) {
                throw ValidationException::withMessages(['fecha_pago' => 'La fecha del pago no puede ser anterior a la del costo: un pago previo sería un anticipo, que no está habilitado sin política aprobada.']);
            }
            $pendiente = $this->pagos->pendienteGasto($gasto, true);
            if (Dinero::mayorQue($importe, $pendiente)) {
                throw ValidationException::withMessages(['importe' => 'El importe supera el saldo pendiente del gasto ('.Dinero::formatear($pendiente).').']);
            }
            $atributos = ['importe' => $importe, 'fecha_pago' => $fecha, 'metodo' => $metodo, 'referencia' => $referencia,
                'proveedor_id' => $proveedorId, 'observacion' => $observacion];
            if ($pago === null) {
                $pago = (new Pago)->forceFill($atributos + ['operacion_id' => $orden->id, 'presupuesto_id' => $presupuesto->id,
                    'gasto_id' => $gasto->id, 'compromiso_presupuestario_id' => $gasto->compromiso_presupuestario_id,
                    'contrato_id' => $gasto->contrato_id, 'moneda_id' => $gasto->moneda_id, 'estado' => EstadoPago::Borrador, 'corrige_pago_id' => $corrigeId,
                    'token_envio' => $datos['token_envio'], 'huella_envio' => $huella, 'creado_por_id' => $actor->id]);
                $pago->save();
                $pago->forceFill(['codigo' => sprintf('PAG-%d-%06d', now(Operacion::ZONA)->year, $pago->id)])->save();
                $evento = 'pago.creado';
            } else {
                $this->solicitudes->invalidar($pago, $actor);
                $pago->forceFill($atributos + ['version' => $pago->version + 1, 'token_ultima_edicion' => $datos['token_envio'],
                    'huella_ultima_edicion' => $huella, 'editado_por_id' => $actor->id])->save();
                $evento = 'pago.borrador_actualizado';
            }
            $this->auditar($evento, $pago, $actor, ['importe', 'fecha_pago', 'metodo', 'referencia', 'proveedor_id'],
                ['estado' => EstadoPago::Borrador->value, 'corrige_pago_id' => $pago->corrige_pago_id]);

            return $pago;
        }));
    }

    public function registrar(User $actor, Operacion $orden, int $pagoId, int $version, string $token): Pago
    {
        $token = GestionGastos::token($token);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $pagoId, $version, $token) {
            $orden = $this->bloquear->orden($actor, $orden);
            $presupuesto = $this->bloquear->presupuesto($orden);
            $actual = Pago::query()->whereKey($pagoId)->where('presupuesto_id', $presupuesto->id)->firstOrFail();
            [$gasto, $contrato] = $this->contexto($presupuesto, $actual->gasto_id, false);
            $pagado = $this->pagos->pagadoGasto($gasto->id, true);
            $pago = Pago::query()->whereKey($actual->id)->lockForUpdate()->firstOrFail();
            $huella = hash('sha256', "registrar|{$actor->id}|{$orden->id}|{$pago->id}|{$version}");
            if ($this->repetido($pago, 'registro', $token, $huella, $actor)) {
                return $pago;
            }
            if ($pago->estado !== EstadoPago::Borrador || $pago->version !== $version) {
                throw ValidationException::withMessages(['version' => 'El borrador de pago cambió o ya no es registrable. Recarga la ficha.']);
            }
            $solicitud = $this->solicitudes->exigirAutorizacion($pago);
            if ($gasto->estado !== EstadoGasto::Confirmado) {
                throw ValidationException::withMessages(['gasto_id' => 'Solo se paga un gasto confirmado y vigente.']);
            }
            if ($pago->moneda_id !== $gasto->moneda_id || $pago->moneda_id !== $presupuesto->moneda_id
                || $pago->compromiso_presupuestario_id !== $gasto->compromiso_presupuestario_id || $pago->contrato_id !== $gasto->contrato_id) {
                throw ValidationException::withMessages(['gasto_id' => 'El contexto económico del pago ya no coincide con su gasto.']);
            }
            $this->exigirProveedor($contrato, $pago->proveedor_id);
            $fecha = $pago->fecha_pago->toDateString();
            if ($fecha > Operacion::hoy()) {
                throw ValidationException::withMessages(['fecha_pago' => 'Un pago con fecha futura no puede registrarse como efectuado.']);
            }
            if ($fecha < $gasto->fecha_incurrido->toDateString()) {
                throw ValidationException::withMessages(['fecha_pago' => 'La fecha del pago es anterior al costo: los anticipos no están habilitados.']);
            }
            if (! $pago->comprobantes()->exists()) {
                throw ValidationException::withMessages(['comprobante' => 'Adjunta la evidencia del desembolso antes de registrarlo. La factura del gasto no acredita el pago.']);
            }
            if ($pago->metodo->requiereReferencia() && $pago->referencia === null) {
                throw ValidationException::withMessages(['referencia' => 'Una transferencia o un cheque requieren su referencia externa.']);
            }
            $pendiente = Dinero::restar($gasto->importe, $pagado);
            if (Dinero::mayorQue($pago->importe, $pendiente)) {
                throw ValidationException::withMessages(['importe' => 'El pago supera el saldo pendiente del gasto ('.Dinero::formatear(Dinero::esPositivo($pendiente) ? $pendiente : '0').'). No se admiten sobrepagos.']);
            }
            $huellaReferencia = $this->huellaReferencia($pago);
            if ($huellaReferencia !== null && Pago::query()->where('huella_referencia', $huellaReferencia)->exists()) {
                throw ValidationException::withMessages(['referencia' => 'Esa referencia de desembolso ya está registrada para el mismo beneficiario, método y moneda.']);
            }
            $pago->forceFill(['estado' => EstadoPago::Registrado, 'registrado_por_id' => $actor->id, 'registrado_at' => now(),
                'huella_referencia' => $huellaReferencia])->save();
            $solicitud->forceFill(['abierta_pago_id' => null])->save();
            $this->movimiento($pago, $actor, 'registro', $token, $huella, EstadoPago::Borrador);

            return $pago;
        }));
    }

    public function cancelar(User $actor, Operacion $orden, int $pagoId, string $motivo, string $token): Pago
    {
        $token = GestionGastos::token($token);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $pagoId, $motivo, $token) {
            $orden = $this->bloquear->orden($actor, $orden);
            $presupuesto = $this->bloquear->presupuesto($orden);
            $pago = Pago::query()->whereKey($pagoId)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail();
            $motivo = trim($motivo);
            $huella = hash('sha256', "cancelar|{$actor->id}|{$orden->id}|{$pago->id}|{$motivo}");
            if ($this->repetido($pago, 'cancelacion', $token, $huella, $actor)) {
                return $pago;
            }
            if ($pago->estado !== EstadoPago::Borrador) {
                throw ValidationException::withMessages(['estado' => 'Solo se cancela un borrador. Un pago registrado se corrige con una anulación acreditada o un reintegro autorizados (B-06).']);
            }
            if (mb_strlen($motivo) < 5 || mb_strlen($motivo) > 500) {
                throw ValidationException::withMessages(['motivo_cancelacion' => 'Indica un motivo de entre 5 y 500 caracteres.']);
            }
            $this->solicitudes->invalidar($pago, $actor);
            $this->cerrarBorrador($pago, $actor, $motivo, $token, $huella);

            return $pago;
        }));
    }

    /**
     * Anulación de un gasto (M10.3): con pagos registrados se rechaza; sus borradores se cancelan con un motivo fijo.
     * Se llama con la operación, el presupuesto y el gasto ya bloqueados.
     */
    public function resolverAnulacionGasto(User $actor, Gasto $gasto): void
    {
        $this->exigirSinPagosRegistrados($gasto);
        $borradores = Pago::query()->where('gasto_id', $gasto->id)->where('estado', EstadoPago::Borrador->value)->orderBy('id')->lockForUpdate()->get();
        foreach ($borradores as $pago) {
            $motivo = "Cancelado por la anulación del gasto {$gasto->codigo}.";
            $this->solicitudes->invalidar($pago, $actor);
            $this->cerrarBorrador($pago, $actor, $motivo, null, hash('sha256', "anulacion-gasto|{$gasto->id}|{$pago->id}"));
        }
    }

    /**
     * D-08 y D-07 (B-06): un gasto se anula solo con pagado neto cero (sus pagos anulados o reintegrados por completo).
     * La cadena de corrección de un gasto con pagos (D-28) no está aprobada. También se comprueba al solicitar.
     */
    public function exigirSinPagosRegistrados(Gasto $gasto): void
    {
        if (Dinero::esPositivo($this->pagos->pagadoGasto($gasto->id, true))) {
            throw ValidationException::withMessages(['motivo_anulacion' => 'El gasto conserva pagos con importe neto pagado: no puede anularse hasta que esos desembolsos se anulen o se reintegren por completo con su autorización (B-06). Corregir un gasto con pagos (D-28) no está aprobado.']);
        }
    }

    /** D-03: el sustituto corrige un pago anulado del mismo gasto y es el único vigente (los borradores cancelados no cuentan). */
    private function exigirSustituible(Presupuesto $presupuesto, Gasto $gasto, int $corrigeId): void
    {
        $original = Pago::query()->whereKey($corrigeId)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail();
        if ($original->estado !== EstadoPago::Anulado) {
            throw ValidationException::withMessages(['corrige_pago_id' => 'Solo se sustituye un pago anulado mediante una anulación autorizada.']);
        }
        if ($original->gasto_id !== $gasto->id) {
            throw ValidationException::withMessages(['corrige_pago_id' => 'El pago sustituto debe liquidar el mismo gasto que el pago anulado.']);
        }
        if (Pago::query()->where('corrige_pago_id', $original->id)->where('estado', '<>', EstadoPago::Cancelado->value)->exists()) {
            throw ValidationException::withMessages(['corrige_pago_id' => 'Ese pago anulado ya tiene un pago sustituto vigente.']);
        }
    }

    /** @return array{0: Gasto, 1: ?Contrato} gasto bloqueado de este presupuesto (y su contrato, revalidado y bloqueado antes) */
    private function contexto(Presupuesto $presupuesto, int $gastoId, bool $exigirConfirmado = true): array
    {
        $previo = Gasto::query()->whereKey($gastoId)->where('presupuesto_id', $presupuesto->id)->firstOrFail();
        $contrato = null;
        if ($previo->contrato_id !== null) {
            $contrato = Contrato::query()->with('proyecto:id,operacion_id')->lockForUpdate()->findOrFail($previo->contrato_id);
            if ((int) $contrato->proyecto->operacion_id !== (int) $presupuesto->operacion_id) {
                throw ValidationException::withMessages(['gasto_id' => 'El contrato del gasto no corresponde a la orden.']);
            }
        }
        $gasto = Gasto::query()->whereKey($gastoId)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail();
        if ($exigirConfirmado && $gasto->estado !== EstadoGasto::Confirmado) {
            throw ValidationException::withMessages(['gasto_id' => 'Solo se paga un gasto confirmado y vigente: un borrador no es costo y un anulado no es obligación.']);
        }
        if ($gasto->moneda_id !== $presupuesto->moneda_id) {
            throw ValidationException::withMessages(['gasto_id' => 'La moneda del gasto no coincide con la del presupuesto.']);
        }

        return [$gasto, $contrato];
    }

    /** Pago contractual: el beneficiario debe ser parte del contrato. Sin contrato no se modela beneficiario. */
    private function exigirProveedor(?Contrato $contrato, ?int $proveedorId): void
    {
        if ($contrato === null) {
            if ($proveedorId !== null) {
                throw ValidationException::withMessages(['proveedor_id' => 'Un pago sin contrato no registra beneficiario externo.']);
            }

            return;
        }
        if ($proveedorId === null || ! $contrato->proveedores()->whereKey($proveedorId)->exists()) {
            throw ValidationException::withMessages(['proveedor_id' => 'Selecciona una parte del contrato como beneficiaria del pago.']);
        }
    }

    private function fecha(mixed $valor): string
    {
        $fecha = (string) $valor;
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || ! checkdate((int) substr($fecha, 5, 2), (int) substr($fecha, 8, 2), (int) substr($fecha, 0, 4))) {
            throw ValidationException::withMessages(['fecha_pago' => 'Indica una fecha válida.']);
        }

        return $fecha;
    }

    /** Referencia externa: texto plano acotado (sin HTML ni controles); se conserva tal cual y se compara normalizada. */
    private function referencia(mixed $valor): ?string
    {
        $referencia = trim((string) $valor);
        if ($referencia === '') {
            return null;
        }
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9 .\/_-]{2,59}$/', $referencia)) {
            throw ValidationException::withMessages(['referencia' => 'La referencia admite de 3 a 60 letras, números, espacios y . / _ -']);
        }

        return $referencia;
    }

    /** Contexto real del desembolso: método + moneda + referencia normalizada + beneficiario (o la orden, si no hay). */
    private function huellaReferencia(Pago $pago): ?string
    {
        if ($pago->referencia === null) {
            return null;
        }
        $clave = strtoupper((string) preg_replace('/[\s.\/_-]+/', '', $pago->referencia));
        $beneficiario = $pago->proveedor_id !== null ? 'proveedor:'.$pago->proveedor_id : 'orden:'.$pago->operacion_id;

        return hash('sha256', implode('|', [$pago->metodo->value, $pago->moneda_id, $clave, $beneficiario]));
    }

    private function cerrarBorrador(Pago $pago, User $actor, string $motivo, ?string $token, string $huella): void
    {
        $pago->forceFill(['estado' => EstadoPago::Cancelado, 'cancelado_por_id' => $actor->id, 'cancelado_at' => now(),
            'motivo_cancelacion' => $motivo])->save();
        $this->movimiento($pago, $actor, 'cancelacion', $token, $huella, EstadoPago::Borrador);
    }

    private function repetido(Pago $pago, string $tipo, string $token, string $huella, User $actor): bool
    {
        if (! Str::isUuid($token)) {
            throw ValidationException::withMessages(['token_envio' => 'Token de envío inválido.']);
        }
        $otro = MovimientoPago::query()->where('token_envio', $token)->first();
        if ($otro !== null && ($otro->pago_id !== $pago->id || $otro->tipo !== $tipo)) {
            throw ValidationException::withMessages(['token_envio' => 'Este token pertenece a otra decisión.']);
        }
        $previo = $pago->movimientos()->where('tipo', $tipo)->first();
        if ($previo === null) {
            return false;
        }
        if ($previo->token_envio !== $token || $previo->actor_id !== $actor->id || ! hash_equals($previo->huella, $huella)) {
            throw ValidationException::withMessages(['token_envio' => 'La decisión sobre este pago ya fue registrada. Recarga la ficha.']);
        }

        return true;
    }

    private function movimiento(Pago $pago, User $actor, string $tipo, ?string $token, string $huella, EstadoPago $antes): void
    {
        $movimiento = $pago->movimientos()->forceCreate(['tipo' => $tipo, 'token_envio' => $token, 'huella' => $huella,
            'actor_id' => $actor->id, 'created_at' => now()]);
        $this->auditar($tipo === 'registro' ? 'pago.registrado' : 'pago.cancelado', $pago, $actor, ['estado'], [
            'movimiento_id' => $movimiento->id, 'estado' => ['antes' => $antes->value, 'despues' => $pago->estado->value],
        ]);
    }

    /** Auditoría con IDs, importe exacto y transición; nunca la referencia, la observación ni el motivo. */
    private function auditar(string $evento, Pago $pago, User $actor, array $campos, array $valores): void
    {
        $this->auditoria->registrarPago($evento, $pago, $actor, $campos, $valores + [
            'codigo' => $pago->codigo, 'operacion_id' => $pago->operacion_id, 'gasto_id' => $pago->gasto_id,
            'compromiso_presupuestario_id' => $pago->compromiso_presupuestario_id, 'contrato_id' => $pago->contrato_id,
            'proveedor_id' => $pago->proveedor_id, 'importe' => (string) Dinero::normalizar($pago->importe),
            'metodo' => $pago->metodo->value, 'con_referencia' => $pago->referencia !== null,
        ]);
    }

    /** Una carrera sobre un token, una decisión o una referencia única (UNIQUE) responde como reenvío, no como error 500. */
    private function unico(\Closure $operacion): Pago
    {
        try {
            return $operacion();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Esta operación ya fue registrada por otro envío. Recarga la ficha.']);
        }
    }
}
