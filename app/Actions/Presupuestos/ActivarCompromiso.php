<?php

namespace App\Actions\Presupuestos;

use App\Enums\EstadoCompromiso;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\CompromisoPresupuestario;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * M10.2: activa un compromiso propuesto si cabe en el disponible de la versión aprobada (nunca de una propuesta
 * pendiente). Revalida partida y contrato (formalizado, misma orden y moneda, saldo contractual). La escritura es
 * condicional: dos activaciones simultáneas del mismo compromiso no duplican el importe.
 */
class ActivarCompromiso
{
    public function __construct(private ServicioCompromisos $servicio) {}

    public function ejecutar(User $actor, Operacion $operacion, int $compromisoId, ?string $token): CompromisoPresupuestario
    {
        try {
            return DB::transaction(function () use ($actor, $operacion, $compromisoId, $token) {
                [$operacion, $presupuesto] = $this->servicio->bloquear($actor, $operacion);
                $previo = CompromisoPresupuestario::query()->whereKey($compromisoId)->where('presupuesto_id', $presupuesto->id)->firstOrFail();
                $huella = $this->servicio->huella(TipoMovimientoCompromiso::Activacion, (int) $previo->id);
                if ($this->servicio->yaAplicada($token, $huella, (int) $previo->id)) {
                    return $previo;
                }
                $autorizada = $this->servicio->exigirVersionAutorizada($presupuesto);
                if ($previo->contrato_id !== null && $previo->estado === EstadoCompromiso::Propuesto) {
                    $this->servicio->exigirContrato($operacion, $presupuesto, (int) $previo->contrato_id, (string) $previo->importe_vigente, (int) $previo->id, true);
                }
                $compromiso = $this->servicio->compromiso($presupuesto, $compromisoId);
                if ($compromiso->estado !== EstadoCompromiso::Propuesto) {
                    throw ValidationException::withMessages(['estado' => "El compromiso {$compromiso->codigo} está «{$compromiso->estado->etiqueta()}»: solo se activa uno propuesto."]);
                }
                $this->servicio->exigirPartida($presupuesto, $compromiso->partida_presupuesto_id === null ? null : (int) $compromiso->partida_presupuesto_id);
                $this->servicio->exigirDisponible($presupuesto, $autorizada, (string) $compromiso->importe_vigente);

                $afectadas = CompromisoPresupuestario::query()->whereKey($compromiso->id)->where('estado', EstadoCompromiso::Propuesto->value)->toBase()
                    ->update(['estado' => EstadoCompromiso::Activo->value, 'version_autorizada_id' => $autorizada->id, 'activado_at' => now(), 'updated_at' => now()]);
                if ($afectadas !== 1) {
                    throw ValidationException::withMessages(['estado' => 'El compromiso cambió mientras se activaba. Actualiza la página.']);
                }
                $compromiso->refresh();
                $this->servicio->movimiento($actor, $compromiso, TipoMovimientoCompromiso::Activacion, (string) $compromiso->importe_vigente, $autorizada->id,
                    null, $token, $huella, ['estado'], ['estado' => ['antes' => 'propuesto', 'despues' => 'activo'], 'version_numero' => $autorizada->numero]);

                return $compromiso;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Esta operación ya fue enviada. Actualiza la página.']);
        }
    }
}
