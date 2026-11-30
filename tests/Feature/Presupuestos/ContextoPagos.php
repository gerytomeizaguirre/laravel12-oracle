<?php

namespace Tests\Feature\Presupuestos;

use App\Enums\EstadoPago;
use App\Models\ComprobantePago;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\SolicitudPago;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** M10.4: gastos confirmados (flujo M10.3 real) y pagos por las rutas HTTP, con el actor indicado. */
trait ContextoPagos
{
    use ContextoCompromisos;

    protected function gastoConfirmado(string $importe, int $compromisoId, ?User $actor = null): Gasto
    {
        $actor ??= $this->laura;
        $this->actingAs($actor)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), [
            'concepto' => 'Servicio de montaje', 'fecha_incurrido' => Operacion::hoy(), 'importe' => $importe,
            'compromiso_presupuestario_id' => $compromisoId, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $gasto = Gasto::query()->latest('id')->firstOrFail();
        $this->post(route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'factura',
            'archivo' => UploadedFile::fake()->createWithContent('factura.pdf', '%PDF-1.4 factura '.Str::uuid()),
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->sofia)->post(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'version' => $gasto->fresh()->version,
        ])->assertSessionHasNoErrors();
        $this->actingAs($actor);
        $this->flushSession();

        return $gasto->fresh();
    }

    protected function enviarPago(Gasto $gasto, string $importe, array $datos = [], ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->post(route('operaciones.presupuesto.pagos.store', $this->operacion), $datos + [
            'gasto_id' => $gasto->id, 'importe' => $importe, 'fecha_pago' => Operacion::hoy(), 'metodo' => 'transferencia',
            'referencia' => 'TRF-'.Str::upper(Str::random(8)), 'token_envio' => (string) Str::uuid(),
        ]);
    }

    protected function borradorPago(Gasto $gasto, string $importe, array $datos = [], ?User $actor = null): Pago
    {
        $this->enviarPago($gasto, $importe, $datos, $actor)->assertSessionHasNoErrors();
        $this->flushSession();

        return Pago::query()->latest('id')->firstOrFail();
    }

    protected function evidencia(Pago $pago, ?UploadedFile $archivo = null, ?User $actor = null, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->post(route('operaciones.presupuesto.pagos.comprobantes.store', [$this->operacion, $pago]), [
            'token_envio' => $token ?? (string) Str::uuid(), 'tipo' => 'transferencia',
            'archivo' => $archivo ?? UploadedFile::fake()->createWithContent('constancia.pdf', '%PDF-1.4 constancia '.Str::uuid()),
        ]);
    }

    protected function registrarPago(Pago $pago, ?User $actor = null, ?string $token = null): TestResponse
    {
        if (($actor ?? $this->laura)->can('gestionarPresupuesto', $this->operacion) &&
            $pago->fresh()->estado === EstadoPago::Borrador &&
            ! SolicitudPago::query()->where('abierta_pago_id', $pago->id)->where('estado', 'autorizada')->exists()) {
            $this->autorizarBorradorPago($pago);
        }

        return $this->actingAs($actor ?? $this->laura)->post(route('operaciones.presupuesto.pagos.registrar', [$this->operacion, $pago]), [
            'token_envio' => $token ?? (string) Str::uuid(), 'version' => $pago->fresh()->version,
        ]);
    }

    protected function autorizarBorradorPago(Pago $pago): SolicitudPago
    {
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.pagos.solicitar', [$this->operacion, $pago]), [
            'token_envio' => (string) Str::uuid(), 'version' => $pago->fresh()->version,
        ])->assertSessionHasNoErrors();
        $solicitud = SolicitudPago::query()->where('abierta_pago_id', $pago->id)->firstOrFail();
        $this->actingAs($this->sofia)->post(route('operaciones.presupuesto.pagos.autorizar', [$this->operacion, $pago, $solicitud]), [
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $this->flushSession();

        return $solicitud->fresh();
    }

    protected function cancelarPago(Pago $pago, ?User $actor = null, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->post(route('operaciones.presupuesto.pagos.cancelar', [$this->operacion, $pago]), [
            'token_envio' => $token ?? (string) Str::uuid(), 'motivo_cancelacion' => 'Importe preparado por error',
        ]);
    }

    /** Borrador + evidencia + registro como efectuado. */
    protected function pagoRegistrado(Gasto $gasto, string $importe, array $datos = []): Pago
    {
        $pago = $this->borradorPago($gasto, $importe, $datos);
        $this->evidencia($pago)->assertSessionHasNoErrors();
        $this->registrarPago($pago)->assertSessionHasNoErrors();
        $this->flushSession();

        return $pago->fresh();
    }

    protected function ultimoComprobantePago(): ComprobantePago
    {
        return ComprobantePago::query()->latest('id')->firstOrFail();
    }
}
