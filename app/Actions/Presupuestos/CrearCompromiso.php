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
 * M10.2: registra un compromiso «propuesto» (no consume disponibilidad). Requiere que la orden tenga presupuesto
 * (su moneda es la del compromiso); puede proponerse sin versión aprobada, pero no activarse. Partida y contrato
 * opcionales y validados. El mismo token con el mismo contenido devuelve el ya creado.
 */
class CrearCompromiso
{
    public function __construct(private ServicioCompromisos $servicio) {}

    /** @param  array{concepto: string, referencia?: ?string, importe: mixed, partida_presupuesto_id?: ?int, contrato_id?: ?int, token_envio: string}  $datos */
    public function ejecutar(User $actor, Operacion $operacion, array $datos): CompromisoPresupuestario
    {
        $importe = ServicioCompromisos::importe($datos['importe']);
        $datos['token_envio'] = ServicioCompromisos::token($datos['token_envio']);
        $valores = [
            'concepto' => trim($datos['concepto']),
            'referencia' => ($r = trim((string) ($datos['referencia'] ?? ''))) === '' ? null : $r,
            'partida_presupuesto_id' => ($datos['partida_presupuesto_id'] ?? null) ?: null,
            'contrato_id' => ($datos['contrato_id'] ?? null) ?: null,
        ];
        $huella = hash('sha256', json_encode([(int) $operacion->getKey(), $importe, $valores], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        try {
            return DB::transaction(function () use ($actor, $operacion, $datos, $importe, $valores, $huella) {
                [$operacion, $presupuesto] = $this->servicio->bloquear($actor, $operacion);

                $previo = CompromisoPresupuestario::query()->where('token_envio', $datos['token_envio'])->first();
                if ($previo !== null) {
                    if ((int) $previo->operacion_id !== (int) $operacion->id || (int) $previo->responsable_id !== $actor->id || ! hash_equals($previo->huella_envio, $huella)) {
                        throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue utilizado con otros datos. Actualiza la página.']);
                    }

                    return $previo;
                }

                $partida = $this->servicio->exigirPartida($presupuesto, $valores['partida_presupuesto_id'] === null ? null : (int) $valores['partida_presupuesto_id']);
                $contrato = $valores['contrato_id'] === null ? null
                    : $this->servicio->exigirContrato($operacion, $presupuesto, (int) $valores['contrato_id'], $importe, null, false);

                $compromiso = (new CompromisoPresupuestario)->forceFill([
                    'operacion_id' => $operacion->id, 'presupuesto_id' => $presupuesto->id, 'partida_presupuesto_id' => $partida?->id,
                    'contrato_id' => $contrato?->id, 'contrato_version' => $contrato?->version, 'concepto' => $valores['concepto'],
                    'referencia' => $valores['referencia'], 'moneda_id' => $presupuesto->moneda_id, 'importe_original' => $importe,
                    'importe_vigente' => $importe, 'estado' => EstadoCompromiso::Propuesto, 'responsable_id' => $actor->id,
                    'token_envio' => $datos['token_envio'], 'huella_envio' => $huella,
                ]);
                $compromiso->save();
                $compromiso->forceFill(['codigo' => sprintf('COM-%d-%05d', now(Operacion::ZONA)->year, $compromiso->id)])->save();

                $this->servicio->movimiento($actor, $compromiso, TipoMovimientoCompromiso::Creacion, $importe, null, null, null, null,
                    ['codigo', 'concepto', 'importe_original', 'partida_presupuesto_id', 'contrato_id', 'estado'], [
                        'codigo' => $compromiso->codigo, 'presupuesto_id' => $presupuesto->id, 'partida_presupuesto_id' => $partida?->id,
                        'contrato_id' => $contrato?->id, 'contrato_version' => $contrato?->version, 'estado' => EstadoCompromiso::Propuesto->value,
                    ]);

                return $compromiso;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue enviado. Actualiza la página.']);
        }
    }
}
