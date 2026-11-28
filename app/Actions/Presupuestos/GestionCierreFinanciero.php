<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoCierreFinanciero;
use App\Enums\EstadoComprobacion;
use App\Enums\ResultadoConciliacion;
use App\Models\CierreFinanciero;
use App\Models\ConciliacionFinanciera;
use App\Models\Operacion;
use App\Models\User;
use App\Queries\Presupuestos\ConciliacionEconomica;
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
 * No existe confirmación, devolución ni rechazo: la facultad institucional de cierre financiero no está definida
 * (D-04/D-05). Ser Administrador o aprobador técnico no la concede. Preparar exige gestionarPresupuesto (orden no
 * terminal; Administrador o Supervisor del área con el proceso asignado).
 * Orden de bloqueo: operación → presupuesto → contratos → compromisos → gastos → pagos → solicitud de cierre.
 */
class GestionCierreFinanciero
{
    public function __construct(private BloquearPresupuesto $bloquear, private ConciliacionEconomica $conciliacion,
        private RegistrarAuditoria $auditoria) {}

    public function evaluar(User $actor, Operacion $orden, string $token): ConciliacionFinanciera
    {
        $token = $this->exigirToken($token);
        $huellaEnvio = hash('sha256', "evaluar|{$actor->id}|{$orden->id}");

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $token, $huellaEnvio) {
            $orden = $this->bloquear->orden($actor, $orden);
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

    public function solicitar(User $actor, Operacion $orden, string $huellaVista, string $token): CierreFinanciero
    {
        $token = $this->exigirToken($token);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $huellaVista, $token) {
            $orden = $this->bloquear->orden($actor, $orden);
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
            if ($evaluacion['resultado'] !== ResultadoConciliacion::Conciliado) {
                $motivos = collect($evaluacion['comprobaciones'])->filter(fn ($c) => $c['clave'] !== 'autorizacion'
                    && in_array($c['estado'], [EstadoComprobacion::Pendiente, EstadoComprobacion::Bloqueado], true))
                    ->map(fn ($c) => "{$c['etiqueta']}: {$c['detalle']}")->values()->all();
                throw ValidationException::withMessages(['cierre' => $evaluacion['resultado'] === ResultadoConciliacion::NoAplica
                    ? ['La orden no tiene presupuesto ni movimientos económicos: no hay cierre financiero que solicitar. Su tratamiento depende de D-05.']
                    : ['No se puede solicitar el cierre financiero:', ...$motivos]]);
            }
            if (CierreFinanciero::query()->where('abierta_operacion_id', $orden->id)->exists()) {
                throw ValidationException::withMessages(['cierre' => 'Ya existe una solicitud de cierre financiero pendiente de autorización para estos mismos datos.']);
            }
            $cierre = (new CierreFinanciero)->forceFill(['operacion_id' => $orden->id, 'conciliacion_financiera_id' => $foto->id,
                'abierta_operacion_id' => $orden->id, 'estado' => EstadoCierreFinanciero::PendienteAutorizacion, 'huella' => $evaluacion['huella'],
                'token_envio' => $token, 'solicitado_por_id' => $actor->id, 'solicitado_at' => now()]);
            $cierre->save();
            $cierre->forceFill(['codigo' => sprintf('CFN-%d-%06d', now(Operacion::ZONA)->year, $cierre->id)])->save();
            $this->auditar('cierre_financiero.solicitado', $cierre, $actor, ['estado'], [
                'conciliacion_id' => $foto->id, 'estado' => ['antes' => null, 'despues' => $cierre->estado->value],
            ]);

            return $cierre;
        }));
    }

    public function retirar(User $actor, Operacion $orden, int $cierreId, string $token): CierreFinanciero
    {
        $token = $this->exigirToken($token);

        return $this->unico(fn () => DB::transaction(function () use ($actor, $orden, $cierreId, $token) {
            $orden = $this->bloquear->orden($actor, $orden);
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
