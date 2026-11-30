<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\GestionGastos;
use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Enums\EstadoGasto;
use App\Enums\EstadoRequisito;
use App\Models\ComprobanteGasto;
use App\Models\Gasto;
use App\Models\MovimientoGasto;
use App\Models\Operacion;
use App\Models\SolicitudAnulacionGasto;
use App\Queries\Presupuestos\ControlFinancieroCierre;
use App\Queries\Presupuestos\GastosReales;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class GastosM103Test extends TestCase
{
    use ContextoCompromisos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
    }

    private function borrador(string $importe = '2000', ?int $compromisoId = null, array $otros = []): Gasto
    {
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), $otros + [
            'concepto' => 'Material de reemplazo', 'descripcion' => 'Costo de material recibido',
            'fecha_incurrido' => Operacion::hoy(), 'importe' => $importe,
            'compromiso_presupuestario_id' => $compromisoId, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        return Gasto::query()->latest('id')->firstOrFail();
    }

    private function documento(Gasto $gasto): ComprobanteGasto
    {
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'recibo',
            'archivo' => UploadedFile::fake()->createWithContent('recibo.pdf', '%PDF-1.4 '.Str::uuid()),
        ])->assertSessionHasNoErrors();

        return ComprobanteGasto::query()->latest('id')->firstOrFail();
    }

    private function confirmar(Gasto $gasto): void
    {
        $this->actingAs($this->sofia)->post(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'version' => $gasto->fresh()->version,
        ])->assertSessionHasNoErrors();
    }

    public function test_selector_de_compromisos_en_ficha_de_borrador_muestra_importe_vigente_real(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('6000');
        $gasto = $this->borrador('1000', $compromiso->id);

        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.show', [$this->operacion, $gasto]))
            ->assertOk()
            ->assertSee('vigente 6,000.00')
            ->assertDontSee('vigente 0.00');
    }

    public function test_gasto_confirmado_con_comprobante_no_altera_compromiso_ni_disponible(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('7000');
        $gasto = $this->borrador('4000', $compromiso->id);
        $this->assertSame(EstadoGasto::Borrador, $gasto->estado);
        $this->assertSame('0.00', app(GastosReales::class)->totalOrden($this->operacion->id));
        $this->actingAs($this->sofia)->post(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'version' => $gasto->fresh()->version,
        ])->assertSessionHasErrors('comprobante');
        $archivo = $this->documento($gasto);
        Storage::disk('privado')->assertExists($archivo->ruta);
        $this->confirmar($gasto);
        $this->assertSame(EstadoGasto::Confirmado, $gasto->fresh()->estado);
        $this->assertSame('4000.00', app(GastosReales::class)->totalOrden($this->operacion->id));
        $this->assertMontos('7000', '3000');
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee('Gasto real confirmado')->assertSee('XTS 4,000.00');
        $this->assertInstanceOf(ControlFinancieroCierre::class, app(ControlFinancieroOrden::class));
        $this->assertSame(EstadoRequisito::Pendiente, app(ControlFinancieroOrden::class)->requisito($this->operacion->fresh())->estado);
        // M10.4: confirmar un gasto no registra ningún pago.
        $this->assertSame(0, DB::table('pagos')->count());
    }

    public function test_confirmacion_exige_compromiso_activo_y_limita_gastos_parciales(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('6000');
        $sinVinculo = $this->borrador('1000');
        $this->documento($sinVinculo);
        $this->actingAs($this->sofia)->post(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $sinVinculo]), [
            'token_envio' => (string) Str::uuid(), 'version' => $sinVinculo->fresh()->version,
        ])->assertSessionHasErrors('compromiso_presupuestario_id');
        foreach (['2000', '3500'] as $importe) {
            $g = $this->borrador($importe, $compromiso->id);
            $this->documento($g);
            $this->confirmar($g);
        }
        $exceso = $this->borrador('501', $compromiso->id);
        $this->documento($exceso);
        $this->actingAs($this->sofia)->post(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $exceso]), [
            'token_envio' => (string) Str::uuid(), 'version' => $exceso->fresh()->version,
        ])->assertSessionHasErrors('importe');
        $this->assertSame('5500.00', app(GastosReales::class)->totalCompromiso($compromiso->id));
        $this->assertMontos('6000', '4000');
    }

    public function test_anulacion_resta_del_neto_sin_borrar_historia_ni_liberar_compromiso(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('6000');
        $gasto = $this->borrador('1000', $compromiso->id);
        $archivo = $this->documento($gasto);
        $this->confirmar($gasto);
        // D-08: solicitud y autorización, cada una idempotente con su token.
        $token = (string) Str::uuid();
        $this->solicitarAnulacionGasto($gasto, 'Comprobante incorrecto', token: $token)->assertSessionHasNoErrors();
        $this->solicitarAnulacionGasto($gasto, 'Comprobante incorrecto', token: $token)->assertSessionHasNoErrors();
        $this->assertSame(EstadoGasto::Confirmado, $gasto->fresh()->estado);
        $solicitud = SolicitudAnulacionGasto::query()->sole();
        $decision = (string) Str::uuid();
        $this->autorizarAnulacionGasto($gasto, $solicitud, token: $decision)->assertSessionHasNoErrors();
        $this->autorizarAnulacionGasto($gasto, $solicitud, token: $decision)->assertSessionHasNoErrors();
        $this->assertSame(EstadoGasto::Anulado, $gasto->fresh()->estado);
        $this->assertSame('0.00', app(GastosReales::class)->totalOrden($this->operacion->id));
        $this->assertSame(2, MovimientoGasto::query()->where('gasto_id', $gasto->id)->count());
        Storage::disk('privado')->assertExists($archivo->ruta);
        $this->assertMontos('6000', '4000');
    }

    public function test_reduccion_y_cierre_de_compromiso_no_dejan_gastos_sin_respaldo(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('6000');
        $gasto = $this->borrador('5000', $compromiso->id);
        $this->documento($gasto);
        $this->confirmar($gasto);
        $this->ajustarCompromiso($compromiso, 'reduccion', '1001')->assertSessionHasErrorsIn('compromiso', 'importe');
        $this->cerrarCompromiso($compromiso, 'liberacion')->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->cancelarOrden()->assertSessionHasErrors('estado');
        $this->assertSame('5000.00', app(GastosReales::class)->totalOrden($this->operacion->id));
        $this->assertMontos('6000', '4000');
    }

    public function test_descarga_privada_y_permisos_de_operador_auditor_y_anonimo(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('6000');
        $gasto = $this->borrador('1000', $compromiso->id);
        $archivo = $this->documento($gasto);
        $ruta = route('operaciones.presupuesto.gastos.comprobantes.download', [$this->operacion, $gasto, $archivo]);
        $this->actingAs($this->laura)->get($ruta)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($this->auditor)->get($ruta)->assertOk();
        $this->actingAs($this->pedro)->get($ruta)->assertForbidden();
        $this->app['auth']->logout();
        $this->get($ruta)->assertRedirect(route('login'));
        $this->assertStringNotContainsString($archivo->ruta, $this->actingAs($this->laura)
            ->get(route('operaciones.presupuesto.gastos.show', [$this->operacion, $gasto]))->getContent());
    }

    public function test_duplicado_de_creacion_y_token_reutilizado_con_otro_importe(): void
    {
        $this->autorizado('10000');
        $token = (string) Str::uuid();
        $datos = ['concepto' => 'Material', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '125.50', 'token_envio' => $token];
        $ruta = route('operaciones.presupuesto.gastos.store', $this->operacion);
        $this->actingAs($this->laura)->post($ruta, $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post($ruta, $datos)->assertSessionHasNoErrors();
        $this->assertSame(1, Gasto::query()->count());
        $this->actingAs($this->laura)->post($ruta, [...$datos, 'importe' => '126'])->assertSessionHasErrors('token_envio');
        $this->assertSame(1, Gasto::query()->count());
    }

    public function test_migracion_reversible_vacia_y_protegida_con_historia(): void
    {
        $this->autorizado('10000');
        $gasto = $this->borrador();
        $migration = require database_path('migrations/2027_09_01_000001_crear_gastos_m103.php');
        try {
            $migration->down();
            $this->fail('La reversión con historia debía fallar.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('históricos', $e->getMessage());
        }
        $this->assertSame($gasto->id, Gasto::query()->sole()->id);
    }

    public function test_importe_fecha_y_archivo_invalidos_no_crean_costo_ni_archivo(): void
    {
        $this->autorizado('10000');
        $ruta = route('operaciones.presupuesto.gastos.store', $this->operacion);
        foreach (['0', '-1', '1.234', '1e3'] as $importe) {
            $this->actingAs($this->laura)->post($ruta, ['concepto' => 'Costo inválido', 'importe' => $importe,
                'fecha_incurrido' => Operacion::hoy(), 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('importe');
        }
        $this->actingAs($this->laura)->post($ruta, ['concepto' => 'Fecha inválida', 'importe' => '10',
            'fecha_incurrido' => '2026-02-31', 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('fecha_incurrido');
        $this->assertSame(0, Gasto::query()->count());
        $gasto = $this->borrador();
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'factura',
            'archivo' => UploadedFile::fake()->create('codigo.php', 4, 'text/x-php'),
        ])->assertSessionHasErrors('archivo');
        $this->assertSame(0, ComprobanteGasto::query()->count());
        $this->assertSame([], Storage::disk('privado')->allFiles());
    }

    public function test_fecha_futura_y_formulario_obsoleto_bloquean_confirmacion(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('1000');
        $gasto = $this->borrador('100', $compromiso->id, ['fecha_incurrido' => now(Operacion::ZONA)->addDay()->toDateString()]);
        $this->documento($gasto);
        $ruta = route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]);
        $this->actingAs($this->sofia)->post($ruta, ['version' => 1, 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('estado');
        $datos = ['concepto' => 'Costo corregido', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '100',
            'compromiso_presupuestario_id' => $compromiso->id, 'version' => 1, 'token_envio' => (string) Str::uuid()];
        $this->actingAs($this->laura)->put(route('operaciones.presupuesto.gastos.update', [$this->operacion, $gasto]), $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->sofia)->post($ruta, ['version' => 1, 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('version');
        $this->actingAs($this->sofia)->post($ruta, ['version' => 2, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame('100.00', app(GastosReales::class)->totalOrden($this->operacion->id));
    }

    public function test_confirmacion_repetida_es_idempotente_y_token_distinto_no_duplica(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('1000');
        $gasto = $this->borrador('125.50', $compromiso->id);
        $this->documento($gasto);
        $ruta = route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]);
        $datos = ['version' => $gasto->version, 'token_envio' => (string) Str::uuid()];
        $this->actingAs($this->sofia)->post($ruta, $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->sofia)->post($ruta, $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->sofia)->post($ruta, ['version' => $gasto->version, 'token_envio' => (string) Str::uuid()])
            ->assertSessionHasErrors('token_envio');
        $this->assertSame(1, MovimientoGasto::query()->where('gasto_id', $gasto->id)->count());
        $this->assertSame('125.50', app(GastosReales::class)->totalOrden($this->operacion->id));
    }

    public function test_borrador_reenviado_y_edicion_obsoleta_no_sobrescriben_datos(): void
    {
        $this->autorizado('10000');
        $gasto = $this->borrador();
        $ruta = route('operaciones.presupuesto.gastos.update', [$this->operacion, $gasto]);
        $datos = ['concepto' => 'Material corregido', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '800',
            'version' => 1, 'token_envio' => (string) Str::uuid()];
        $this->actingAs($this->laura)->put($ruta, $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->put($ruta, $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->put($ruta, [...$datos, 'importe' => '900'])->assertSessionHasErrors('token_envio');
        $this->actingAs($this->laura)->put($ruta, [...$datos, 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('version');
        $this->assertSame('800.00', $gasto->fresh()->importe);
    }

    public function test_orden_y_compromiso_ajenos_y_permisos_denegados(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('1000');
        $gasto = $this->borrador('100', $compromiso->id);
        $datos = ['concepto' => 'Costo', 'importe' => '100', 'fecha_incurrido' => Operacion::hoy(),
            'compromiso_presupuestario_id' => $compromiso->id, 'token_envio' => (string) Str::uuid()];
        $ruta = route('operaciones.presupuesto.gastos.store', $this->operacion);
        $this->actingAs($this->pedro)->post($ruta, $datos)->assertForbidden();
        $this->actingAs($this->auditor)->post($ruta, $datos)->assertForbidden();
        $this->actingAs($this->auditor)->get(route('operaciones.presupuesto.gastos.index', $this->operacion))->assertOk();
        $this->actingAs($this->pedro)->get(route('operaciones.presupuesto.gastos.show', [$this->operacion, $gasto]))->assertForbidden();
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.show', [$this->operacion, 999999]))->assertNotFound();
        $this->laura->forceFill(['activo' => false])->save();
        $this->actingAs($this->laura)->post($ruta, $datos)->assertRedirect();
        $this->assertSame(1, Gasto::query()->count());
    }

    public function test_archivo_duplicado_no_se_reescribe_y_descarga_de_otro_gasto_es_404(): void
    {
        $this->autorizado('10000');
        $primero = $this->borrador();
        $segundo = $this->borrador('300');
        $ruta = route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $primero]);
        $token = (string) Str::uuid();
        $datos = fn () => ['token_envio' => $token, 'tipo' => 'recibo',
            'archivo' => UploadedFile::fake()->createWithContent('recibo.pdf', '%PDF-1.4 prueba')];
        $this->actingAs($this->laura)->post($ruta, $datos())->assertSessionHasNoErrors();
        $archivo = ComprobanteGasto::query()->sole();
        $this->actingAs($this->laura)->post($ruta, $datos())->assertSessionHasNoErrors();
        $this->assertSame(1, ComprobanteGasto::query()->count());
        Storage::disk('privado')->assertExists($archivo->ruta);
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $segundo]), [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'recibo',
            'archivo' => UploadedFile::fake()->createWithContent('copia.pdf', '%PDF-1.4 prueba'),
        ])->assertSessionHasErrors('archivo');
        $this->assertSame(1, ComprobanteGasto::query()->count());
        $this->assertCount(1, Storage::disk('privado')->allFiles());
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.comprobantes.download',
            [$this->operacion, $segundo, $archivo]))->assertNotFound();
    }

    public function test_confirmado_inmutable_incluso_mediante_update_sqlite(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('1000');
        $gasto = $this->borrador('800', $compromiso->id);
        $this->documento($gasto);
        $this->confirmar($gasto);
        $this->actingAs($this->laura)->put(route('operaciones.presupuesto.gastos.update', [$this->operacion, $gasto]), [
            'concepto' => 'Cambio prohibido', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '700',
            'version' => 1, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrors('version');
        try {
            DB::table('gastos')->where('id', $gasto->id)->update(['importe' => '700.00']);
            $this->fail('La base debía preservar el importe confirmado.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('inmutable', $e->getMessage());
        }
        $this->assertSame('800.00', $gasto->fresh()->importe);
    }

    public function test_reversion_vacia_y_reaplicacion_preservan_presupuesto_y_compromisos(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('1000');
        // M10.4 depende de gastos: se revierte primero y se reaplica después, en orden inverso.
        $pagos = require database_path('migrations/2027_09_15_000001_crear_pagos_m104.php');
        $migration = require database_path('migrations/2027_09_01_000001_crear_gastos_m103.php');
        $pagos->down();
        $migration->down();
        $this->assertFalse(Schema::hasTable('gastos'));
        $migration->up();
        $pagos->up();
        $this->assertTrue(Schema::hasTable('gastos'));
        $this->assertTrue(Schema::hasTable('pagos'));
        $this->assertSame($compromiso->id, $compromiso->fresh()->id);
        $this->assertMontos('1000', '9000');
    }

    public function test_gasto_contractual_conserva_el_valor_nominal_y_no_registra_pago(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '15000.00');
        $this->autorizado('20000');
        $compromiso = $this->compromisoActivo('15000', ['contrato_id' => $contrato->id]);
        $gasto = $this->borrador('6000', $compromiso->id);
        $this->documento($gasto);
        $this->confirmar($gasto);
        $this->assertSame($contrato->id, $gasto->fresh()->contrato_id);
        $this->assertSame('15000.00', $contrato->fresh()->valor);
        $this->assertSame('15000.00', $compromiso->fresh()->importe_vigente);
        $this->assertSame('6000.00', app(GastosReales::class)->totalOrden($proyecto->operacion_id));
        $this->assertSame('6000.00', app(GastosReales::class)->totalProyecto($proyecto->id));
        $this->assertSame('6000.00', app(GastosReales::class)->totalContrato($contrato->id));
        $this->assertSame('6000.00', app(GastosReales::class)->totalPeriodo($proyecto->operacion_id,
            Operacion::hoy(), Operacion::hoy()));
        $this->assertMontos('15000', '5000');
        $this->assertSame(0, DB::table('pagos')->count());
    }

    public function test_compromiso_ajeno_y_partida_ajena_no_son_imputables(): void
    {
        $this->autorizado('10000');
        $compromisoAjeno = $this->compromisoActivo('2000');
        $partidaAjena = $this->vigente()->partidas()->firstOrFail();
        $this->proyectoExterno();
        $this->autorizado('5000');
        $ruta = route('operaciones.presupuesto.gastos.store', $this->operacion);
        $datos = ['concepto' => 'Material', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '100',
            'token_envio' => (string) Str::uuid()];
        $this->actingAs($this->laura)->post($ruta, $datos + ['compromiso_presupuestario_id' => $compromisoAjeno->id])
            ->assertNotFound();
        $this->actingAs($this->laura)->post($ruta, $datos + ['partida_presupuesto_id' => $partidaAjena->id])
            ->assertNotFound();
        $this->assertSame(0, Gasto::query()->count());
    }

    public function test_action_directa_rechaza_operador_y_no_crea_borrador(): void
    {
        $this->autorizado('10000');
        $this->expectException(AuthorizationException::class);
        try {
            app(GestionGastos::class)->guardar($this->pedro, $this->operacion, [
                'concepto' => 'Gasto ajeno', 'fecha_incurrido' => Operacion::hoy(),
                'importe' => '100.00', 'token_envio' => (string) Str::uuid(),
            ]);
        } finally {
            $this->assertSame(0, Gasto::query()->count());
        }
    }

    public function test_correccion_conserva_original_y_crea_nuevo_costo_neto(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('2000');
        $original = $this->borrador('1000', $compromiso->id);
        $this->documento($original);
        $this->confirmar($original);
        $this->anularGasto($original, 'Importe corregido por comprobación')->assertSessionHasNoErrors();
        $nuevo = $this->borrador('800', $compromiso->id, ['corrige_gasto_id' => $original->id]);
        $this->documento($nuevo);
        $this->confirmar($nuevo);
        $this->assertSame($original->id, $nuevo->fresh()->corrige_gasto_id);
        $this->assertSame('1000.00', $original->fresh()->importe);
        $this->assertSame(EstadoGasto::Anulado, $original->fresh()->estado);
        $this->assertSame('800.00', app(GastosReales::class)->totalOrden($this->operacion->id));
        $this->assertMontos('2000', '8000');
    }
}
