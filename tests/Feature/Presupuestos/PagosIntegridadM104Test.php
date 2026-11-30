<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\GestionPagos;
use App\Enums\EstadoGasto;
use App\Enums\EstadoPago;
use App\Models\ComprobantePago;
use App\Models\MovimientoPago;
use App\Models\Operacion;
use App\Models\SolicitudAnulacionGasto;
use App\Queries\Presupuestos\PagosRealizados;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/**
 * M10.4 §16–§22, §26: integridad SQL, carreras A–H simuladas en SQLite (secuenciales: no certifican el motor de
 * producción), integración con M10.3 (anulación) y M5 (cancelación), auditoría y reversión de la migración.
 */
class PagosIntegridadM104Test extends TestCase
{
    use ContextoPagos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
    }

    private function rechaza(\Closure $escritura, string $mensaje): void
    {
        try {
            $escritura();
            $this->fail('La base debía rechazar la escritura.');
        } catch (QueryException $e) {
            $this->assertStringContainsString($mensaje, $e->getMessage());
        }
    }

    public function test_sql_impide_sobrepago_aunque_se_omita_la_action(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $this->pagoRegistrado($gasto, '600');
        $this->enviarPago($gasto, '400.01')->assertSessionHasErrors('importe');
        $b = $this->borradorPago($gasto, '400', ['referencia' => 'TRF-B']);
        DB::table('pagos')->where('id', $b->id)->update(['importe' => '400.01']);
        $this->rechaza(fn () => DB::table('pagos')->where('id', $b->id)->update(['estado' => 'registrado']), 'excede el saldo');
        $c = $this->borradorPago($gasto, '400', ['referencia' => 'TRF-C']);
        DB::table('pagos')->where('id', $c->id)->update(['estado' => 'registrado']);
        $this->assertSame('1000.00', app(PagosRealizados::class)->pagadoGasto($gasto->id));
    }

    public function test_sql_impide_alta_directa_registrada_cambios_y_borrados(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $pago = $this->pagoRegistrado($gasto, '300');
        $fila = (array) DB::table('pagos')->where('id', $pago->id)->first();
        unset($fila['id']);
        $this->rechaza(fn () => DB::table('pagos')->insert(['codigo' => null, 'token_envio' => (string) Str::uuid(), 'huella_referencia' => null,
            'token_ultima_edicion' => null] + $fila), 'debe ser borrador');
        foreach ([['importe' => '1'], ['estado' => 'cancelado'], ['estado' => 'borrador'], ['gasto_id' => $gasto->id + 1], ['referencia' => 'OTRA']] as $cambio) {
            $this->rechaza(fn () => DB::table('pagos')->where('id', $pago->id)->update($cambio), 'inmutable');
        }
        $this->rechaza(fn () => DB::table('pagos')->where('id', $pago->id)->delete(), 'protegido');
        $this->rechaza(fn () => DB::table('comprobantes_pago')->where('pago_id', $pago->id)->delete(), 'protegido');
        $this->rechaza(fn () => DB::table('comprobantes_pago')->where('pago_id', $pago->id)->update(['tipo' => 'otro']), 'protegido');
        $this->rechaza(fn () => DB::table('movimientos_pago')->where('pago_id', $pago->id)->delete(), 'protegido');
        $this->rechaza(fn () => DB::table('movimientos_pago')->where('pago_id', $pago->id)->update(['tipo' => 'cancelacion']), 'protegido');
        $borrador = $this->borradorPago($gasto, '10', ['referencia' => 'TRF-D']);
        foreach ([['importe' => '0'], ['importe' => '-5'], ['metodo' => 'cripto']] as $cambio) {
            $this->rechaza(fn () => DB::table('pagos')->where('id', $borrador->id)->update($cambio), 'pago inconsistente');
        }
        // Un estado fuera del catálogo («verificado por banco») lo rechazan tanto el CHECK como la regla de transición.
        $this->rechaza(fn () => DB::table('pagos')->where('id', $borrador->id)->update(['estado' => 'verificado_banco']), 'pago ');
        $this->expectException(LogicException::class);
        $pago->forceFill(['importe' => '1'])->save();
    }

    public function test_sql_impide_registrar_pago_de_gasto_no_confirmado(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $pago = $this->borradorPago($gasto, '100');
        DB::table('pagos')->where('id', $pago->id)->update(['estado' => 'cancelado']);
        $otro = $this->borradorPago($gasto, '100', ['referencia' => 'TRF-E']);
        $this->anularGasto($gasto, 'Factura duplicada del proveedor')->assertSessionHasNoErrors();
        $this->assertSame(EstadoPago::Cancelado, $otro->fresh()->estado);
        $this->rechaza(fn () => DB::statement("UPDATE pagos SET estado = 'registrado' WHERE id = ?", [$otro->id]), 'pago ');
        // Un borrador de un gasto anulado (si existiera por escritura directa) tampoco puede registrarse.
        $huerfano = (array) DB::table('pagos')->where('id', $otro->id)->first();
        unset($huerfano['id']);
        DB::table('pagos')->insert(['codigo' => null, 'estado' => 'borrador', 'token_envio' => (string) Str::uuid(), 'registrado_por_id' => null,
            'cancelado_por_id' => null, 'cancelado_at' => null, 'motivo_cancelacion' => null, 'token_ultima_edicion' => null] + $huerfano);
        $this->rechaza(fn () => DB::table('pagos')->where('estado', 'borrador')->update(['estado' => 'registrado']), 'sin gasto confirmado');
    }

    public function test_anular_gasto_con_pagos_registrados_se_bloquea_y_borradores_se_cancelan(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('3000');
        $pagado = $this->gastoConfirmado('1000', $compromiso->id);
        $this->pagoRegistrado($pagado, '100');
        // D-08: con pagos registrados ni siquiera se abre la solicitud.
        $this->solicitarAnulacionGasto($pagado, 'Factura con datos erróneos')->assertSessionHasErrors('motivo_anulacion');
        $this->assertSame(0, SolicitudAnulacionGasto::query()->count());
        $this->assertSame(EstadoGasto::Confirmado, $pagado->fresh()->estado);
        $this->rechaza(fn () => DB::table('gastos')->where('id', $pagado->id)->update(['estado' => 'anulado']), 'pagos registrados');

        $conBorrador = $this->gastoConfirmado('500', $compromiso->id);
        $borrador = $this->borradorPago($conBorrador, '200');
        $this->anularGasto($conBorrador, 'Factura con datos erróneos')->assertSessionHasNoErrors();
        $this->assertSame(EstadoGasto::Anulado, $conBorrador->fresh()->estado);
        $this->assertSame(EstadoPago::Cancelado, $borrador->fresh()->estado);
        $this->assertStringContainsString($conBorrador->codigo, $borrador->fresh()->motivo_cancelacion);
        $this->assertSame(1, $borrador->movimientos()->where('tipo', 'cancelacion')->count());
    }

    public function test_cancelar_la_orden_con_pagos_registrados_se_bloquea_sin_revertir(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $pago = $this->pagoRegistrado($gasto, '400');
        $this->cancelarOrden()->assertSessionHasErrors('estado');
        $this->assertStringContainsString('pagos registrados', session('errors')->first('estado'));
        $this->assertNotSame('cancelada', $this->operacion->fresh()->estado->value);
        $this->assertSame(EstadoPago::Registrado, $pago->fresh()->estado);
    }

    public function test_carrera_a_dos_pagos_de_7000_sobre_gasto_de_10000(): void
    {
        $this->autorizado('20000');
        $gasto = $this->gastoConfirmado('10000', $this->compromisoActivo('10000')->id);
        $a = $this->borradorPago($gasto, '7000', ['referencia' => 'TRF-A']);
        $b = $this->borradorPago($gasto, '7000', ['referencia' => 'TRF-B']);
        $this->evidencia($a)->assertSessionHasNoErrors();
        $this->evidencia($b)->assertSessionHasNoErrors();
        $this->registrarPago($a)->assertSessionHasNoErrors();
        $this->registrarPago($b)->assertSessionHasErrors('importe');
        $this->assertSame('7000.00', app(PagosRealizados::class)->pagadoGasto($gasto->id));
    }

    public function test_carrera_b_pagar_y_anular_el_mismo_gasto(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $pago = $this->borradorPago($gasto, '500');
        $this->evidencia($pago)->assertSessionHasNoErrors();
        // Gana la anulación: el borrador queda cancelado y el registro posterior se rechaza.
        $this->anularGasto($gasto, 'Servicio no prestado')->assertSessionHasNoErrors();
        $this->registrarPago($pago)->assertSessionHasErrors('version');
        $this->assertSame('0.00', app(PagosRealizados::class)->pagadoGasto($gasto->id));
    }

    public function test_carrera_c_y_d_doble_registro_y_edicion_contra_registro(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $pago = $this->borradorPago($gasto, '500');
        $this->evidencia($pago)->assertSessionHasNoErrors();
        $version = $pago->fresh()->version;
        $this->registrarPago($pago)->assertSessionHasNoErrors();
        // C: un segundo registro (otro token, misma versión leída) no produce un segundo efecto.
        $this->post(route('operaciones.presupuesto.pagos.registrar', [$this->operacion, $pago]), ['token_envio' => (string) Str::uuid(), 'version' => $version])
            ->assertSessionHasErrors('token_envio');
        // D: una edición con la versión leída antes del registro se rechaza.
        $this->put(route('operaciones.presupuesto.pagos.update', [$this->operacion, $pago]), ['gasto_id' => $gasto->id, 'importe' => '900',
            'fecha_pago' => Operacion::hoy(), 'metodo' => 'efectivo', 'version' => $version, 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('version');
        $this->assertSame([1, '500.00'], [MovimientoPago::query()->count(), $pago->fresh()->importe]);
    }

    public function test_carrera_e_f_g_cancelar_orden_reducir_compromiso_y_modificar_contrato(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '10000.00');
        $proveedor = $contrato->proveedores()->firstOrFail();
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('8000', ['contrato_id' => $contrato->id]);
        $gasto = $this->gastoConfirmado('5000', $compromiso->id);
        $this->pagoRegistrado($gasto, '2000', ['proveedor_id' => $proveedor->id]);
        // E: la orden no se cancela con pagos registrados.
        $this->cancelarOrden()->assertSessionHasErrors('estado');
        // F: reducir el compromiso por debajo de lo gastado sigue bloqueado (M10.3) y pagar no lo libera.
        $this->ajustarCompromiso($compromiso, 'reduccion', '3500')->assertSessionHasErrors();
        $this->assertSame('8000.00', $compromiso->fresh()->importe_vigente);
        // G: el valor del contrato no cambia por pagar; el pagado del contrato sale de los pagos.
        $this->assertSame('10000.00', $contrato->fresh()->valor);
        $this->assertSame('2000.00', app(PagosRealizados::class)->totalContrato($contrato->id));
    }

    public function test_carrera_h_misma_referencia_en_dos_borradores(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $a = $this->borradorPago($gasto, '100', ['referencia' => 'TRF-99']);
        $b = $this->borradorPago($gasto, '100', ['referencia' => 'TRF-99']);
        $this->evidencia($a)->assertSessionHasNoErrors();
        $this->evidencia($b)->assertSessionHasNoErrors();
        $this->registrarPago($a)->assertSessionHasNoErrors();
        $this->registrarPago($b)->assertSessionHasErrors('referencia');
        // Aun omitiendo la Action, UNIQUE(huella_referencia) impide el doble registro.
        $huella = $a->fresh()->huella_referencia;
        $this->rechaza(fn () => DB::table('pagos')->where('id', $b->id)->update(['huella_referencia' => $huella]), 'UNIQUE');
    }

    public function test_unique_en_carrera_responde_como_reenvio(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $pago = $this->borradorPago($gasto, '100');
        $this->evidencia($pago)->assertSessionHasNoErrors();
        $token = (string) Str::uuid();
        // Otro proceso ya usó el token en otro movimiento: la Action responde con ValidationException, no con error 500.
        $otro = $this->borradorPago($gasto, '50', ['referencia' => 'TRF-X']);
        $this->cancelarPago($otro, null, $token)->assertSessionHasNoErrors();
        try {
            app(GestionPagos::class)->registrar($this->laura, $this->operacion, $pago->id, $pago->fresh()->version, $token);
            $this->fail('Debía rechazar el token ajeno.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('token_envio', $e->errors());
        }
        $this->assertSame(EstadoPago::Borrador, $pago->fresh()->estado);
    }

    public function test_auditoria_sin_referencia_texto_libre_nombre_ni_ruta(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $pago = $this->borradorPago($gasto, '250', ['referencia' => 'TRF-CONFIDENCIAL-1', 'observacion' => 'Nota privada del tesorero']);
        $this->put(route('operaciones.presupuesto.pagos.update', [$this->operacion, $pago]), ['gasto_id' => $gasto->id, 'importe' => '260',
            'fecha_pago' => Operacion::hoy(), 'metodo' => 'transferencia', 'referencia' => 'TRF-CONFIDENCIAL-1', 'observacion' => 'Nota privada del tesorero',
            'version' => 1, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->evidencia($pago, UploadedFile::fake()->createWithContent('Constancia Banco Secreta.pdf', '%PDF-1.4 cuenta 123'))->assertSessionHasNoErrors();
        $this->registrarPago($pago)->assertSessionHasNoErrors();
        $cancelable = $this->borradorPago($gasto, '10', ['referencia' => 'TRF-OTRA']);
        $this->cancelarPago($cancelable)->assertSessionHasNoErrors();

        $eventos = DB::table('eventos_auditoria')->where('entidad_tipo', 'pago')->where('entidad_id', $pago->id)->orderBy('id')->get();
        $this->assertSame(['pago.creado', 'pago.borrador_actualizado', 'pago.comprobante_agregado',
            'pago.autorizacion_solicitada', 'pago.autorizado', 'pago.registrado'], $eventos->pluck('accion')->all());
        $this->assertSame(['pago.creado', 'pago.cancelado'], DB::table('eventos_auditoria')->where('entidad_tipo', 'pago')
            ->where('entidad_id', $cancelable->id)->orderBy('id')->pluck('accion')->all());
        $todo = DB::table('eventos_auditoria')->where('entidad_tipo', 'pago')->get()->map(fn ($e) => json_encode($e))->implode(' ');
        foreach (['CONFIDENCIAL', 'TRF-OTRA', 'Nota privada', 'Secreta', 'cuenta 123', 'pagos/', 'preparado por error'] as $prohibido) {
            $this->assertStringNotContainsString($prohibido, $todo);
        }
        $registro = json_decode($eventos[5]->valores, true);
        $this->assertSame(['antes' => 'borrador', 'despues' => 'registrado'], $registro['estado']);
        $this->assertSame(['260.00', true, $gasto->id], [$registro['importe'], $registro['con_referencia'], $registro['gasto_id']]);
        $this->assertSame(hash('sha256', '%PDF-1.4 cuenta 123'), json_decode($eventos[2]->valores, true)['sha256']);
    }

    public function test_evidencia_se_conserva_tras_cancelar_y_puede_respaldar_otro_borrador(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $a = $this->borradorPago($gasto, '100');
        $contenido = '%PDF-1.4 constancia reutilizable';
        $this->evidencia($a, UploadedFile::fake()->createWithContent('c.pdf', $contenido))->assertSessionHasNoErrors();
        $this->cancelarPago($a)->assertSessionHasNoErrors();
        $this->assertSame(1, $a->comprobantes()->count());
        Storage::disk('privado')->assertExists($a->comprobantes()->sole()->ruta);
        $b = $this->borradorPago($gasto, '100');
        $this->evidencia($b, UploadedFile::fake()->createWithContent('c.pdf', $contenido))->assertSessionHasNoErrors();
        $this->assertSame(2, ComprobantePago::query()->count());
    }

    public function test_pendiente_nunca_es_negativo_y_monedas_no_se_mezclan(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $this->pagoRegistrado($gasto, '1000');
        $this->assertSame('0.00', app(PagosRealizados::class)->pendienteGasto($gasto->fresh()));
        $this->assertSame('0.00', app(PagosRealizados::class)->pendienteOrden($this->operacion->id));
        $this->assertSame(['XTS'], array_keys(app(PagosRealizados::class)->saldosOrden($this->operacion->id)
            ->groupBy(fn ($s) => $s['gasto']->moneda->codigo)->all()));
    }

    public function test_reversion_de_la_migracion_se_niega_con_historia_y_procede_vacia(): void
    {
        // B-06 amplía pagos (columnas y reglas): se revierte antes y se reaplica después, como haría la secuencia real.
        // B-08 (D-20 a D-25) referencia pagos y las tablas de B-06: también se revierte antes y se reaplica al final.
        $b08 = require database_path('migrations/2028_04_01_000001_habilitar_reapertura_poscierre_cancelacion_b08.php');
        $b08->down();
        $b06 = require database_path('migrations/2028_03_01_000001_habilitar_correcciones_pago_b06.php');
        $b06->down();
        $migracion = require database_path('migrations/2027_09_15_000001_crear_pagos_m104.php');
        $migracion->down();
        $this->assertFalse(Schema::hasTable('pagos'));
        $migracion->up();
        $this->assertTrue(Schema::hasTable('pagos'));
        $b06->up();
        $b08->up();

        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $this->pagoRegistrado($gasto, '100');
        $this->expectException(RuntimeException::class);
        $migracion->down();
    }
}
