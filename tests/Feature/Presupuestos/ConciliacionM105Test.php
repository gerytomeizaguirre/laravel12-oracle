<?php

namespace Tests\Feature\Presupuestos;

use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Enums\EstadoCierreFinanciero;
use App\Enums\EstadoComprobacion;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRequisito;
use App\Enums\ResultadoConciliacion;
use App\Models\CierreFinanciero;
use App\Models\ConciliacionFinanciera;
use App\Models\Gasto;
use App\Models\Moneda;
use App\Models\Presupuesto;
use App\Queries\Presupuestos\ConciliacionEconomica;
use App\Queries\Presupuestos\GastosReales;
use App\Queries\Presupuestos\PagosRealizados;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** M10.5 (RF-084, RF-086, UX-48): conciliación económica, desviaciones y solicitud de cierre financiero. */
class ConciliacionM105Test extends TestCase
{
    use ContextoConciliacion, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        Storage::fake('public');
    }

    public function test_ejemplo_a_autorizado_20000_compromiso_15000_gasto_8000_pagado_5000_no_es_elegible(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '15000.00');
        $proveedor = $contrato->proveedores()->firstOrFail();
        $this->autorizado('20000');
        $compromiso = $this->compromisoActivo('15000', ['contrato_id' => $contrato->id]);
        $gasto = $this->gastoConfirmado('8000', $compromiso->id);
        $this->pagoRegistrado($gasto, '3000', ['proveedor_id' => $proveedor->id]);
        $this->pagoRegistrado($gasto, '2000', ['proveedor_id' => $proveedor->id]);

        $c = $this->conciliacion();
        $this->assertSame(['20000.00', '15000.00', '8000.00', '5000.00', '3000.00', '5000.00', '7000.00', '-12000.00', '-60.00'], [
            $c['importes']['autorizado'], $c['importes']['comprometido'], $c['importes']['gastado'], $c['importes']['pagado'],
            $c['importes']['pendiente_pago'], $c['importes']['disponible'], $c['importes']['remanente_compromisos'],
            $c['importes']['desviacion'], $c['importes']['desviacion_pct'],
        ]);
        $this->assertNotSame(ResultadoConciliacion::Conciliado, $c['resultado']);
        $this->assertStringContainsString('No es ahorro', $c['interpretacion']);
        $this->assertSame(EstadoComprobacion::Pendiente, $this->comprobacion('pagos'));
        $this->assertStringContainsString("Existe un gasto pendiente de pago: {$gasto->codigo}", $this->detalle('pagos'));
        $this->assertSame(EstadoComprobacion::Pendiente, $this->comprobacion('compromisos'));
        $this->assertStringContainsString('no se libera sin resolución contractual', $this->detalle('compromisos'));
        $this->assertSame(EstadoComprobacion::Bloqueado, $this->comprobacion('contratos'));
        $this->assertStringContainsString('Cierre financiero pendiente de resolución contractual', $this->detalle('contratos'));

        $this->solicitarHttp()->assertSessionHasErrors('cierre');
        $this->assertSame(0, CierreFinanciero::query()->count());
        // La conciliación no modifica ninguna fuente.
        $this->assertSame('15000.00', $compromiso->fresh()->importe_vigente);
        $this->assertSame(EstadoCompromiso::Activo, $compromiso->fresh()->estado);
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSeeInOrder(['Autorizado', 'XTS 20,000.00', 'Comprometido neto', 'XTS 15,000.00', 'Disponible para comprometer', 'XTS 5,000.00',
                'Gasto real confirmado', 'XTS 8,000.00', 'Pagado (registrado)', 'XTS 5,000.00', 'Pendiente de pago', 'XTS 3,000.00'])
            ->assertSee('−XTS 12,000.00')->assertSee('−60.00 %')->assertDontSee('Solicitar revisión del cierre</button>', false);
    }

    public function test_ejemplo_b_totalmente_pagado_con_compromiso_no_liberado_queda_pendiente(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('10000');
        $gasto = $this->gastoConfirmado('8000', $compromiso->id);
        $this->pagoRegistrado($gasto, '8000');

        $c = $this->conciliacion();
        $this->assertSame(['8000.00', '8000.00', '0.00', '2000.00'], [$c['importes']['gastado'], $c['importes']['pagado'],
            $c['importes']['pendiente_pago'], $c['importes']['remanente_compromisos']]);
        $this->assertSame(EstadoComprobacion::Correcto, $this->comprobacion('pagos'));
        $this->assertSame(EstadoComprobacion::Pendiente, $this->comprobacion('compromisos'));
        $this->assertStringContainsString('2,000.00 comprometidos sin gasto reconocido', $this->detalle('compromisos'));
        $this->assertSame('10000.00', $compromiso->fresh()->importe_vigente);

        // Con gastos confirmados, un motivo solo no basta: la liberación parcial exige evidencia (B-07, D-11 provisional).
        $this->ajustarCompromiso($compromiso, 'reduccion', '2000')->assertSessionHasErrorsIn('compromiso', 'archivo');
        $this->assertSame(EstadoComprobacion::Pendiente, $this->comprobacion('compromisos'));
        $this->assertSame('10000.00', $compromiso->fresh()->importe_vigente);
        $this->assertSame(EstadoCompromiso::Activo, $compromiso->fresh()->estado);
    }

    public function test_ejemplo_c_sin_gasto_no_se_interpreta_como_ahorro(): void
    {
        $this->autorizado('5000');
        $c = $this->conciliacion();
        $this->assertSame(['0.00', '0.00', '-5000.00', '-100.00'], [$c['importes']['gastado'], $c['importes']['pagado'],
            $c['importes']['desviacion'], $c['importes']['desviacion_pct']]);
        $this->assertSame(EstadoComprobacion::NoAplica, $this->comprobacion('gastos'));
        $this->assertSame(EstadoComprobacion::NoAplica, $this->comprobacion('pagos'));
        $this->assertSame(EstadoComprobacion::Pendiente, $this->comprobacion('tecnico'));
        $this->assertSame(ResultadoConciliacion::Pendiente, $c['resultado']);
        $this->assertStringContainsString('No es ahorro', $c['interpretacion']);
    }

    public function test_ejemplo_d_gasto_corregido_neto_800_pagado_500_pendiente_300(): void
    {
        $this->autorizado('5000');
        $compromiso = $this->compromisoActivo('1000');
        $original = $this->gastoConfirmado('1000', $compromiso->id);
        $this->anularGasto($original, 'Factura emitida por un importe incorrecto')->assertSessionHasNoErrors();
        $corregido = $this->gastoConfirmado('800', $compromiso->id);
        $this->pagoRegistrado($corregido, '500');

        $c = $this->conciliacion();
        $this->assertSame(['800.00', '500.00', '300.00', '200.00'], [$c['importes']['gastado'], $c['importes']['pagado'],
            $c['importes']['pendiente_pago'], $c['importes']['remanente_compromisos']]);
        $this->assertStringContainsString('los anulados se conservan sin contar', $this->detalle('gastos'));
        $this->assertSame(2, Gasto::query()->count());
    }

    public function test_ejemplo_e_pagos_multiples_por_7000_sin_multiplicar_filas(): void
    {
        $this->autorizado('12000');
        $c1 = $this->compromisoActivo('7000');
        $c2 = $this->compromisoActivo('3000');
        $gasto = $this->gastoConfirmado('7000', $c1->id);
        foreach (['3000', '2500', '1500'] as $importe) {
            $this->pagoRegistrado($gasto, $importe);
        }
        $g2 = $this->gastoConfirmado('1000', $c2->id);
        $g3 = $this->gastoConfirmado('2000', $c2->id);
        $this->pagoRegistrado($g2, '400');

        $c = $this->conciliacion();
        // Cada magnitud coincide con su fuente M10.3/M10.4 (sin JOIN que duplique pagos por gasto o gastos por compromiso).
        $this->assertSame(app(GastosReales::class)->totalOrden($this->operacion->id), $c['importes']['gastado']);
        $this->assertSame(app(PagosRealizados::class)->totalOrden($this->operacion->id), $c['importes']['pagado']);
        $this->assertSame(app(PagosRealizados::class)->pendienteOrden($this->operacion->id), $c['importes']['pendiente_pago']);
        $this->assertSame(['10000.00', '7400.00', '2600.00', '10000.00', '0.00'], [$c['importes']['gastado'], $c['importes']['pagado'],
            $c['importes']['pendiente_pago'], $c['importes']['comprometido'], $c['importes']['remanente_compromisos']]);
        $this->assertStringContainsString($g3->codigo, $this->detalle('pagos'));
        $this->assertStringNotContainsString($gasto->codigo, $this->detalle('pagos'));
        $this->assertSame(['etiqueta' => 'Pagado frente al gasto', 'valor' => '74.00'], $c['indicadores'][2]);
    }

    public function test_ejemplo_f_varias_monedas_se_bloquean_sin_convertir(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('5000');
        $this->gastoConfirmado('1000', $compromiso->id);
        $this->catalogo('moneda', 'XXX', 'Otra moneda de prueba');
        $otra = Moneda::query()->where('codigo', 'XXX')->sole();
        // Registro heredado o importado con otra moneda (las Actions lo impiden): la conciliación no lo suma ni lo convierte.
        $base = Gasto::query()->firstOrFail();
        DB::table('gastos')->insert(collect($base->getAttributes())->except(['id', 'codigo', 'token_envio', 'token_ultima_edicion', 'huella_ultima_edicion',
            'editado_por_id', 'confirmado_por_id', 'confirmado_at', 'corrige_gasto_id'])->merge([
                'moneda_id' => $otra->id, 'importe' => '250.00', 'estado' => 'borrador', 'version' => 1, 'token_envio' => (string) Str::uuid(),
                'created_at' => now(), 'updated_at' => now()])->all());
        DB::table('gastos')->where('moneda_id', $otra->id)->update(['estado' => 'confirmado']);

        $c = $this->conciliacion();
        $this->assertSame('1000.00', $c['importes']['gastado']);
        $this->assertSame(['XXX' => ['gastado' => '250.00', 'pagado' => '0.00']], $c['otras_monedas']);
        $this->assertNull($c['importes']['desviacion']);
        $this->assertNull($c['importes']['desviacion_pct']);
        $this->assertSame(EstadoComprobacion::Bloqueado, $this->comprobacion('moneda'));
        $this->assertStringContainsString('No se suman ni se convierten', $this->detalle('moneda'));
        $this->assertSame(ResultadoConciliacion::Bloqueado, $c['resultado']);
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('Importes en otras monedas (no sumados ni convertidos)')->assertSee('XXX: gasto 250.00');
    }

    public function test_orden_sin_presupuesto_ni_movimientos_no_aplica_y_no_crea_presupuesto(): void
    {
        $c = $this->conciliacion();
        $this->assertFalse($c['aplica']);
        $this->assertSame(ResultadoConciliacion::NoAplica, $c['resultado']);
        $this->evaluarHttp()->assertSessionHasNoErrors();
        // B-08 (D-05 §3.6): «no aplica» exige la justificación del gestor (además del cierre técnico y la confirmación).
        $this->solicitarHttp()->assertSessionHasErrors('justificacion');
        $this->assertSame(0, Presupuesto::query()->count());
        $this->assertSame(0, CierreFinanciero::query()->count());
        $this->assertSame(ResultadoConciliacion::NoAplica, ConciliacionFinanciera::query()->sole()->resultado);
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('No aplica (sin presupuesto ni movimientos)')->assertSee('No se crea un presupuesto por cero');
        // La finalización sigue bloqueada: ausencia de gastos no es aprobación financiera.
        $this->assertSame(EstadoComprobacion::Pendiente, $this->comprobacion('autorizacion'));
        $this->assertSame(EstadoRequisito::Pendiente, app(ControlFinancieroOrden::class)->requisito($this->operacion->fresh())->estado);
    }

    public function test_contrato_del_proyecto_sin_compromiso_ni_gasto_no_desaparece_de_la_conciliacion(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '5000.00');
        $c = $this->conciliacion();
        $this->assertTrue($c['aplica']);
        $this->assertSame(ResultadoConciliacion::Bloqueado, $c['resultado']);
        $this->assertSame(EstadoComprobacion::Bloqueado, $this->comprobacion('presupuesto'));
        $this->assertSame(EstadoComprobacion::Bloqueado, $this->comprobacion('contratos'));
        $this->assertStringNotContainsString($contrato->codigo, $this->detalle('contratos'));
        $this->assertSame('0.00', $c['importes']['gastado']);
        $this->assertSame('0.00', $c['importes']['pagado']);
    }

    public function test_presupuesto_sin_aprobar_y_version_presentada_bloquean(): void
    {
        $this->presentado(['1000']);
        $this->assertSame(EstadoComprobacion::Bloqueado, $this->comprobacion('presupuesto'));
        $this->assertStringContainsString('presupuesto sin autorización', $this->detalle('presupuesto'));
        $this->assertNull($this->conciliacion()['importes']['desviacion_pct']);
        $this->decidir($this->sofia, 'aprobada')->assertSessionHasNoErrors();
        $this->assertSame(EstadoComprobacion::Correcto, $this->comprobacion('presupuesto'));
        $this->versionCon('1500', false);
        $this->assertSame(EstadoComprobacion::Bloqueado, $this->comprobacion('presupuesto'));
        $this->assertStringContainsString('presentada y pendiente de decisión', $this->detalle('presupuesto'));
        $this->assertSame('1000.00', $this->conciliacion()['importes']['autorizado']);
    }

    public function test_borradores_y_propuestos_quedan_pendientes_sin_contarse(): void
    {
        $this->autorizado('10000');
        $activo = $this->compromisoActivo('2000');
        $propuesto = $this->compromisoPropuesto('500');
        $gasto = $this->gastoConfirmado('2000', $activo->id);
        $this->borradorPago($gasto, '700');

        $c = $this->conciliacion();
        $this->assertSame(['2000.00', '0.00', '2000.00'], [$c['importes']['comprometido'], $c['importes']['pagado'], $c['importes']['pendiente_pago']]);
        $this->assertStringContainsString("Compromisos propuestos sin resolver ({$propuesto->codigo})", $this->detalle('compromisos'));
        $this->assertStringContainsString('pagos en borrador sin resolver', $this->detalle('pagos'));
        $this->assertSame(ResultadoConciliacion::Pendiente, $c['resultado']);
    }

    public function test_porcentajes_exactos_con_redondeo_definido(): void
    {
        $this->assertSame('-60.00', ConciliacionEconomica::porcentaje('-12000.00', '20000.00'));
        $this->assertSame('33.33', ConciliacionEconomica::porcentaje('1.00', '3.00'));
        $this->assertSame('66.67', ConciliacionEconomica::porcentaje('2.00', '3.00'));
        $this->assertSame('0.01', ConciliacionEconomica::porcentaje('0.01', '100.00'));
        $this->assertSame('0.00', ConciliacionEconomica::porcentaje('0.004', '100.00'));
        $this->assertNull(ConciliacionEconomica::porcentaje('10.00', '0.00'));
        $this->assertNull(ConciliacionEconomica::porcentaje('10.00', null));
    }

    public function test_flujo_completo_conciliado_solicitud_sin_confirmacion_y_finalizacion_bloqueada(): void
    {
        $this->ordenConciliable();
        $c = $this->conciliacion();
        $this->assertSame(ResultadoConciliacion::Conciliado, $c['resultado'], json_encode(array_map(fn ($x) => [$x['clave'], $x['estado']->value, $x['detalle']], $c['comprobaciones'])));
        $this->assertStringContainsString('No es un ahorro confirmado', $c['interpretacion']);
        $this->assertSame(EstadoComprobacion::Correcto, $this->comprobacion('tecnico'));

        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('Conciliado (pendiente de autorización)')->assertSee('Solicitar revisión del cierre</button>', false)
            ->assertSee('El cierre lo confirma un conciliador designado');
        $this->solicitarHttp(confirmar: false)->assertSessionHasErrors('confirmacion');
        $this->solicitarHttp()->assertSessionHasNoErrors();
        $cierre = CierreFinanciero::query()->sole();
        $this->assertSame([EstadoCierreFinanciero::PendienteAutorizacion, $this->operacion->id, $this->laura->id],
            [$cierre->estado, $cierre->abierta_operacion_id, $cierre->solicitado_por_id]);
        $this->assertMatchesRegularExpression('/^CFN-\d{4}-\d{6}$/', $cierre->codigo);
        $this->assertSame($c['huella'], $cierre->huella);
        $this->assertSame(ResultadoConciliacion::Conciliado, $cierre->conciliacion->resultado);
        $this->assertSame('8000.00', $cierre->conciliacion->gastado);

        // Una segunda solicitud sobre los mismos datos se rechaza.
        $this->solicitarHttp()->assertSessionHasErrors('cierre');
        $this->assertSame(1, CierreFinanciero::query()->count());

        // B-08: solo la conciliadora designada (Sofía) puede confirmar; ni el Administrador, ni la gestora que solicitó, ni el Auditor.
        $this->assertTrue(Gate::forUser($this->sofia)->allows('decidirCierreFinanciero', $this->operacion->fresh()));
        foreach ([$this->admin, $this->laura, $this->auditor, $this->otroSupervisor, $this->pedro] as $actor) {
            $this->assertFalse(Gate::forUser($actor)->allows('decidirCierreFinanciero', $this->operacion->fresh()));
        }
        $this->pasarA('finalizada')->assertSessionHasErrors('estado');
        $this->assertStringContainsString('espera la confirmación de un conciliador', (string) session('errors')->first('estado'));
        $this->assertSame(EstadoOperacion::EnRevision, $this->operacion->fresh()->estado);

        $acciones = DB::table('eventos_auditoria')->whereIn('entidad_tipo', ['conciliacion', 'cierre_financiero'])->orderBy('id')->pluck('accion')->all();
        $this->assertSame(['conciliacion.evaluada', 'cierre_financiero.solicitado'], $acciones);
        $bitacora = DB::table('eventos_auditoria')->whereIn('entidad_tipo', ['conciliacion', 'cierre_financiero'])->get()->toJson(JSON_UNESCAPED_UNICODE);
        foreach (['factura', 'constancia', 'TRF-', 'privado/', '.pdf', 'Laura', 'Servicio de montaje'] as $sensible) {
            $this->assertStringNotContainsString($sensible, $bitacora);
        }
    }

    public function test_cambio_economico_desactualiza_la_solicitud_en_la_transaccion_de_evaluacion(): void
    {
        $this->ordenConciliable();
        $this->solicitarHttp()->assertSessionHasNoErrors();
        $cierre = CierreFinanciero::query()->sole();

        // Un movimiento posterior (orden en revisión, no terminal) cambia la conciliación.
        $this->compromisoPropuesto('300');
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('Los datos económicos cambiaron desde la solicitud');
        $this->assertSame(EstadoCierreFinanciero::PendienteAutorizacion, $cierre->fresh()->estado);

        $this->evaluarHttp()->assertSessionHasNoErrors();
        $cierre->refresh();
        $foto = ConciliacionFinanciera::query()->latest('id')->firstOrFail();
        $this->assertSame([EstadoCierreFinanciero::Desactualizado, null, $foto->id], [$cierre->estado, $cierre->abierta_operacion_id, $cierre->conciliacion_posterior_id]);
        $this->assertSame(ResultadoConciliacion::Pendiente, $foto->resultado);
        $evento = DB::table('eventos_auditoria')->where('accion', 'conciliacion.desactualizada')->sole();
        $this->assertSame(['antes' => 'pendiente_autorizacion', 'despues' => 'desactualizado'], json_decode($evento->valores, true)['estado']);
        // Desactualizada es definitiva: no se retira ni vuelve a pendiente.
        $this->retirarHttp($cierre)->assertSessionHasErrors('cierre');
    }

    public function test_huella_distinta_a_la_consultada_rechaza_la_solicitud_sin_escribir(): void
    {
        $this->ordenConciliable();
        $vista = $this->conciliacion()['huella'];
        $this->compromisoPropuesto('300');
        $this->solicitarHttp(huella: $vista)->assertSessionHasErrors('huella');
        $this->assertSame(0, CierreFinanciero::query()->count());
        $this->assertSame(0, ConciliacionFinanciera::query()->count());
        $this->solicitarHttp(huella: str_repeat('z', 64))->assertSessionHasErrors('huella');
    }

    public function test_idempotencia_por_token_en_evaluar_solicitar_y_retirar(): void
    {
        $this->ordenConciliable();
        $t = (string) Str::uuid();
        $this->evaluarHttp(token: $t)->assertSessionHasNoErrors();
        $this->evaluarHttp(token: $t)->assertSessionHasNoErrors();
        $this->assertSame(1, ConciliacionFinanciera::query()->count());
        $this->evaluarHttp($this->sofia, $t)->assertSessionHasErrors('token_envio');

        $huella = $this->conciliacion()['huella'];
        $s = (string) Str::uuid();
        $this->solicitarHttp(huella: $huella, token: $s)->assertSessionHasNoErrors();
        $this->solicitarHttp(huella: $huella, token: $s)->assertSessionHasNoErrors();
        $this->assertSame(1, CierreFinanciero::query()->count());
        $this->solicitarHttp($this->sofia, $huella, $s)->assertSessionHasErrors('token_envio');
        $this->solicitarHttp(token: 'no-es-uuid')->assertSessionHasErrors('token_envio');

        $cierre = CierreFinanciero::query()->sole();
        $r = (string) Str::uuid();
        $this->retirarHttp($cierre, token: $r)->assertSessionHasNoErrors();
        $this->retirarHttp($cierre, token: $r)->assertSessionHasNoErrors();
        $this->retirarHttp($cierre)->assertSessionHasErrors('cierre');
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'cierre_financiero.retirado')->count());
        $this->assertSame([EstadoCierreFinanciero::Retirado, null, $this->laura->id], [$cierre->fresh()->estado, $cierre->fresh()->abierta_operacion_id, $cierre->fresh()->retirado_por_id]);

        // Retirada, puede registrarse una nueva solicitud; la anterior se conserva.
        $this->solicitarHttp()->assertSessionHasNoErrors();
        $this->assertSame(2, CierreFinanciero::query()->count());
        $this->assertSame(1, CierreFinanciero::query()->whereNotNull('abierta_operacion_id')->count());
    }

    public function test_alcance_por_rol_y_manipulacion_de_ids(): void
    {
        $this->ordenConciliable();
        $ruta = route('operaciones.conciliacion.show', $this->operacion);
        $this->actingAs($this->pedro)->get($ruta)->assertForbidden();
        $this->actingAs($this->otroOperador)->get($ruta)->assertForbidden();
        $this->actingAs($this->otroSupervisor)->get($ruta)->assertForbidden();
        $this->actingAs($this->auditor)->get($ruta)->assertOk()->assertSee('Consulta solamente')
            ->assertDontSee('Actualizar conciliación</button>', false)->assertDontSee('Solicitar revisión del cierre</button>', false);
        foreach ([$this->pedro, $this->auditor, $this->otroSupervisor] as $actor) {
            $this->evaluarHttp($actor)->assertForbidden();
            $this->solicitarHttp($actor)->assertForbidden();
        }
        $this->assertSame(0, ConciliacionFinanciera::query()->count());
        // El Administrador administra designaciones, pero no prepara decisiones financieras.
        $this->evaluarHttp($this->admin)->assertForbidden();
        $this->solicitarHttp($this->admin)->assertForbidden();
        $this->evaluarHttp($this->laura)->assertSessionHasNoErrors();
        $this->solicitarHttp($this->laura)->assertSessionHasNoErrors();
        $cierre = CierreFinanciero::query()->sole();
        $this->actingAs($this->admin)->get($ruta)->assertForbidden();
        $this->actingAs($this->auditor)->get($ruta)->assertOk()->assertDontSee('Retirar solicitud')->assertDontSee('Confirmar cierre');
        foreach ([$this->pedro, $this->auditor, $this->otroSupervisor] as $actor) {
            $this->retirarHttp($cierre, $actor)->assertForbidden();
        }

        // Una solicitud de otra orden responde 404 desde esta orden.
        $otra = $this->operacion->replicate(['codigo'])->fill([]);
        $otra->forceFill(['codigo' => 'OP-AJENA-1'])->save();
        $this->actingAs($this->laura)->post(route('operaciones.conciliacion.retirar', [$otra, $cierre->id]), ['token_envio' => (string) Str::uuid()])->assertNotFound();
        $this->assertSame(EstadoCierreFinanciero::PendienteAutorizacion, $cierre->fresh()->estado);
    }

    /**
     * D-24 (B-08, Etapa A): la cancelación registrada sustituye la conclusión técnica y la orden cancelada con registros
     * admite el cierre de cancelación. Antes se consultaba sin preparar (tratamiento pendiente de D-05).
     */
    public function test_orden_cancelada_admite_preparar_el_cierre_de_cancelacion(): void
    {
        $this->autorizado('1000');
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->assertSame(EstadoComprobacion::Correcto, $this->comprobacion('tecnico'));
        $this->assertStringContainsString('D-24', $this->detalle('tecnico'));
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()->assertSee('cierre de cancelación');
        $this->evaluarHttp()->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('operaciones.conciliacion.evaluar', $this->operacion), ['token_envio' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_ficha_de_la_orden_enlaza_la_conciliacion_solo_a_quien_consulta_presupuestos(): void
    {
        $this->autorizado('1000');
        $ruta = route('operaciones.conciliacion.show', $this->operacion);
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()->assertSee($ruta, false);
        $this->actingAs($this->pedro)->get(route('operaciones.show', $this->operacion))->assertOk()->assertDontSee($ruta, false);
        $this->actingAs($this->laura)->get($ruta)->assertOk()
            ->assertSeeInOrder(['Resumen económico de la orden', 'Comprobaciones de cierre', 'Incidencias por resolver', 'Solicitud de cierre financiero', 'Historial']);
    }
}
