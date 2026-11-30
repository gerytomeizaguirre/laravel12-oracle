<?php

namespace Tests\Feature\Presupuestos;

use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Enums\EstadoGasto;
use App\Enums\EstadoPago;
use App\Enums\EstadoRequisito;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\Pago;
use App\Queries\Presupuestos\ControlFinancieroCierre;
use App\Queries\Presupuestos\GastosReales;
use App\Queries\Presupuestos\PagosRealizados;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** M10.4 (RF-083, RF-068, UX-47): pagos parciales y totales sobre gastos confirmados. */
class PagosM104Test extends TestCase
{
    use ContextoPagos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        Storage::fake('public');
    }

    private function pagos(): PagosRealizados
    {
        return app(PagosRealizados::class);
    }

    public function test_ejemplo_obligatorio_autorizado_20000_compromiso_15000_gasto_8000_pagos_3000_y_2000(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '15000.00');
        $proveedor = $contrato->proveedores()->firstOrFail();
        $this->autorizado('20000');
        $compromiso = $this->compromisoActivo('15000', ['contrato_id' => $contrato->id]);
        $g1 = $this->gastoConfirmado('8000', $compromiso->id);
        $p1 = $this->pagoRegistrado($g1, '3000', ['proveedor_id' => $proveedor->id]);
        $p2 = $this->pagoRegistrado($g1, '2000', ['proveedor_id' => $proveedor->id]);

        $this->assertSame([EstadoPago::Registrado, EstadoPago::Registrado], [$p1->estado, $p2->estado]);
        $this->assertSame('5000.00', $this->pagos()->pagadoGasto($g1->id));
        $this->assertSame('3000.00', $this->pagos()->pendienteGasto($g1->fresh()));
        $this->assertSame('8000.00', app(GastosReales::class)->totalOrden($this->operacion->id));
        $this->assertMontos('15000', '5000');
        $this->assertSame('15000.00', $compromiso->fresh()->importe_vigente);
        $this->assertSame('15000.00', $contrato->fresh()->valor);
        $this->assertSame(1, Gasto::query()->count());
        $this->assertSame(EstadoGasto::Confirmado, $g1->fresh()->estado);
        $this->assertSame([$contrato->id, $compromiso->id, $proveedor->id, $this->moneda->id],
            [$p1->contrato_id, $p1->compromiso_presupuestario_id, $p1->proveedor_id, $p1->moneda_id]);
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSeeInOrder(['Comprometido activo', 'XTS 15,000.00', 'Disponible para nuevos compromisos', 'XTS 5,000.00',
                'Gasto real confirmado', 'XTS 8,000.00', 'Pagado', 'XTS 5,000.00', 'Pendiente de pago', 'XTS 3,000.00']);
    }

    public function test_pagos_parciales_hasta_cubrir_el_gasto_y_rechazo_del_sobrepago(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('8000');
        $gasto = $this->gastoConfirmado('8000', $compromiso->id);
        $this->pagoRegistrado($gasto, '3000');
        $this->assertSame('5000.00', $this->pagos()->pendienteGasto($gasto->fresh()));
        $this->pagoRegistrado($gasto, '2000');
        $this->assertSame('3000.00', $this->pagos()->pendienteGasto($gasto->fresh()));
        $this->pagoRegistrado($gasto, '3000');
        $this->assertSame('0.00', $this->pagos()->pendienteGasto($gasto->fresh()));
        $this->assertTrue($this->pagos()->saldosOrden($this->operacion->id)->sole()['cubierto']);

        $this->enviarPago($gasto, '1000')->assertSessionHasErrors('importe');
        $this->enviarPago($gasto, '0.01')->assertSessionHasErrors('importe');
        $this->assertSame(3, Pago::query()->count());
        $this->assertSame('8000.00', $this->pagos()->totalOrden($this->operacion->id));
        // Cubrir el gasto no cierra la orden ni habilita el cierre financiero.
        $this->assertSame('planificada', $this->operacion->fresh()->estado->value);
        $this->assertInstanceOf(ControlFinancieroCierre::class, app(ControlFinancieroOrden::class));
        $this->assertSame(EstadoRequisito::Pendiente, app(ControlFinancieroOrden::class)->requisito($this->operacion->fresh())->estado);
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.show', [$this->operacion, $gasto]))->assertOk()
            ->assertSee('Gasto completamente pagado. La orden no se cierra por ello.');
    }

    public function test_borrador_no_cuenta_y_el_registro_revalida_el_saldo(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $a = $this->borradorPago($gasto, '700');
        $b = $this->borradorPago($gasto, '700');
        $this->assertSame('0.00', $this->pagos()->pagadoGasto($gasto->id));
        $this->assertSame('1000.00', $this->pagos()->pendienteGasto($gasto));
        $this->evidencia($a)->assertSessionHasNoErrors();
        $this->evidencia($b)->assertSessionHasNoErrors();
        $this->registrarPago($a)->assertSessionHasNoErrors();
        // Dos borradores de 700 sobre 1000: el segundo registro ve el saldo real (300) y se rechaza.
        $this->registrarPago($b)->assertSessionHasErrors('importe');
        $this->assertSame(EstadoPago::Borrador, $b->fresh()->estado);
        $this->assertSame('700.00', $this->pagos()->pagadoGasto($gasto->id));
    }

    public function test_solo_se_paga_un_gasto_confirmado_de_la_misma_orden(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('5000');
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), [
            'concepto' => 'Pendiente de confirmar', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '500',
            'compromiso_presupuestario_id' => $compromiso->id, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $borrador = Gasto::query()->latest('id')->firstOrFail();
        $this->enviarPago($borrador, '100')->assertSessionHasErrors('gasto_id');

        $anulado = $this->gastoConfirmado('400', $compromiso->id);
        $this->anularGasto($anulado, 'Factura duplicada del proveedor')->assertSessionHasNoErrors();
        $this->enviarPago($anulado, '100')->assertSessionHasErrors('gasto_id');

        // ID de gasto inexistente o ajeno al presupuesto de la orden: no se resuelve.
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.pagos.store', $this->operacion), [
            'gasto_id' => 999999, 'importe' => '100', 'fecha_pago' => Operacion::hoy(), 'metodo' => 'efectivo', 'token_envio' => (string) Str::uuid(),
        ])->assertNotFound();
        $this->assertSame(0, Pago::query()->count());
    }

    public function test_fecha_futura_anterior_al_costo_o_invalida_se_rechaza(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        // Anterior a la fecha del costo: sería un anticipo, no habilitado.
        $this->enviarPago($gasto, '100', ['fecha_pago' => Carbon::parse(Operacion::hoy())->subDay()->toDateString()])->assertSessionHasErrors('fecha_pago');
        $this->enviarPago($gasto, '100', ['fecha_pago' => '2026-02-30'])->assertSessionHasErrors('fecha_pago');
        $futuro = $this->borradorPago($gasto, '100', ['fecha_pago' => Carbon::parse(Operacion::hoy())->addDays(3)->toDateString()]);
        $this->evidencia($futuro)->assertSessionHasNoErrors();
        $this->registrarPago($futuro)->assertSessionHasErrors('fecha_pago');
        $this->assertSame(EstadoPago::Borrador, $futuro->fresh()->estado);
    }

    public function test_importe_debe_ser_positivo_exacto_y_sin_float(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        foreach (['0', '-5', '1e3', '10.001', 'abc', '1,000.00', ''] as $malo) {
            $this->enviarPago($gasto, $malo)->assertSessionHasErrors('importe');
        }
        $this->pagoRegistrado($gasto, '0.10');
        $this->pagoRegistrado($gasto, '0.20');
        $this->assertSame('0.30', $this->pagos()->pagadoGasto($gasto->id));
        $this->assertSame('999.70', $this->pagos()->pendienteGasto($gasto->fresh()));
    }

    public function test_registro_exige_evidencia_y_referencia_para_transferencia_o_cheque(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $pago = $this->borradorPago($gasto, '100', ['referencia' => '']);
        $this->registrarPago($pago)->assertSessionHasErrors('comprobante');
        $this->evidencia($pago)->assertSessionHasNoErrors();
        $this->registrarPago($pago)->assertSessionHasErrors('referencia');
        $efectivo = $this->borradorPago($gasto, '100', ['metodo' => 'efectivo', 'referencia' => '']);
        $this->evidencia($efectivo)->assertSessionHasNoErrors();
        $this->registrarPago($efectivo)->assertSessionHasNoErrors();
        $this->assertSame(EstadoPago::Registrado, $efectivo->fresh()->estado);
        $this->enviarPago($gasto, '10', ['metodo' => 'bitcoin'])->assertSessionHasErrors('metodo');
        $this->enviarPago($gasto, '10', ['referencia' => '<script>x</script>'])->assertSessionHasErrors('referencia');
    }

    public function test_la_factura_del_gasto_no_acredita_el_pago(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $factura = $gasto->comprobantes()->sole();
        $contenido = Storage::disk('privado')->get($factura->ruta);
        $pago = $this->borradorPago($gasto, '100');
        $this->evidencia($pago, UploadedFile::fake()->createWithContent('factura.pdf', $contenido))->assertSessionHasErrors('archivo');
        $this->registrarPago($pago)->assertSessionHasErrors('comprobante');
    }

    public function test_referencia_duplicada_en_el_mismo_contexto_se_rechaza_y_en_otro_se_admite(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('5000');
        $g1 = $this->gastoConfirmado('1000', $compromiso->id);
        $g2 = $this->gastoConfirmado('1000', $compromiso->id);
        $this->pagoRegistrado($g1, '100', ['referencia' => 'TRF-0001']);
        $repetido = $this->borradorPago($g2, '100', ['referencia' => 'trf 0001']);
        $this->evidencia($repetido)->assertSessionHasNoErrors();
        $this->registrarPago($repetido)->assertSessionHasErrors('referencia');
        // Misma referencia con otro método: contexto distinto.
        $cheque = $this->pagoRegistrado($g2, '100', ['metodo' => 'cheque', 'referencia' => 'TRF-0001']);
        $this->assertSame(EstadoPago::Registrado, $cheque->estado);
    }

    public function test_cancelar_borrador_conserva_historial_y_registrado_no_se_revierte(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $borrador = $this->borradorPago($gasto, '300');
        $this->cancelarPago($borrador)->assertSessionHasNoErrors();
        $this->assertSame(EstadoPago::Cancelado, $borrador->fresh()->estado);
        $this->assertSame('Importe preparado por error', $borrador->fresh()->motivo_cancelacion);
        $this->registrarPago($borrador)->assertSessionHasErrors('version');

        $registrado = $this->pagoRegistrado($gasto, '400');
        $this->cancelarPago($registrado)->assertSessionHasErrors('estado');
        $this->assertSame(EstadoPago::Registrado, $registrado->fresh()->estado);
        $this->assertSame('400.00', $this->pagos()->pagadoGasto($gasto->id));
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.pagos.show', [$this->operacion, $registrado]))->assertOk()
            ->assertSee('se anula con evidencia y autorización independiente')->assertDontSee('Registrar pago efectuado');
    }

    public function test_borrador_se_edita_con_version_y_registrado_es_inmutable(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('2000')->id);
        $pago = $this->borradorPago($gasto, '300');
        $datos = ['gasto_id' => $gasto->id, 'importe' => '350', 'fecha_pago' => Operacion::hoy(), 'metodo' => 'cheque',
            'referencia' => 'CHQ-7788', 'version' => 1, 'token_envio' => (string) Str::uuid()];
        $this->actingAs($this->laura)->put(route('operaciones.presupuesto.pagos.update', [$this->operacion, $pago]), $datos)->assertSessionHasNoErrors();
        $this->assertSame(['350.00', 2, 'cheque'], [$pago->fresh()->importe, $pago->fresh()->version, $pago->fresh()->metodo->value]);
        $this->put(route('operaciones.presupuesto.pagos.update', [$this->operacion, $pago]), ['token_envio' => (string) Str::uuid()] + $datos)
            ->assertSessionHasErrors('version');
        $this->put(route('operaciones.presupuesto.pagos.update', [$this->operacion, $pago]), ['gasto_id' => $this->gastoConfirmado('200', $gasto->compromiso_presupuestario_id)->id,
            'version' => 2, 'token_envio' => (string) Str::uuid()] + $datos)->assertSessionHasErrors('gasto_id');
        $this->evidencia($pago)->assertSessionHasNoErrors();
        $this->registrarPago($pago)->assertSessionHasNoErrors();
        $this->put(route('operaciones.presupuesto.pagos.update', [$this->operacion, $pago]), ['version' => 3, 'token_envio' => (string) Str::uuid()] + $datos)
            ->assertSessionHasErrors('version');
        $this->evidencia($pago)->assertSessionHasErrors('archivo');
        $this->assertSame('350.00', $pago->fresh()->importe);
    }

    public function test_estado_moneda_y_contexto_no_se_aceptan_del_formulario(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $pago = $this->borradorPago($gasto, '100', ['estado' => 'registrado', 'moneda_id' => 999, 'operacion_id' => 999,
            'contrato_id' => 999, 'compromiso_presupuestario_id' => 999, 'registrado_por_id' => $this->admin->id, 'creado_por_id' => $this->admin->id]);
        $this->assertSame(EstadoPago::Borrador, $pago->estado);
        $this->assertSame([$this->moneda->id, $this->operacion->id, null, $gasto->compromiso_presupuestario_id, $this->laura->id, null],
            [$pago->moneda_id, $pago->operacion_id, $pago->contrato_id, $pago->compromiso_presupuestario_id, $pago->creado_por_id, $pago->registrado_por_id]);
        $this->assertSame('0.00', $this->pagos()->pagadoGasto($gasto->id));
    }

    public function test_idempotencia_de_alta_registro_y_cancelacion(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $token = (string) Str::uuid();
        $datos = ['token_envio' => $token, 'referencia' => 'TRF-5555'];
        $this->enviarPago($gasto, '200', $datos)->assertSessionHasNoErrors();
        $this->enviarPago($gasto, '200', $datos)->assertSessionHasNoErrors();
        $this->assertSame(1, Pago::query()->count());
        $this->enviarPago($gasto, '250', $datos)->assertSessionHasErrors('token_envio');
        $this->enviarPago($gasto, '200', $datos, $this->sofia)->assertSessionHasErrors('token_envio');
        $pago = Pago::query()->sole();

        $this->evidencia($pago)->assertSessionHasNoErrors();
        $registro = (string) Str::uuid();
        $this->registrarPago($pago, null, $registro)->assertSessionHasNoErrors();
        $this->registrarPago($pago, null, $registro)->assertSessionHasNoErrors();
        $this->registrarPago($pago, null, (string) Str::uuid())->assertSessionHasErrors('token_envio');
        $this->registrarPago($pago, $this->sofia, $registro)->assertSessionHasErrors('token_envio');
        $this->assertSame(1, $pago->movimientos()->count());
        $this->assertSame('200.00', $this->pagos()->pagadoGasto($gasto->id));

        $otro = $this->borradorPago($gasto, '100');
        $this->cancelarPago($otro, null, $registro)->assertSessionHasErrors('token_envio');
        $cancelacion = (string) Str::uuid();
        $this->cancelarPago($otro, null, $cancelacion)->assertSessionHasNoErrors();
        $this->cancelarPago($otro, null, $cancelacion)->assertSessionHasNoErrors();
        $this->assertSame(1, $otro->movimientos()->count());
    }

    public function test_evidencia_reenviada_no_duplica_y_se_compensa_si_falla(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $pago = $this->borradorPago($gasto, '100');
        $archivo = UploadedFile::fake()->createWithContent('constancia.pdf', '%PDF-1.4 constancia unica');
        $token = (string) Str::uuid();
        $this->evidencia($pago, $archivo, null, $token)->assertSessionHasNoErrors();
        $this->evidencia($pago, UploadedFile::fake()->createWithContent('constancia.pdf', '%PDF-1.4 constancia unica'), null, $token)->assertSessionHasNoErrors();
        $this->assertSame(1, $pago->comprobantes()->count());
        $this->assertCount(1, Storage::disk('privado')->allFiles('pagos'));
        // Mismo documento en otro pago vigente de la orden: rechazado y sin archivo huérfano.
        $otro = $this->borradorPago($gasto, '100');
        $this->evidencia($otro, UploadedFile::fake()->createWithContent('copia.pdf', '%PDF-1.4 constancia unica'))->assertSessionHasErrors('archivo');
        $this->assertCount(1, Storage::disk('privado')->allFiles('pagos'));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_descarga_privada_con_cabeceras_y_sin_idor(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $pago = $this->borradorPago($gasto, '100');
        $this->evidencia($pago, UploadedFile::fake()->createWithContent('../<b>Constancia</b>.pdf', '%PDF-1.4 banco'))->assertSessionHasNoErrors();
        $archivo = $this->ultimoComprobantePago();
        $this->assertMatchesRegularExpression('#^pagos/'.$pago->id.'/[0-9a-f-]{36}\.pdf$#', $archivo->ruta);
        $this->assertDoesNotMatchRegularExpression('#[/\\\\<>]|\.\.#', $archivo->nombre_original);
        $this->assertSame(hash('sha256', '%PDF-1.4 banco'), $archivo->sha256);
        $respuesta = $this->actingAs($this->auditor)->get(route('operaciones.presupuesto.pagos.comprobantes.download', [$this->operacion, $pago, $archivo]))->assertOk();
        $this->assertStringContainsString('attachment', $respuesta->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $respuesta->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', $respuesta->headers->get('Cache-Control'));
        $otro = $this->borradorPago($gasto, '50');
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.pagos.comprobantes.download', [$this->operacion, $otro, $archivo]))->assertNotFound();
        $this->actingAs($this->otroSupervisor)->get(route('operaciones.presupuesto.pagos.comprobantes.download', [$this->operacion, $pago, $archivo]))->assertForbidden();
        $this->actingAs($this->pedro)->get(route('operaciones.presupuesto.pagos.comprobantes.download', [$this->operacion, $pago, $archivo]))->assertForbidden();
    }

    public function test_permisos_de_los_cuatro_roles(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $pago = $this->pagoRegistrado($gasto, '987.65', ['referencia' => 'TRF-SECRETA-4321']);
        $borrador = $this->borradorPago($gasto, '10');
        $rutas = [route('operaciones.presupuesto.pagos.index', $this->operacion), route('operaciones.presupuesto.pagos.show', [$this->operacion, $pago])];

        foreach ($rutas as $ruta) {
            $this->actingAs($this->otroSupervisor)->get($ruta)->assertForbidden()->assertDontSee('987.65');
            $this->actingAs($this->pedro)->get($ruta)->assertForbidden()->assertDontSee('987.65');
            $this->actingAs($this->auditor)->get($ruta)->assertOk()->assertSee('987.65')->assertDontSee('Preparar borrador de pago');
        }
        // Auditor: ve la referencia enmascarada; el gestor la ve completa.
        $this->actingAs($this->auditor)->get($rutas[1])->assertDontSee('TRF-SECRETA-4321')->assertSee('••••4321');
        $this->actingAs($this->laura)->get($rutas[1])->assertSee('TRF-SECRETA-4321');
        foreach ([$this->auditor, $this->pedro, $this->otroSupervisor] as $actor) {
            $this->enviarPago($gasto, '5', [], $actor)->assertForbidden();
            $this->registrarPago($borrador, $actor)->assertForbidden();
            $this->cancelarPago($borrador, $actor)->assertForbidden();
            $this->evidencia($borrador, null, $actor)->assertForbidden();
        }
        // Administrador no gestiona pagos; otra gestora designada tampoco omite el saldo.
        $this->enviarPago($gasto, '100', [], $this->admin)->assertForbidden();
        $this->enviarPago($gasto, '100', [], $this->sofia)->assertSessionHasErrors('importe');
        $this->enviarPago($gasto, '2.35', [], $this->sofia)->assertSessionHasNoErrors();
        $this->assertSame(EstadoPago::Borrador, $borrador->fresh()->estado);
    }

    public function test_usuario_inactivo_pierde_el_acceso(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $pago = $this->borradorPago($gasto, '100');
        $this->evidencia($pago)->assertSessionHasNoErrors();
        // Retirada del proceso: deja de gestionar y consultar.
        $this->procesoOrden->usuarios()->updateExistingPivot($this->laura->id, ['activo' => false]);
        $this->registrarPago($pago)->assertForbidden();
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.pagos.show', [$this->operacion, $pago]))->assertForbidden();
        $this->procesoOrden->usuarios()->updateExistingPivot($this->laura->id, ['activo' => true]);
        // Cuenta desactivada: la sesión se invalida antes de registrar.
        $this->laura->forceFill(['activo' => false])->save();
        $this->registrarPago($pago)->assertRedirect(route('login'));
        $this->enviarPago($gasto, '100')->assertRedirect(route('login'));
        $this->assertSame(EstadoPago::Borrador, $pago->fresh()->estado);
        $this->assertSame(1, Pago::query()->count());
    }

    public function test_ux47_listado_formulario_y_ficha(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.pagos.index', ['operacion' => $this->operacion, 'gasto' => $gasto->id]))->assertOk()
            ->assertSee(['Pagos de gastos confirmados', 'declaración auditada de desembolso', 'Los anticipos no están habilitados', 'Saldo pendiente',
                'XTS 1,000.00', 'Fecha efectiva', 'Referencia externa', 'Guardar borrador'])
            ->assertSee('readonly', false)->assertSee('aria-describedby="pago-importe-ayuda"', false);
        $this->enviarPago($gasto, '-1')->assertSessionHasErrors('importe');
        $this->get(route('operaciones.presupuesto.pagos.index', ['operacion' => $this->operacion, 'gasto' => $gasto->id]))
            ->assertSee('aria-invalid=true', false)->assertSee('pago-importe-error', false);
        $pago = $this->pagoRegistrado($gasto, '250', ['observacion' => '<script>alert(1)</script>']);
        $this->get(route('operaciones.presupuesto.pagos.index', $this->operacion))->assertOk()
            ->assertSeeInOrder([$pago->codigo, $gasto->codigo, $this->operacion->codigo, '250.00', 'XTS', 'Transferencia', 'Registrado como efectuado', '1 archivo(s)', 'Laura']);
        $this->get(route('operaciones.presupuesto.pagos.show', [$this->operacion, $pago]))->assertOk()
            ->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('No es una verificación bancaria');
        $this->get(route('operaciones.presupuesto.pagos.index', ['operacion' => $this->operacion, 'estado' => 'cancelado']))->assertOk()->assertSee('No hay pagos para estos filtros.');
        $this->get(route('operaciones.presupuesto.pagos.index', ['operacion' => $this->operacion, 'estado' => 'inventado']))->assertSessionHasErrors('estado');
    }

    public function test_contrato_muestra_valor_comprometido_gastado_pagado_y_pendiente_contando_cada_pago_una_vez(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '30000.00');
        $proveedor = $contrato->proveedores()->firstOrFail();
        $this->autorizado('40000');
        $compromiso = $this->compromisoActivo('24000', ['contrato_id' => $contrato->id]);
        $g1 = $this->gastoConfirmado('12000', $compromiso->id);
        $g2 = $this->gastoConfirmado('6000', $compromiso->id);
        $this->pagoRegistrado($g1, '7000', ['proveedor_id' => $proveedor->id]);
        $this->pagoRegistrado($g2, '4000', ['proveedor_id' => $proveedor->id]);

        $this->assertSame(['gastado' => '18000.00', 'pagado' => '11000.00', 'pendiente' => '7000.00'], $this->pagos()->resumenContrato($contrato->id));
        $this->assertSame('11000.00', $this->pagos()->totalCompromiso($compromiso->id));
        $this->assertSame('11000.00', $this->pagos()->totalProyecto($proyecto->id));
        $this->assertSame(['XTS' => '11000.00'], $this->pagos()->totalesProyecto($proyecto->id));
        $this->assertSame('11000.00', $this->pagos()->totalPeriodo($this->operacion->id, Operacion::hoy(), Operacion::hoy()));
        $this->assertMontos('24000', '16000');
        $this->actingAs($this->laura)->get(route('contratos.show', $contrato))->assertOk()
            ->assertSeeInOrder(['Valor contractual', 'XTS 30,000.00', 'Comprometido activo', 'XTS 24,000.00', 'Gasto confirmado', 'XTS 18,000.00',
                'Pagado', 'XTS 11,000.00', 'Pendiente de pago', 'XTS 7,000.00']);
        $this->actingAs($this->otroSupervisor)->get(route('contratos.show', $contrato))->assertDontSee('XTS 11,000.00');
        $this->actingAs($this->laura)->get(route('proyectos.show', $proyecto))->assertOk()->assertSee('XTS 11,000.00');
    }

    public function test_pago_contractual_exige_beneficiario_parte_del_contrato(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '10000.00');
        $ajeno = $this->nuevoProveedor();
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('5000', $this->compromisoActivo('5000', ['contrato_id' => $contrato->id])->id);
        $this->enviarPago($gasto, '100')->assertSessionHasErrors('proveedor_id');
        $this->enviarPago($gasto, '100', ['proveedor_id' => $ajeno->id])->assertSessionHasErrors('proveedor_id');
        $this->assertSame(0, Pago::query()->count());
        $sinContrato = $this->gastoConfirmado('100', $this->compromisoActivo('100')->id);
        $this->enviarPago($sinContrato, '50', ['proveedor_id' => $ajeno->id])->assertSessionHasErrors('proveedor_id');
    }

    public function test_doble_conteo_compromiso_10000_gastos_6000_y_2000_pagos_3000_2000_1000(): void
    {
        $this->autorizado('20000');
        $compromiso = $this->compromisoActivo('10000');
        $g1 = $this->gastoConfirmado('6000', $compromiso->id);
        $g2 = $this->gastoConfirmado('2000', $compromiso->id);
        $this->pagoRegistrado($g1, '3000');
        $this->pagoRegistrado($g1, '2000');
        $this->pagoRegistrado($g2, '1000');
        $this->assertSame('8000.00', app(GastosReales::class)->totalOrden($this->operacion->id));
        $this->assertSame('6000.00', $this->pagos()->totalOrden($this->operacion->id));
        $this->assertSame('6000.00', $this->pagos()->totalCompromiso($compromiso->id));
        $this->assertSame('2000.00', $this->pagos()->pendienteOrden($this->operacion->id));
        $this->assertSame('10000.00', $compromiso->fresh()->importe_vigente);
        $this->assertMontos('10000', '10000');
    }
}
