<?php

namespace App\Actions\Presupuestos;

use App\Enums\EstadoCompromiso;
use App\Enums\EstadoGasto;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\ComprobanteGasto;
use App\Models\CompromisoPresupuestario;
use App\Models\Gasto;
use App\Models\Presupuesto;
use App\Models\SolicitudAnulacionGasto;
use App\Models\User;
use App\Queries\Presupuestos\GastosReales;
use App\Support\Presupuestos\Dinero;
use Illuminate\Validation\ValidationException;

/**
 * M10.2: libera (obligación concluida; solo desde activo) o cancela (obligación anulada; desde propuesto o activo)
 * un compromiso, con actor, fecha y motivo. Conserva identidad, importe original e historial; el saldo vigente
 * vuelve a estar disponible. Sin gastos registrados (M10.3), todo el saldo es liberable; en M10.3 solo lo no gastado.
 * Cancelar no altera el contrato M8: su validez solo cambia con una transición contractual real.
 *
 * D-14: no hay entrada directa. La liberación o cancelación la autoriza un aprobador independiente
 * (GestionCierreCompromiso); la única excepción es la cancelación derivada de los compromisos propuestos al cancelar la
 * orden (CompromisosDeOperacion), que no reservan disponibilidad.
 *
 * B-07 (solo sin contrato): D-09 declara el cumplimiento (activo → cumplido) cuando lo ejecutado está acreditado por
 * gastos confirmados con comprobante; en el mismo acto se reduce el saldo no ejecutado, de modo que el vigente del
 * cumplido es lo ejecutado. D-16: un cumplido sin gasto confirmado (sus gastos se anularon) puede liberarse por completo
 * (cumplido → liberado), conservando los datos de la declaración. Nada de esto ocurre automáticamente.
 */
class CerrarCompromiso
{
    public function __construct(private ServicioCompromisos $servicio, private GastosReales $gastos) {}

    /**
     * D-09: reglas del cumplimiento (al solicitar y al autorizar, con el compromiso bloqueado). Devuelve el importe no
     * ejecutado que se liberará en el mismo acto (cero si lo ejecutado iguala lo vigente).
     */
    public function exigirCumplible(CompromisoPresupuestario $compromiso): string
    {
        if ($compromiso->estado !== EstadoCompromiso::Activo) {
            throw ValidationException::withMessages(['estado' => "El compromiso {$compromiso->codigo} está «{$compromiso->estado->etiqueta()}»: solo se declara cumplido uno activo."]);
        }
        if ($compromiso->contrato_id !== null) {
            throw ValidationException::withMessages(['estado' => 'El cumplimiento de un compromiso contractual no está habilitado: depende de la recepción y del cierre contractual.']);
        }
        if (Dinero::esPositivo($this->gastos->borradoresCompromiso($compromiso->id, true))) {
            throw ValidationException::withMessages(['estado' => 'El compromiso tiene gastos en borrador: confírmalos o cancélalos antes de declarar el cumplimiento.']);
        }
        $gastos = Gasto::query()->where('compromiso_presupuestario_id', $compromiso->id)->where('estado', EstadoGasto::Confirmado->value)
            ->orderBy('id')->lockForUpdate()->get(['id', 'importe']);
        if ($gastos->isEmpty()) {
            throw ValidationException::withMessages(['estado' => 'Sin gastos confirmados no hay ejecución que acreditar: si la obligación no se ejecutó, solicita liberarlo o cancelarlo.']);
        }
        if (SolicitudAnulacionGasto::query()->whereIn('abierta_gasto_id', $gastos->modelKeys())->exists()) {
            throw ValidationException::withMessages(['estado' => 'Un gasto del compromiso tiene una anulación pendiente: resuélvela antes de declarar el cumplimiento.']);
        }
        if (ComprobanteGasto::query()->whereIn('gasto_id', $gastos->modelKeys())->distinct()->count('gasto_id') !== $gastos->count()) {
            throw ValidationException::withMessages(['estado' => 'Cada gasto que acredita el cumplimiento debe conservar su comprobante.']);
        }

        return Dinero::restar($compromiso->importe_vigente, Dinero::sumar($gastos->pluck('importe')));
    }

    /**
     * D-09: aplica un cumplimiento ya autorizado (orden, presupuesto y compromiso bloqueados por GestionCierreCompromiso).
     * Si queda saldo no ejecutado, primero una reducción (sin token propio: la identifica la decisión) y luego el cumplimiento.
     */
    public function cumplir(User $actor, Presupuesto $presupuesto, int $compromisoId, string $liberado, string $motivo, string $token): CompromisoPresupuestario
    {
        $compromiso = $this->servicio->compromiso($presupuesto, $compromisoId);
        $huella = $this->servicio->huella(TipoMovimientoCompromiso::Cumplimiento, (int) $compromiso->id, [$liberado, $motivo]);
        if ($this->servicio->yaAplicada($token, $huella, (int) $compromiso->id)) {
            return $compromiso;
        }
        if (! Dinero::iguales($this->exigirCumplible($compromiso), $liberado)) {
            throw ValidationException::withMessages(['estado' => 'Los gastos del compromiso cambiaron desde la solicitud: el importe a liberar ya no coincide. Solicita de nuevo.']);
        }
        $antes = (string) Dinero::normalizar($compromiso->importe_vigente);
        $ejecutado = Dinero::restar($antes, $liberado);
        if (Dinero::esPositivo($liberado)) {
            $afectadas = CompromisoPresupuestario::query()->whereKey($compromiso->id)->where('estado', EstadoCompromiso::Activo->value)
                ->toBase()->update(['importe_vigente' => $ejecutado, 'updated_at' => now()]);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['estado' => 'El compromiso cambió mientras se procesaba. Actualiza la página.']);
            }
            $compromiso->refresh();
            $this->servicio->movimiento($actor, $compromiso, TipoMovimientoCompromiso::Reduccion, $liberado, $compromiso->version_autorizada_id,
                $motivo, null, null, ['importe_vigente', 'motivo'], ['importe_anterior' => $antes, 'por_cumplimiento' => true]);
        }
        $afectadas = CompromisoPresupuestario::query()->whereKey($compromiso->id)->where('estado', EstadoCompromiso::Activo->value)->toBase()->update([
            'estado' => EstadoCompromiso::Cumplido->value, 'cerrado_at' => now(), 'cerrado_por_id' => $actor->id, 'motivo_cierre' => $motivo, 'updated_at' => now(),
        ]);
        if ($afectadas !== 1) {
            throw ValidationException::withMessages(['estado' => 'El compromiso cambió mientras se procesaba. Actualiza la página.']);
        }
        $compromiso->refresh();
        $this->servicio->movimiento($actor, $compromiso, TipoMovimientoCompromiso::Cumplimiento, $ejecutado, $compromiso->version_autorizada_id, $motivo,
            $token, $huella, ['estado', 'motivo'], ['estado' => ['antes' => EstadoCompromiso::Activo->value, 'despues' => EstadoCompromiso::Cumplido->value],
                'importe_liberado' => $liberado]);

        return $compromiso;
    }

    /** Reglas comunes para solicitar y para ejecutar (con el compromiso bloqueado). */
    public function exigirCerrable(CompromisoPresupuestario $compromiso, TipoMovimientoCompromiso $tipo): void
    {
        if (! in_array($tipo, [TipoMovimientoCompromiso::Liberacion, TipoMovimientoCompromiso::Cancelacion], true)) {
            throw ValidationException::withMessages(['tipo' => 'Elige liberar o cancelar.']);
        }
        $permitidos = $tipo === TipoMovimientoCompromiso::Liberacion
            ? [EstadoCompromiso::Activo, EstadoCompromiso::Cumplido] : [EstadoCompromiso::Propuesto, EstadoCompromiso::Activo];
        if (! in_array($compromiso->estado, $permitidos, true)) {
            throw ValidationException::withMessages(['estado' => "El compromiso {$compromiso->codigo} está «{$compromiso->estado->etiqueta()}»: no admite esta operación."]);
        }
        if ($compromiso->estado === EstadoCompromiso::Cumplido) {
            // D-16: solo sin ejecución restante; con gasto confirmado se libera parte del remanente (liberación complementaria).
            if ($compromiso->contrato_id !== null || Dinero::esPositivo($this->gastos->totalCompromiso($compromiso->id, true))
                || Dinero::esPositivo($this->gastos->borradoresCompromiso($compromiso->id, true))) {
                throw ValidationException::withMessages(['estado' => 'El compromiso cumplido conserva gasto confirmado o en borrador: libera solo su remanente con una liberación parcial.']);
            }

            return;
        }
        if ($compromiso->estado === EstadoCompromiso::Activo && $compromiso->contrato_id !== null) {
            throw ValidationException::withMessages(['estado' => 'El compromiso contractual activo no puede liberarse ni cancelarse solo con un motivo. Falta una decisión institucional verificable sobre la obligación y su importe.']);
        }
        if ($compromiso->estado === EstadoCompromiso::Activo && Dinero::esPositivo($this->gastos->totalCompromiso($compromiso->id, true))) {
            throw ValidationException::withMessages(['estado' => 'El compromiso respalda gastos confirmados. La obligación debe resolverse antes de liberarlo o cancelarlo.']);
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
        $this->exigirCerrable($compromiso, $tipo);
        $antes = $compromiso->estado;
        $saldo = (string) Dinero::normalizar($compromiso->importe_vigente);
        $destino = $tipo === TipoMovimientoCompromiso::Liberacion ? EstadoCompromiso::Liberado : EstadoCompromiso::Cancelado;
        // D-16: la liberación de un cumplido conserva la fecha, el actor y el motivo de la declaración de cumplimiento.
        $cierre = $antes === EstadoCompromiso::Cumplido ? [] : ['cerrado_at' => now(), 'cerrado_por_id' => $actor->id, 'motivo_cierre' => $motivo];
        $afectadas = CompromisoPresupuestario::query()->whereKey($compromiso->id)->where('estado', $antes->value)->toBase()->update([
            'estado' => $destino->value, 'importe_vigente' => '0.00', 'updated_at' => now(),
        ] + $cierre);
        if ($afectadas !== 1) {
            throw ValidationException::withMessages(['estado' => 'El compromiso cambió mientras se procesaba. Actualiza la página.']);
        }
        $compromiso->refresh();
        $this->servicio->movimiento($actor, $compromiso, $tipo, $saldo, $compromiso->version_autorizada_id, $motivo, $token, $huella,
            ['estado', 'motivo'], ['estado' => ['antes' => $antes->value, 'despues' => $destino->value], 'importe_liberado' => $antes === EstadoCompromiso::Propuesto ? '0.00' : $saldo]);

        return $compromiso;
    }
}
