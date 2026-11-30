<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoCierreFinanciero;
use App\Enums\EstadoComprobacion;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\FacultadEconomica;
use App\Enums\ResultadoConciliacion;
use App\Enums\TipoAutorizacion;
use App\Models\CierreFinanciero;
use App\Models\ConciliacionFinanciera;
use App\Models\Operacion;
use App\Models\ReintegroPago;
use App\Models\SolicitudAnulacionGasto;
use App\Models\SolicitudAnulacionPago;
use App\Models\SolicitudAutorizacion;
use App\Models\SolicitudCierreCompromiso;
use App\Models\SolicitudPago;
use App\Models\User;
use App\Queries\Notificaciones\DestinatariosAviso;
use App\Queries\Presupuestos\ConciliacionEconomica;
use App\Queries\Presupuestos\FacultadesEconomicas;
use App\Support\Presupuestos\DecisionesFinancieras;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * M10.5 (RF-084, RF-086): conciliación y solicitud de cierre financiero.
 * - evaluar: recalcula la conciliación con bloqueos y guarda una fotografía inmutable; si había una solicitud pendiente
 *   con otra huella, la marca «desactualizada» en la misma transacción.
 * - solicitar: exige el resultado «conciliado» recalculado en la transacción y que la huella coincida con la que vio
 *   quien solicita (si los datos cambiaron, se rechaza). A lo sumo una solicitud pendiente por orden.
 * - retirar: deja sin efecto una solicitud pendiente, sin borrarla.
 * - confirmar (B-08, D-05 §3.5): el conciliador designado e independiente confirma la solicitud pendiente sobre la misma
 *   huella, recalculada con bloqueos. No la confirma quien la solicitó ni quien autorizó pagos de la orden (D-04 §5). El
 *   cierre confirmado es definitivo e impide nuevos movimientos mientras esté vigente (BloquearPresupuesto). D-20: una
 *   reapertura autorizada (GestionReaperturaCierre) le quita la vigencia sin modificarlo y abre un ciclo nuevo; D-22:
 *   los ajustes posteriores a la finalización son actos nuevos (GestionAjustesPoscierre), bloqueados hasta D-23.
 * - D-24: en una orden cancelada con registros se solicita y confirma un cierre de tipo «cancelacion» con las mismas
 *   comprobaciones; nunca finaliza la orden. D-25: cancelada sin registros, solo detección (sin «no aplica»).
 * - devolver (D-19): el conciliador independiente devuelve la solicitud con motivo; sin rechazo definitivo.
 * - «No aplica» (D-05 §3.6): sin presupuesto ni movimientos, el gestor lo solicita con justificación y el conciliador lo
 *   confirma; exige el cierre técnico cumplido. La ausencia de registros no basta por sí sola.
 * Ser Administrador o aprobador técnico no concede la facultad económica. Preparar exige una designación de gestor
 * económico vigente y el alcance de la orden.
 * Orden de bloqueo: operación → presupuesto → contratos → compromisos → gastos → pagos → solicitud de cierre.
 */
class GestionCierreFinanciero
{
    public function __construct(private BloquearPresupuesto $bloquear, private ConciliacionEconomica $conciliacion,
        private RegistrarAuditoria $auditoria, private FacultadesEconomicas $facultades,
        private AvisarSinDecisorIndependiente $sinDecisor, private DestinatariosAviso $destinatarios) {}

    public function evaluar(User $actor, Operacion $orden, string $token): ConciliacionFinanciera
    {
        $token = $this->exigirToken($token);
        $huellaEnvio = hash('sha256', "evaluar|{$actor->id}|{$orden->id}");

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $token, $huellaEnvio) {
            // Evaluar solo fotografía: se admite también con el cierre confirmado (no es un movimiento económico).
            $orden = $this->bloquear->orden($actor, $orden, self::habilidad($orden, false), permitirCerrada: true);
            if (($previa = ConciliacionFinanciera::query()->where('token_envio', $token)->first()) !== null) {
                if ($previa->operacion_id !== $orden->id || $previa->evaluado_por_id !== $actor->id || ! hash_equals($previa->huella_envio, $huellaEnvio)) {
                    throw ValidationException::withMessages(['token_envio' => 'Este formulario se utilizó con otros datos.']);
                }

                return $previa;
            }
            [$foto] = $this->fotografiar($actor, $orden, $token, $huellaEnvio);

            return $foto;
        }));
    }

    public function solicitar(User $actor, Operacion $orden, string $huellaVista, string $token, ?string $justificacion = null): CierreFinanciero
    {
        $token = $this->exigirToken($token);
        $justificacion = trim((string) $justificacion);
        $justificacion = $justificacion === '' ? null : $justificacion;

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $huellaVista, $token, $justificacion) {
            $orden = $this->bloquear->orden($actor, $orden, self::habilidad($orden, false));
            if (($previa = CierreFinanciero::query()->where('token_envio', $token)->first()) !== null) {
                if ($previa->operacion_id !== $orden->id || $previa->solicitado_por_id !== $actor->id || ! hash_equals($previa->huella, $huellaVista)) {
                    throw ValidationException::withMessages(['token_envio' => 'Este formulario se utilizó con otros datos.']);
                }

                return $previa;
            }
            [$foto, $evaluacion] = $this->fotografiar($actor, $orden, (string) Str::uuid(), hash('sha256', "solicitar|{$actor->id}|{$orden->id}|{$token}"));
            if (! hash_equals($evaluacion['huella'], $huellaVista)) {
                throw ValidationException::withMessages(['huella' => 'La conciliación cambió desde que la consultaste (otro movimiento o decisión se registró). Revisa el resumen actualizado antes de solicitar.']);
            }
            $cancelada = $orden->estado === EstadoOperacion::Cancelada;
            if ($cancelada && $evaluacion['resultado'] === ResultadoConciliacion::NoAplica) {
                // D-25: la orden cancelada sin registros solo se detecta; ni exención ni «no aplica» sin decisión ratificada.
                throw ValidationException::withMessages(['cierre' => DecisionesFinancieras::MOTIVO_D25]);
            }
            if ($evaluacion['resultado'] === ResultadoConciliacion::NoAplica) {
                // D-05 §3.6: el gestor justifica que no hay impacto económico ni obligaciones pendientes.
                // A-1: obligatoria, no vacía tras eliminar espacios y hasta 2,000 caracteres (sin mínimo arbitrario).
                if ($justificacion === null || mb_strlen($justificacion) > 2000) {
                    throw ValidationException::withMessages(['justificacion' => 'Justifica (hasta 2,000 caracteres) por qué la orden no tiene impacto económico ni obligaciones pendientes. La ausencia de registros no basta por sí sola.']);
                }
                self::exigirCierreTecnico($evaluacion);
            } elseif ($evaluacion['resultado'] !== ResultadoConciliacion::Conciliado) {
                $motivos = collect($evaluacion['comprobaciones'])->filter(fn ($c) => $c['clave'] !== 'autorizacion'
                    && in_array($c['estado'], [EstadoComprobacion::Pendiente, EstadoComprobacion::Bloqueado], true))
                    ->map(fn ($c) => "{$c['etiqueta']}: {$c['detalle']}")->values()->all();
                throw ValidationException::withMessages(['cierre' => ['No se puede solicitar el cierre financiero:', ...$motivos]]);
            } else {
                // Con movimientos económicos no cabe «no aplica».
                $justificacion = null;
            }
            if (CierreFinanciero::query()->where('abierta_operacion_id', $orden->id)->exists()) {
                throw ValidationException::withMessages(['cierre' => 'Ya existe una solicitud de cierre financiero pendiente de autorización para estos mismos datos.']);
            }
            // D-20/D-24: la solicitud nace en el ciclo actual (reaperturas autorizadas) y con el tipo que fija el estado.
            $cierre = (new CierreFinanciero)->forceFill(['operacion_id' => $orden->id, 'conciliacion_financiera_id' => $foto->id,
                'abierta_operacion_id' => $orden->id, 'estado' => EstadoCierreFinanciero::PendienteAutorizacion, 'huella' => $evaluacion['huella'],
                'justificacion_no_aplica' => $justificacion, 'tipo' => $cancelada ? CierreFinanciero::CANCELACION : CierreFinanciero::ORDINARIO,
                'ciclo' => CierreFinanciero::cicloActual((int) $orden->id),
                'token_envio' => $token, 'solicitado_por_id' => $actor->id, 'solicitado_at' => now()]);
            $cierre->save();
            $cierre->forceFill(['codigo' => sprintf('CFN-%d-%06d', now(Operacion::ZONA)->year, $cierre->id)])->save();
            $this->auditar('cierre_financiero.solicitado', $cierre, $actor, ['estado'], [
                'conciliacion_id' => $foto->id, 'estado' => ['antes' => null, 'despues' => $cierre->estado->value],
                'resultado' => $evaluacion['resultado']->value, 'tipo' => $cierre->tipo, 'ciclo' => $cierre->ciclo,
            ]);
            // D6: sin conciliador independiente elegible, la solicitud queda pendiente y se avisa al Administrador.
            $excluidos = [(int) $actor->id, ...self::autorizadoresPago($orden)];
            $this->sinDecisor->avisarSiFalta($orden, $actor, 'cierre-financiero-'.$cierre->id, $cancelada
                ? $this->destinatarios->conciliadoresCierreCancelacion($orden, $excluidos)
                : $this->destinatarios->conciliadoresCierre($orden, $excluidos));

            return $cierre;
        }));
    }

    public function retirar(User $actor, Operacion $orden, int $cierreId, string $token): CierreFinanciero
    {
        $token = $this->exigirToken($token);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $cierreId, $token) {
            $orden = $this->bloquear->orden($actor, $orden, self::habilidad($orden, false));
            $cierre = CierreFinanciero::query()->whereKey($cierreId)->where('operacion_id', $orden->id)->lockForUpdate()->firstOrFail();
            $huella = hash('sha256', "retirar|{$actor->id}|{$orden->id}|{$cierre->id}");
            if ($cierre->token_retiro !== null && $cierre->token_retiro === $token) {
                if ($cierre->retirado_por_id !== $actor->id || ! hash_equals((string) $cierre->huella_retiro, $huella)) {
                    throw ValidationException::withMessages(['token_envio' => 'Este formulario se utilizó con otros datos.']);
                }

                return $cierre;
            }
            if (CierreFinanciero::query()->where('token_retiro', $token)->exists()) {
                throw ValidationException::withMessages(['token_envio' => 'Este token pertenece a otra solicitud.']);
            }
            if ($cierre->estado !== EstadoCierreFinanciero::PendienteAutorizacion) {
                throw ValidationException::withMessages(['cierre' => "La solicitud está «{$cierre->estado->etiqueta()}» y ya no se retira. Recarga el resumen."]);
            }
            $cierre->forceFill(['estado' => EstadoCierreFinanciero::Retirado, 'abierta_operacion_id' => null, 'retirado_por_id' => $actor->id,
                'retirado_at' => now(), 'token_retiro' => $token, 'huella_retiro' => $huella])->save();
            $this->auditar('cierre_financiero.retirado', $cierre, $actor, ['estado'], [
                'estado' => ['antes' => EstadoCierreFinanciero::PendienteAutorizacion->value, 'despues' => $cierre->estado->value],
            ]);

            return $cierre;
        }));
    }

    /**
     * B-08 (D-05 §3.5): confirmación del cierre por el conciliador designado e independiente. Se revalidan con la orden,
     * el presupuesto, los movimientos y la solicitud bloqueados: facultad vigente, incompatibilidades, huella vista y
     * recalculada, resultado y actuaciones pendientes. Un reenvío del mismo token devuelve la misma decisión.
     */
    public function confirmar(User $actor, Operacion $orden, int $cierreId, string $huellaVista, string $token): CierreFinanciero
    {
        $token = $this->exigirToken($token);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $cierreId, $huellaVista, $token) {
            $orden = $this->bloquear->orden($actor, $orden, self::habilidad($orden, true), permitirCerrada: true);
            $cierre = CierreFinanciero::query()->whereKey($cierreId)->where('operacion_id', $orden->id)->lockForUpdate()->firstOrFail();
            $huellaDecision = hash('sha256', "confirmar|{$actor->id}|{$orden->id}|{$cierre->id}|{$huellaVista}");
            if ($cierre->token_decision !== null && $cierre->token_decision === $token) {
                if ((int) $cierre->confirmado_por_id !== (int) $actor->id || ! hash_equals((string) $cierre->huella_decision, $huellaDecision)) {
                    throw ValidationException::withMessages(['token_envio' => 'Este formulario se utilizó con otros datos.']);
                }

                return $cierre;
            }
            if (CierreFinanciero::query()->where('token_decision', $token)->exists()) {
                throw ValidationException::withMessages(['token_envio' => 'Este token pertenece a otra decisión.']);
            }
            BloquearPresupuesto::exigirSinCierreConfirmado($orden);
            if ($cierre->estado !== EstadoCierreFinanciero::PendienteAutorizacion) {
                throw ValidationException::withMessages(['cierre' => "La solicitud está «{$cierre->estado->etiqueta()}» y ya no se confirma. Recarga el resumen."]);
            }
            if (! hash_equals($cierre->huella, $huellaVista)) {
                throw ValidationException::withMessages(['huella' => 'La solicitud que revisaste ya no coincide con la registrada. Recarga el resumen.']);
            }
            // D-04 §5 (D5): incompatibilidades por participación registrada en esta orden.
            if ((int) $cierre->solicitado_por_id === (int) $actor->id) {
                throw ValidationException::withMessages(['cierre' => 'No puedes confirmar un cierre que solicitaste: debe confirmarlo otro conciliador designado.']);
            }
            if (in_array((int) $actor->id, self::autorizadoresPago($orden), true)) {
                throw ValidationException::withMessages(['cierre' => 'Autorizaste pagos de esta orden: su conciliación y cierre corresponden a otro conciliador designado.']);
            }
            // Revalidación con las designaciones bloqueadas (FOR UPDATE dentro de la transacción).
            if (! $this->facultades->tiene($actor, $orden, FacultadEconomica::Conciliador, $orden->estado !== EstadoOperacion::Cancelada)) {
                throw ValidationException::withMessages(['cierre' => 'No tienes una designación vigente de conciliador para esta orden.']);
            }
            // D-20: solo se confirma una solicitud del ciclo actual (una anterior a una reapertura ya no vale).
            if ($cierre->ciclo !== CierreFinanciero::cicloActual((int) $orden->id)) {
                throw ValidationException::withMessages(['cierre' => 'La solicitud pertenece a un ciclo de conciliación anterior a una reapertura. Solicita el cierre de nuevo.']);
            }
            $evaluacion = $this->conciliacion->evaluar($orden, true, true);
            if (! hash_equals($evaluacion['huella'], $cierre->huella)) {
                throw ValidationException::withMessages(['huella' => 'Los datos económicos o técnicos cambiaron desde la solicitud. El gestor debe actualizar la conciliación y solicitar de nuevo.']);
            }
            if ($cierre->esNoAplica()) {
                if ($evaluacion['resultado'] !== ResultadoConciliacion::NoAplica) {
                    throw ValidationException::withMessages(['cierre' => 'La orden ya tiene registros económicos: «no aplica» no corresponde.']);
                }
                self::exigirCierreTecnico($evaluacion);
            } elseif ($evaluacion['resultado'] !== ResultadoConciliacion::Conciliado) {
                throw ValidationException::withMessages(['cierre' => 'La conciliación no está completa: '.$evaluacion['resultado']->etiqueta().'.']);
            }
            // Actuación pendiente incompatible: una versión presupuestaria pendiente de decisión cambiaría el autorizado (A-4).
            if (SolicitudAutorizacion::query()->where('operacion_id', $orden->id)->where('tipo', TipoAutorizacion::Presupuestaria->value)
                ->where('estado', EstadoSolicitudAutorizacion::Pendiente->value)->exists()) {
                throw ValidationException::withMessages(['cierre' => 'Hay una solicitud presupuestaria pendiente de decisión: debe resolverse antes del cierre.']);
            }
            // D-08/D-14 y B-06/B-07: también una anulación de gasto o de pago, un reintegro, o una liberación, reducción,
            // cancelación o declaración de cumplimiento de compromiso pendientes.
            if (self::correccionesPendientes($orden)) {
                throw ValidationException::withMessages(['cierre' => 'Hay una corrección económica pendiente de autorización (anulación de gasto o de pago, reintegro, o liberación, reducción, cancelación o cumplimiento de un compromiso): debe resolverse antes del cierre.']);
            }
            $cierre->forceFill(['estado' => EstadoCierreFinanciero::Confirmado, 'abierta_operacion_id' => null,
                'cerrada_operacion_id' => $orden->id, 'confirmado_por_id' => $actor->id, 'confirmado_at' => now(),
                'token_decision' => $token, 'huella_decision' => $huellaDecision])->save();
            $this->auditar('cierre_financiero.confirmado', $cierre, $actor, ['estado'], [
                'conciliacion_id' => $cierre->conciliacion_financiera_id, 'resultado' => $evaluacion['resultado']->value,
                'estado' => ['antes' => EstadoCierreFinanciero::PendienteAutorizacion->value, 'despues' => $cierre->estado->value],
                'tipo' => $cierre->tipo, 'ciclo' => $cierre->ciclo,
            ]);

            return $cierre;
        }));
    }

    /**
     * D-19: el conciliador independiente devuelve la solicitud pendiente con motivo obligatorio. La solicitud queda
     * «devuelta» (terminal, sin rechazo definitivo) y el gestor puede presentar otra. Mismas condiciones de elegibilidad
     * que confirmar, para que una persona incompatible no bloquee el cierre. Sin efecto económico.
     */
    public function devolver(User $actor, Operacion $orden, int $cierreId, string $motivo, string $token): CierreFinanciero
    {
        $token = $this->exigirToken($token);
        $motivo = trim($motivo);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $cierreId, $motivo, $token) {
            $orden = $this->bloquear->orden($actor, $orden, self::habilidad($orden, true), permitirCerrada: true);
            $cierre = CierreFinanciero::query()->whereKey($cierreId)->where('operacion_id', $orden->id)->lockForUpdate()->firstOrFail();
            if ($cierre->token_devolucion !== null && $cierre->token_devolucion === $token) {
                if ((int) $cierre->devuelto_por_id !== (int) $actor->id || $cierre->motivo_devolucion !== $motivo) {
                    throw ValidationException::withMessages(['token_envio' => 'Este formulario se utilizó con otros datos.']);
                }

                return $cierre;
            }
            if (CierreFinanciero::query()->where('token_devolucion', $token)->exists()) {
                throw ValidationException::withMessages(['token_envio' => 'Este token pertenece a otra decisión.']);
            }
            if ($motivo === '' || mb_strlen($motivo) > 2000) {
                throw ValidationException::withMessages(['motivo_devolucion' => 'Indica el motivo de la devolución (hasta 2,000 caracteres).']);
            }
            if ($cierre->estado !== EstadoCierreFinanciero::PendienteAutorizacion) {
                throw ValidationException::withMessages(['cierre' => "La solicitud está «{$cierre->estado->etiqueta()}» y ya no se devuelve. Recarga el resumen."]);
            }
            if ((int) $cierre->solicitado_por_id === (int) $actor->id) {
                throw ValidationException::withMessages(['cierre' => 'No puedes devolver un cierre que solicitaste: debe revisarlo otro conciliador designado.']);
            }
            if (in_array((int) $actor->id, self::autorizadoresPago($orden), true)) {
                throw ValidationException::withMessages(['cierre' => 'Autorizaste pagos de esta orden: su conciliación y cierre corresponden a otro conciliador designado.']);
            }
            if (! $this->facultades->tiene($actor, $orden, FacultadEconomica::Conciliador, $orden->estado !== EstadoOperacion::Cancelada)) {
                throw ValidationException::withMessages(['cierre' => 'No tienes una designación vigente de conciliador para esta orden.']);
            }
            $cierre->forceFill(['estado' => EstadoCierreFinanciero::Devuelto, 'abierta_operacion_id' => null,
                'devuelto_por_id' => $actor->id, 'devuelto_at' => now(), 'motivo_devolucion' => $motivo,
                'token_devolucion' => $token])->save();
            $this->auditar('cierre_financiero.devuelto', $cierre, $actor, ['estado'], [
                'conciliacion_id' => $cierre->conciliacion_financiera_id,
                'estado' => ['antes' => EstadoCierreFinanciero::PendienteAutorizacion->value, 'despues' => $cierre->estado->value],
            ]);

            return $cierre;
        }));
    }

    /**
     * D-24: en una orden cancelada (terminal) solo se prepara y decide el cierre de cancelación, con sus habilidades
     * propias; en las demás, las ordinarias. Una orden finalizada no admite ninguno (no hay transiciones desde ella).
     */
    private static function habilidad(Operacion $orden, bool $decidir): string
    {
        // Eloquent aplica el cast del enum también con value(): se compara con el caso, no con su cadena.
        $cancelada = Operacion::query()->whereKey($orden->getKey())->firstOrFail()->estado === EstadoOperacion::Cancelada;

        return match (true) {
            $cancelada && $decidir => 'decidirCierreCancelacion',
            $cancelada => 'prepararCierreCancelacion',
            $decidir => 'decidirCierreFinanciero',
            default => 'gestionarPresupuesto',
        };
    }

    /** B-06/B-07: solicitudes abiertas que cambiarían los datos certificados si se autorizaran. */
    public static function correccionesPendientes(Operacion $orden): bool
    {
        $deLaOrden = fn ($q) => $q->where('operacion_id', $orden->id);

        return SolicitudAnulacionGasto::query()->whereNotNull('abierta_gasto_id')->whereHas('gasto', $deLaOrden)->exists()
            || SolicitudCierreCompromiso::query()->whereNotNull('abierta_compromiso_presupuestario_id')->whereHas('compromiso', $deLaOrden)->exists()
            || SolicitudAnulacionPago::query()->whereNotNull('abierta_pago_id')->whereHas('pago', $deLaOrden)->exists()
            || ReintegroPago::query()->whereNotNull('abierto_pago_id')->whereHas('pago', $deLaOrden)->exists();
    }

    /** @return list<int> quienes autorizaron alguna solicitud de pago de la orden (participación registrada, D5). */
    public static function autorizadoresPago(Operacion $orden): array
    {
        return SolicitudPago::query()->whereNotNull('autorizado_por_id')
            ->whereHas('pago', fn ($q) => $q->where('operacion_id', $orden->id))
            ->distinct()->pluck('autorizado_por_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** «No aplica» no evalúa el hito técnico en el resultado: se exige aparte (orden en revisión con cierre técnico). */
    private static function exigirCierreTecnico(array $evaluacion): void
    {
        $tecnico = collect($evaluacion['comprobaciones'])->firstWhere('clave', 'tecnico');
        if ($tecnico === null || $tecnico['estado'] !== EstadoComprobacion::Correcto) {
            throw ValidationException::withMessages(['cierre' => 'El cierre financiero exige antes el cierre técnico: '.($tecnico['detalle'] ?? 'estado técnico no evaluado').'.']);
        }
    }

    /**
     * Recalcula con bloqueos, guarda la fotografía y, si hay una solicitud pendiente con otra huella, la desactualiza.
     *
     * @return array{0: ConciliacionFinanciera, 1: array<string, mixed>}
     */
    private function fotografiar(User $actor, Operacion $orden, string $token, string $huellaEnvio): array
    {
        $evaluacion = $this->conciliacion->evaluar($orden, true, true);
        $i = $evaluacion['importes'];
        $foto = (new ConciliacionFinanciera)->forceFill([
            'operacion_id' => $orden->id, 'presupuesto_id' => $orden->presupuesto()->value('id'), 'moneda_id' => $evaluacion['moneda_id'],
            'version_autorizada_id' => $evaluacion['version_autorizada']?->id, 'resultado' => $evaluacion['resultado'],
            'autorizado' => $i['autorizado'], 'comprometido' => $i['comprometido'], 'gastado' => $i['gastado'], 'pagado' => $i['pagado'],
            'pendiente_pago' => $i['pendiente_pago'], 'remanente_compromisos' => $i['remanente_compromisos'], 'desviacion' => $i['desviacion'],
            'desviacion_pct' => $i['desviacion_pct'],
            'comprobaciones' => array_map(fn ($c) => ['clave' => $c['clave'], 'etiqueta' => $c['etiqueta'], 'estado' => $c['estado']->value, 'detalle' => $c['detalle']], $evaluacion['comprobaciones']),
            'huella' => $evaluacion['huella'], 'token_envio' => $token, 'huella_envio' => $huellaEnvio, 'evaluado_por_id' => $actor->id, 'created_at' => now(),
        ]);
        $foto->save();
        $this->auditoria->registrarConciliacion('conciliacion.evaluada', $foto->id, $actor, ['resultado'], [
            'operacion_id' => $orden->id, 'resultado' => $evaluacion['resultado']->value, 'moneda_id' => $evaluacion['moneda_id'],
            'version_autorizada_id' => $evaluacion['version_autorizada']?->id, 'autorizado' => $i['autorizado'], 'comprometido' => $i['comprometido'],
            'gastado' => $i['gastado'], 'pagado' => $i['pagado'], 'pendiente_pago' => $i['pendiente_pago'], 'desviacion' => $i['desviacion'],
            'desviacion_pct' => $i['desviacion_pct'], 'huella' => $evaluacion['huella'],
        ]);
        $pendiente = CierreFinanciero::query()->where('abierta_operacion_id', $orden->id)->lockForUpdate()->first();
        if ($pendiente !== null && ! hash_equals($pendiente->huella, $evaluacion['huella'])) {
            $pendiente->forceFill(['estado' => EstadoCierreFinanciero::Desactualizado, 'abierta_operacion_id' => null,
                'conciliacion_posterior_id' => $foto->id, 'desactualizado_at' => now()])->save();
            $this->auditar('conciliacion.desactualizada', $pendiente, $actor, ['estado'], [
                'conciliacion_id' => $foto->id, 'estado' => ['antes' => EstadoCierreFinanciero::PendienteAutorizacion->value, 'despues' => $pendiente->estado->value],
            ]);
        }

        return [$foto, $evaluacion];
    }

    private function auditar(string $evento, CierreFinanciero $cierre, User $actor, array $campos, array $valores): void
    {
        $this->auditoria->registrarCierreFinanciero($evento, $cierre, $actor, $campos, $valores + [
            'codigo' => $cierre->codigo, 'operacion_id' => $cierre->operacion_id, 'cierre_id' => $cierre->id, 'huella' => $cierre->huella,
        ]);
    }

    /** E2.3D (P6): UUID en minúsculas (ver GestionGastos::token), así el mismo envío se reconoce igual en SQLite y Percona. */
    private function exigirToken(string $token): string
    {
        if (! Str::isUuid($token)) {
            throw ValidationException::withMessages(['token_envio' => 'Token de envío inválido.']);
        }

        return GestionGastos::token($token);
    }

    /** Una carrera sobre un token o sobre la solicitud pendiente única responde como reenvío, no como error 500. */
    private function unico(\Closure $operacion): mixed
    {
        try {
            return $operacion();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['cierre' => 'Esta operación ya fue registrada por otro envío o ya existe una solicitud pendiente. Recarga el resumen.']);
        }
    }
}
