<?php

namespace App\Actions\Presupuestos;

use App\Enums\EstadoCompromiso;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\CompromisoPresupuestario;
use App\Models\Operacion;
use App\Models\User;
use App\Queries\Presupuestos\GastosReales;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * M10.2: incrementa (con disponible y saldo contractual suficientes) o reduce un compromiso activo. El importe
 * original no cambia; cada ajuste es un movimiento con su importe resultante. Reducir a cero se hace liberando.
 */
class AjustarCompromiso
{
    public function __construct(private ServicioCompromisos $servicio, private GastosReales $gastos) {}

    public function ejecutar(User $actor, Operacion $operacion, int $compromisoId, TipoMovimientoCompromiso $tipo, mixed $importe, ?string $motivo, ?string $token): CompromisoPresupuestario
    {
        if (! in_array($tipo, [TipoMovimientoCompromiso::Incremento, TipoMovimientoCompromiso::Reduccion], true)) {
            throw ValidationException::withMessages(['tipo' => 'Elige incrementar o reducir.']);
        }
        $importe = ServicioCompromisos::importe($importe);
        $motivo = ServicioCompromisos::motivo($motivo);

        try {
            return DB::transaction(function () use ($actor, $operacion, $compromisoId, $tipo, $importe, $motivo, $token) {
                [$operacion, $presupuesto] = $this->servicio->bloquear($actor, $operacion);
                $previo = CompromisoPresupuestario::query()->whereKey($compromisoId)->where('presupuesto_id', $presupuesto->id)->firstOrFail();
                $huella = $this->servicio->huella($tipo, (int) $previo->id, [$importe, $motivo]);
                if ($this->servicio->yaAplicada($token, $huella, (int) $previo->id)) {
                    return $previo;
                }
                $incremento = $tipo === TipoMovimientoCompromiso::Incremento && $previo->estado === EstadoCompromiso::Activo;
                $autorizada = $incremento ? $this->servicio->exigirVersionAutorizada($presupuesto) : null;
                if ($incremento && $previo->contrato_id !== null) {
                    $this->servicio->exigirContrato($operacion, $presupuesto, (int) $previo->contrato_id,
                        Dinero::sumar([$previo->importe_vigente, $importe]), (int) $previo->id, true);
                }
                $compromiso = $this->servicio->compromiso($presupuesto, $compromisoId);
                if ($compromiso->estado !== EstadoCompromiso::Activo) {
                    throw ValidationException::withMessages(['estado' => "El compromiso {$compromiso->codigo} está «{$compromiso->estado->etiqueta()}»: solo se ajusta uno activo."]);
                }
                if ($tipo === TipoMovimientoCompromiso::Reduccion && $compromiso->contrato_id !== null) {
                    throw ValidationException::withMessages(['importe' => 'Un compromiso contractual activo no puede reducirse solo con un motivo. Falta una decisión institucional verificable sobre la obligación y su importe.']);
                }
                $antes = (string) Dinero::normalizar($compromiso->importe_vigente);
                if ($tipo === TipoMovimientoCompromiso::Reduccion) {
                    if (! Dinero::mayorQue($antes, $importe)) {
                        throw ValidationException::withMessages(['importe' => 'La reducción debe ser menor que el importe vigente ('.Dinero::formatear($antes).'). Para liberar todo el saldo usa «Liberar».']);
                    }
                    $despues = Dinero::restar($antes, $importe);
                    if (Dinero::mayorQue($this->gastos->totalCompromiso($compromiso->id, true), $despues)) {
                        throw ValidationException::withMessages(['importe' => 'La reducción dejaría gastos confirmados sin respaldo suficiente.']);
                    }
                } else {
                    $this->servicio->exigirDisponible($presupuesto, $autorizada, $importe);
                    $despues = Dinero::sumar([$antes, $importe]);
                    if (Dinero::excedeMaximo($despues)) {
                        throw ValidationException::withMessages(['importe' => 'El compromiso superaría el máximo admitido.']);
                    }
                }

                $cambios = ['importe_vigente' => $despues, 'updated_at' => now()];
                if ($autorizada !== null) {
                    $cambios['version_autorizada_id'] = $autorizada->id;
                }
                $afectadas = CompromisoPresupuestario::query()->whereKey($compromiso->id)->where('estado', EstadoCompromiso::Activo->value)
                    ->toBase()->update($cambios);
                if ($afectadas !== 1) {
                    throw ValidationException::withMessages(['estado' => 'El compromiso cambió mientras se ajustaba. Actualiza la página.']);
                }
                $compromiso->refresh();
                $this->servicio->movimiento($actor, $compromiso, $tipo, $importe, $autorizada?->id ?? $compromiso->version_autorizada_id, $motivo, $token, $huella,
                    ['importe_vigente', 'motivo'], ['importe_anterior' => $antes]);

                return $compromiso;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Esta operación ya fue enviada. Actualiza la página.']);
        }
    }
}
