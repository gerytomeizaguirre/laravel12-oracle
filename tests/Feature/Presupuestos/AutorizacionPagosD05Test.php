<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\TramitarSolicitudPago;
use App\Enums\EstadoPago;
use App\Models\MovimientoPago;
use App\Models\Operacion;
use App\Models\SolicitudPago;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AutorizacionPagosD05Test extends TestCase
{
    use ContextoPagos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
    }

    public function test_un_pago_exige_solicitud_autorizacion_independiente_y_evidencia(): void
    {
        $this->autorizado('1000');
        $gasto = $this->gastoConfirmado('500', $this->compromisoActivo('500')->id);
        $pago = $this->borradorPago($gasto, '200');
        $ruta = route('operaciones.presupuesto.pagos.registrar', [$this->operacion, $pago]);
        $this->actingAs($this->laura)->post($ruta, [
            'version' => $pago->version, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrors('solicitud');
        $this->assertSame(0, MovimientoPago::query()->count());

        $solicitud = $this->autorizarBorradorPago($pago);
        $this->assertSame('autorizada', $solicitud->estado);
        $this->assertSame($this->laura->id, $solicitud->solicitado_por_id);
        $this->assertSame($this->sofia->id, $solicitud->autorizado_por_id);
        $this->actingAs($this->laura)->post($ruta, [
            'version' => $pago->version, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrors('comprobante');
        $this->evidencia($pago)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post($ruta, [
            'version' => $pago->version, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $this->assertSame(EstadoPago::Registrado, $pago->fresh()->estado);
        $this->assertSame(1, MovimientoPago::query()->where('tipo', 'registro')->count());
    }

    public function test_un_pago_modificado_invalida_la_autorizacion_anterior(): void
    {
        $this->autorizado('1000');
        $gasto = $this->gastoConfirmado('500', $this->compromisoActivo('500')->id);
        $pago = $this->borradorPago($gasto, '200');
        $solicitud = $this->autorizarBorradorPago($pago);
        $this->actingAs($this->laura)->put(route('operaciones.presupuesto.pagos.update', [$this->operacion, $pago]), [
            'gasto_id' => $gasto->id, 'importe' => '180', 'fecha_pago' => Operacion::hoy(),
            'metodo' => 'transferencia', 'referencia' => 'TRF-CAMBIO-1', 'version' => $pago->version,
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $this->assertSame('desactualizada', $solicitud->fresh()->estado);
        $this->assertNull($solicitud->fresh()->abierta_pago_id);
        $this->evidencia($pago)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.pagos.registrar', [$this->operacion, $pago]), [
            'version' => $pago->fresh()->version, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrors('solicitud');
        $this->assertSame(EstadoPago::Borrador, $pago->fresh()->estado);
    }

    public function test_una_persona_no_autoriza_su_solicitud_y_el_administrador_no_sustituye_al_aprobador(): void
    {
        $this->autorizado('1000');
        $gasto = $this->gastoConfirmado('500', $this->compromisoActivo('500')->id);
        $pago = $this->borradorPago($gasto, '200');
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.pagos.solicitar', [$this->operacion, $pago]), [
            'version' => $pago->version, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $solicitud = SolicitudPago::query()->firstOrFail();
        $ruta = route('operaciones.presupuesto.pagos.autorizar', [$this->operacion, $pago, $solicitud]);
        $this->actingAs($this->laura)->post($ruta, ['token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->admin)->post($ruta, ['token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->assertSame('solicitada', $solicitud->fresh()->estado);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'pago.autorizado')->count());
    }

    public function test_reenvio_de_solicitud_y_decision_no_duplica_eventos(): void
    {
        $this->autorizado('1000');
        $gasto = $this->gastoConfirmado('500', $this->compromisoActivo('500')->id);
        $pago = $this->borradorPago($gasto, '200');
        $tramitar = app(TramitarSolicitudPago::class);
        $token = (string) Str::uuid();
        $primera = $tramitar->solicitar($this->laura, $this->operacion, $pago->id, $pago->version, $token);
        $this->assertSame($primera->id, $tramitar->solicitar($this->laura, $this->operacion, $pago->id, $pago->version, strtoupper($token))->id);
        $decision = (string) Str::uuid();
        $tramitar->autorizar($this->sofia, $this->operacion, $pago->id, $primera->id, $decision);
        $tramitar->autorizar($this->sofia, $this->operacion, $pago->id, $primera->id, strtoupper($decision));
        $this->assertSame(1, SolicitudPago::query()->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'pago.autorizacion_solicitada')->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'pago.autorizado')->count());
    }
}
