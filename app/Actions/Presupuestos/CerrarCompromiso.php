<?php

namespace App\Actions\Presupuestos;

use App\Enums\EstadoCompromiso;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\CompromisoPresupuestario;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Models\User;
use App\Queries\Presupuestos\GastosReales;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * M10.2: libera (obligación concluida; solo desde activo) o cancela (obligación anulada; desde propuesto o activo)
 * un compromiso, con actor, fecha y motivo. Conserva identidad, importe original e historial; el saldo vigente
 * vuelve a estar disponible. Sin gastos registrados (M10.3), todo el saldo es liberable; en M10.3 solo lo no gastado.
 * Cancelar no altera el contrato M8: su validez solo cambia con una transición contractual real.
 */
class CerrarCompromiso
{
    public function __construct(private ServicioCompromisos $servicio, private GastosReales $gastos) {}

    public function ejecutar(User $actor, Operacion $operacion, int $compromisoId, TipoMovimientoCompromiso $tipo, ?string $motivo, ?string $token): CompromisoPresupuestario
    {
        if (! in_array($tipo, [TipoMovimientoCompromiso::Liberacion, TipoMovimientoCompromiso::Cancelacion], true)) {
            throw ValidationException::withMessages(['tipo' => 'Elige liberar o cancelar.']);
        }
        $motivo = ServicioCompromisos::motivo($motivo);

        try {
            return DB::transaction(function () use ($actor, $operacion, $compromisoId, $tipo, $motivo, $token) {
                [, $presupuesto] = $this->servicio->bloquear($actor, $operacion);

                return $this->cerrar($actor, $presupuesto, $compromisoId, $tipo, $motivo, $token);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Esta operación ya fue enviada. Actualiza la página.']);
        }
    }

    /** Requiere la orden y el presupuesto ya bloqueados (también lo usa la cancelación de la orden). */
    public function cerrar(User $actor, Presupuesto $presupuesto, int $compromisoId, TipoMovimientoCompromiso $tipo, string $motivo, ?string $token): CompromisoPresupuestario
    {
        $compromiso = $this->servicio->compromiso($presupuesto, $compromisoId);
        $huella = $this->servicio->huella($tipo, (int) $compromiso->id, [$motivo]);
        if ($this->servicio->yaAplicada($token, $huella, (int) $compromiso->id)) {
            return $compromiso;
        }
        $permitidos = $tipo === TipoMovimientoCompromiso::Liberacion ? [EstadoCompromiso::Activo] : [EstadoCompromiso::Propuesto, EstadoCompromiso::Activo];
        if (! in_array($compromiso->estado, $permitidos, true)) {
            throw ValidationException::withMessages(['estado' => "El compromiso {$compromiso->codigo} está «{$compromiso->estado->etiqueta()}»: no admite esta operación."]);
        }
        if ($compromiso->estado === EstadoCompromiso::Activo && $compromiso->contrato_id !== null) {
            throw ValidationException::withMessages(['estado' => 'El compromiso contractual activo no puede liberarse ni cancelarse solo con un motivo. Falta una decisión institucional verificable sobre la obligación y su importe.']);
        }
        if ($compromiso->estado === EstadoCompromiso::Activo && Dinero::esPositivo($this->gastos->totalCompromiso($compromiso->id, true))) {
            throw ValidationException::withMessages(['estado' => 'El compromiso respalda gastos confirmados. La obligación debe resolverse antes de liberarlo o cancelarlo.']);
        }
        $antes = $compromiso->estado;
        $saldo = (string) Dinero::normalizar($compromiso->importe_vigente);
        $destino = $tipo === TipoMovimientoCompromiso::Liberacion ? EstadoCompromiso::Liberado : EstadoCompromiso::Cancelado;
        $afectadas = CompromisoPresupuestario::query()->whereKey($compromiso->id)->where('estado', $antes->value)->toBase()->update([
            'estado' => $destino->value, 'importe_vigente' => '0.00', 'cerrado_at' => now(), 'cerrado_por_id' => $actor->id,
            'motivo_cierre' => $motivo, 'updated_at' => now(),
        ]);
        if ($afectadas !== 1) {
            throw ValidationException::withMessages(['estado' => 'El compromiso cambió mientras se procesaba. Actualiza la página.']);
        }
        $compromiso->refresh();
        $this->servicio->movimiento($actor, $compromiso, $tipo, $saldo, $compromiso->version_autorizada_id, $motivo, $token, $huella,
            ['estado', 'motivo'], ['estado' => ['antes' => $antes->value, 'despues' => $destino->value], 'importe_liberado' => $antes === EstadoCompromiso::Activo ? $saldo : '0.00']);

        return $compromiso;
    }
}
