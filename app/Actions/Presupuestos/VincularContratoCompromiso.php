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
 * M10.2: operación explícita y auditada para vincular un compromiso sin contrato a un contrato M8 de la misma orden.
 * No cambia importes ni el contrato; un compromiso activo exige contrato formalizado o borrador documentado. El valor contractual no se
 * suma aparte: el contrato queda representado por sus compromisos.
 */
class VincularContratoCompromiso
{
    public function __construct(private ServicioCompromisos $servicio, private GastosReales $gastos) {}

    public function ejecutar(User $actor, Operacion $operacion, int $compromisoId, int $contratoId, ?string $token): CompromisoPresupuestario
    {
        try {
            return $this->vincular($actor, $operacion, $compromisoId, $contratoId, $token);
        } catch (UniqueConstraintViolationException) {
            // Mismo criterio que las demás operaciones de compromisos: un envío simultáneo con el mismo token.
            throw ValidationException::withMessages(['token_envio' => 'Esta operación ya fue enviada. Actualiza la página.']);
        }
    }

    private function vincular(User $actor, Operacion $operacion, int $compromisoId, int $contratoId, ?string $token): CompromisoPresupuestario
    {
        return DB::transaction(function () use ($actor, $operacion, $compromisoId, $contratoId, $token) {
            [$operacion, $presupuesto] = $this->servicio->bloquear($actor, $operacion);
            $previo = CompromisoPresupuestario::query()->whereKey($compromisoId)->where('presupuesto_id', $presupuesto->id)->firstOrFail();
            $huella = $this->servicio->huella(TipoMovimientoCompromiso::VinculoContrato, (int) $previo->id, [$contratoId]);
            if ($this->servicio->yaAplicada($token, $huella, (int) $previo->id)) {
                return $previo;
            }
            if ($previo->contrato_id !== null) {
                throw ValidationException::withMessages(['contrato_id' => 'El compromiso ya está vinculado a un contrato.']);
            }
            if (Dinero::esPositivo($this->gastos->totalCompromiso($previo->id, true))) {
                throw ValidationException::withMessages(['contrato_id' => 'El compromiso respalda gastos confirmados y no puede vincularse posteriormente a otro contexto contractual.']);
            }
            if ($previo->estado->terminal()) {
                throw ValidationException::withMessages(['estado' => "El compromiso está «{$previo->estado->etiqueta()}»: no se vincula."]);
            }
            $contrato = $this->servicio->exigirContrato($operacion, $presupuesto, $contratoId, (string) $previo->importe_vigente, (int) $previo->id,
                $previo->estado === EstadoCompromiso::Activo);
            $compromiso = $this->servicio->compromiso($presupuesto, $compromisoId);
            $compromiso->forceFill(['contrato_id' => $contrato->id, 'contrato_version' => $contrato->version])->save();
            $this->servicio->movimiento($actor, $compromiso, TipoMovimientoCompromiso::VinculoContrato, '0.00', $compromiso->version_autorizada_id, null, $token, $huella,
                ['contrato_id'], ['contrato_id' => $contrato->id, 'contrato_version' => $contrato->version]);

            return $compromiso;
        });
    }
}
