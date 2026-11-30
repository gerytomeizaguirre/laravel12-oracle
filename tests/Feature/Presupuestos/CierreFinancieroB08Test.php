<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Enums\EstadoCierreFinanciero;
use App\Enums\EstadoGasto;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRequisito;
use App\Enums\FacultadEconomica;
use App\Models\CierreFinanciero;
use App\Models\CompromisoPresupuestario;
use App\Models\DesignacionEconomica;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\SolicitudPago;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/**
 * B-08 (D-05 §3.5, §3.6, §5): confirmación del cierre financiero por un conciliador designado e independiente, «no aplica»
 * justificado, bloqueo de movimientos posteriores y requisito financiero de la finalización M5. Incluye los ajustes de
 * participación de B-05 (comprobantes de gasto) y B-06 (editores del borrador de pago).
 */
class CierreFinancieroB08Test extends TestCase
{
    use ContextoConciliacion, RefreshDatabase;

    private User $marta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        Storage::fake('public');
        // Conciliadora independiente: no prepara, no confirma gastos del escenario ni autoriza pagos.
        $this->marta = User::factory()->rol('supervisor')->create(['name' => 'Marta Rivas']);
        $this->area->supervisores()->attach($this->marta->id);
        $this->procesoOrden->usuarios()->attach($this->marta, ['activo' => true]);
        $this->designar($this->marta, FacultadEconomica::Conciliador);
    }

    private function designar(User $usuario, FacultadEconomica $facultad): DesignacionEconomica
    {
        return app(GestionarDesignacionEconomica::class)->designar($this->admin, [
            'user_id' => $usuario->id, 'facultad' => $facultad->value, 'area_id' => $this->area->id,
            'proceso_id' => $this->procesoOrden->id, 'excepcional' => false,
            'vigente_desde' => now()->format('Y-m-d H:i:s'), 'motivo' => 'Designación explícita de la prueba B-08.',
        ]);
    }

    private function confirmarHttp(CierreFinanciero $cierre, ?User $actor = null, ?string $huella = null, ?string $token = null, bool $acepta = true, ?Operacion $orden = null): TestResponse
    {
        $orden ??= $this->operacion;

        return $this->actingAs($actor ?? $this->marta)->from(route('operaciones.conciliacion.show', $orden))
            ->post(route('operaciones.conciliacion.confirmar', [$orden, $cierre->id]), array_filter([
                'token_envio' => $token ?? (string) Str::uuid(), 'huella' => $huella ?? $cierre->huella,
                'confirmacion_cierre' => $acepta ? '1' : null,
            ]));
    }

    private function solicitudPendiente(): CierreFinanciero
    {
        $this->ordenConciliable();
        $this->solicitarHttp()->assertSessionHasNoErrors();
        $this->flushSession();

        return CierreFinanciero::query()->sole();
    }

    private function requisito(): EstadoRequisito
    {
        return app(ControlFinancieroOrden::class)->requisito($this->operacion->fresh())->estado;
    }

    public function test_conciliadora_independiente_confirma_y_habilita_la_finalizacion(): void
    {
        $cierre = $this->solicitudPendiente();
        $this->assertSame(EstadoRequisito::Pendiente, $this->requisito());
        $this->actingAs($this->marta)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('Confirmar cierre financiero')->assertDontSee('data-conciliador-incompatible', false);

        $this->confirmarHttp($cierre, acepta: false)->assertSessionHasErrors('confirmacion_cierre');
        $this->confirmarHttp($cierre)->assertSessionHasNoErrors();
        $cierre->refresh();
        $this->assertSame([EstadoCierreFinanciero::Confirmado, $this->marta->id, null, $this->operacion->id],
            [$cierre->estado, (int) $cierre->confirmado_por_id, $cierre->abierta_operacion_id, (int) $cierre->cerrada_operacion_id]);
        $this->assertNotNull($cierre->confirmado_at);
        $this->assertSame(EstadoRequisito::Cumplido, $this->requisito());

        $evento = DB::table('eventos_auditoria')->where('accion', 'cierre_financiero.confirmado')->sole();
        $this->assertSame([$this->marta->id, $cierre->id], [(int) $evento->actor_id, (int) $evento->entidad_id]);
        $this->assertStringContainsString('conciliado', (string) $evento->valores);

        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee("Cierre financiero {$cierre->codigo} confirmado")->assertDontSee('Solicitar revisión del cierre</button>', false);
        $this->pasarA('finalizada')->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::Finalizada, $this->operacion->fresh()->estado);
    }

    public function test_sin_facultad_o_con_participacion_incompatible_no_confirma(): void
    {
        $cierre = $this->solicitudPendiente();
        // Sin designación de conciliador: Administrador, gestora solicitante, Auditor, Operador y otro supervisor.
        foreach ([$this->admin, $this->laura, $this->auditor, $this->pedro, $this->otroSupervisor] as $actor) {
            $this->confirmarHttp($cierre, $actor)->assertForbidden();
        }
        // Sofía es conciliadora designada, pero autorizó el pago de la orden (D-05 §5).
        $this->actingAs($this->sofia)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('data-conciliador-incompatible', false)->assertDontSee('Confirmar cierre financiero');
        $this->confirmarHttp($cierre, $this->sofia)->assertSessionHasErrors('cierre');
        $this->assertStringContainsString('Autorizaste pagos', (string) session('errors')->first('cierre'));
        // Laura, aun designada conciliadora, no confirma el cierre que solicitó.
        $this->designar($this->laura, FacultadEconomica::Conciliador);
        $this->confirmarHttp($cierre, $this->laura)->assertSessionHasErrors('cierre');
        $this->assertStringContainsString('solicitaste', (string) session('errors')->first('cierre'));

        $this->assertSame(EstadoCierreFinanciero::PendienteAutorizacion, $cierre->fresh()->estado);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'cierre_financiero.confirmado')->count());
        $this->pasarA('finalizada')->assertSessionHasErrors('estado');
    }

    public function test_huella_vista_distinta_o_datos_cambiados_rechazan_sin_escribir(): void
    {
        $cierre = $this->solicitudPendiente();
        $this->confirmarHttp($cierre, huella: str_repeat('a', 64))->assertSessionHasErrors('huella');
        // Un movimiento posterior sin nueva evaluación: la Action recalcula con bloqueos y detecta el cambio.
        $this->compromisoPropuesto('300');
        $this->confirmarHttp($cierre)->assertSessionHasErrors('huella');
        $this->assertStringContainsString('cambiaron desde la solicitud', (string) session('errors')->first('huella'));
        $this->assertSame(EstadoCierreFinanciero::PendienteAutorizacion, $cierre->fresh()->estado);
        $this->assertNull($cierre->fresh()->confirmado_por_id);
    }

    public function test_reintento_con_el_mismo_token_es_idempotente(): void
    {
        $cierre = $this->solicitudPendiente();
        $token = (string) Str::uuid();
        $this->confirmarHttp($cierre, token: $token)->assertSessionHasNoErrors();
        $this->confirmarHttp($cierre, token: strtoupper($token))->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'cierre_financiero.confirmado')->count());
        // Otra decisión sobre un cierre ya confirmado se rechaza.
        $this->confirmarHttp($cierre)->assertSessionHasErrors('cierre');
    }

    public function test_cierre_confirmado_impide_nuevos_movimientos_pero_permite_consultar_y_evaluar(): void
    {
        $cierre = $this->solicitudPendiente();
        $this->confirmarHttp($cierre)->assertSessionHasNoErrors();
        $compromisos = CompromisoPresupuestario::query()->count();

        $this->registrarCompromiso('100')->assertSessionHasErrorsIn('compromiso', 'cierre');
        // D-20: el bloqueo remite ahora al procedimiento de reapertura (antes «sin procedimiento aprobado», D-05 §3.7).
        $this->assertStringContainsString('reapertura (D-20)', (string) session('errors')->getBag('compromiso')->first('cierre'));
        $this->solicitarHttp()->assertSessionHasErrors('cierre');
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.versiones.store', $this->operacion), ['token_envio' => (string) Str::uuid()])
            ->assertSessionHasErrors('cierre');
        $this->assertSame($compromisos, CompromisoPresupuestario::query()->count());
        $this->assertSame(1, CierreFinanciero::query()->count());

        $this->evaluarHttp()->assertSessionHasNoErrors();
        $this->assertSame(EstadoRequisito::Cumplido, $this->requisito());
    }

    public function test_no_aplica_exige_justificacion_cierre_tecnico_y_confirmacion_independiente(): void
    {
        $solicitar = fn (?string $justificacion) => $this->actingAs($this->laura)->from(route('operaciones.conciliacion.show', $this->operacion))
            ->post(route('operaciones.conciliacion.solicitar', $this->operacion), array_filter([
                'token_envio' => (string) Str::uuid(), 'huella' => $this->conciliacion()['huella'], 'confirmacion' => '1',
                'justificacion' => $justificacion,
            ]));
        $motivo = 'Orden atendida con personal propio y materiales en existencia; sin compras, contratos ni obligaciones.';

        $solicitar(null)->assertSessionHasErrors('justificacion');
        // A-1: solo espacios equivale a vacía; un texto breve no se rechaza por longitud (sin mínimo de 20 caracteres).
        $solicitar('   ')->assertSessionHasErrors('justificacion');
        $solicitar(str_repeat('a', 2001))->assertSessionHasErrors('justificacion');
        $solicitar('Muy corta')->assertSessionDoesntHaveErrors('justificacion');
        // Sin cierre técnico, la ausencia de movimientos no basta.
        $solicitar($motivo)->assertSessionHasErrors('cierre');
        $this->assertSame(0, CierreFinanciero::query()->count());

        $this->incidenciasResueltas();
        $this->concluirTecnicamente();
        $solicitar($motivo)->assertSessionHasNoErrors();
        $cierre = CierreFinanciero::query()->sole();
        $this->assertSame($motivo, $cierre->justificacion_no_aplica);
        $this->assertSame(EstadoRequisito::Pendiente, $this->requisito());
        $this->actingAs($this->marta)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('Justificación del «no aplica»')->assertSee($motivo);

        $this->confirmarHttp($cierre)->assertSessionHasNoErrors();
        $this->assertSame(EstadoCierreFinanciero::Confirmado, $cierre->fresh()->estado);
        $this->assertSame(EstadoRequisito::Cumplido, $this->requisito());
        $this->assertSame(0, DB::table('presupuestos')->count(), 'No se crea un presupuesto por cero.');
    }

    public function test_revocar_la_designacion_impide_confirmar(): void
    {
        $cierre = $this->solicitudPendiente();
        $designacion = DesignacionEconomica::query()->where('user_id', $this->marta->id)->sole();
        app(GestionarDesignacionEconomica::class)->revocar($this->admin, $designacion, 'Cambio de funciones de la conciliadora.');
        $this->confirmarHttp($cierre)->assertForbidden();
        $this->assertSame(EstadoCierreFinanciero::PendienteAutorizacion, $cierre->fresh()->estado);
    }

    public function test_cierre_de_otra_orden_no_se_confirma_por_su_url(): void
    {
        $cierre = $this->solicitudPendiente();
        $otra = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)->create(['proceso_id' => $this->procesoOrden->id]);
        $this->confirmarHttp($cierre, orden: $otra)->assertNotFound();
        $this->assertSame(EstadoCierreFinanciero::PendienteAutorizacion, $cierre->fresh()->estado);
    }

    public function test_la_base_rechaza_confirmaciones_inconsistentes_y_conserva_el_cierre(): void
    {
        $cierre = $this->solicitudPendiente();
        try {
            DB::table('cierres_financieros')->where('id', $cierre->id)->update(['estado' => 'confirmado', 'abierta_operacion_id' => null]);
            $this->fail('Una confirmación sin decisión registrada debe rechazarse.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('cierre financiero inconsistente', $e->getMessage());
        }
        $this->confirmarHttp($cierre)->assertSessionHasNoErrors();
        foreach ([['estado' => 'retirado', 'cerrada_operacion_id' => null], ['justificacion_no_aplica' => 'Texto agregado después del cierre.']] as $cambio) {
            try {
                DB::table('cierres_financieros')->where('id', $cierre->id)->update($cambio);
                $this->fail('Un cierre confirmado es inmutable.');
            } catch (QueryException $e) {
                $this->assertMatchesRegularExpression('/inmutable|inconsistente/', $e->getMessage());
            }
        }
        $migracion = require database_path('migrations/2028_02_01_000001_habilitar_cierre_financiero_b08.php');
        $this->expectException(RuntimeException::class);
        $migracion->down();
    }

    public function test_b05_quien_adjunta_comprobantes_no_confirma_el_gasto(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('1000');
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), [
            'concepto' => 'Servicio de montaje', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '600',
            'compromiso_presupuestario_id' => $compromiso->id, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $gasto = Gasto::query()->latest('id')->firstOrFail();
        // Sofía (gestora y conciliadora) adjunta el comprobante: participa en el expediente.
        $this->actingAs($this->sofia)->post(route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'factura',
            'archivo' => UploadedFile::fake()->createWithContent('factura.pdf', '%PDF-1.4 factura '.Str::uuid()),
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->sofia)->get(route('operaciones.presupuesto.gastos.show', [$this->operacion, $gasto]))->assertOk()
            ->assertDontSee(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]), false);
        $confirmar = fn (User $actor) => $this->actingAs($actor)->post(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'version' => $gasto->fresh()->version,
        ]);
        $confirmar($this->sofia)->assertSessionHasErrors('estado');
        $this->assertStringContainsString('adjuntó sus comprobantes', (string) session('errors')->first('estado'));
        $this->assertSame(EstadoGasto::Borrador, $gasto->fresh()->estado);

        $confirmar($this->marta)->assertSessionHasNoErrors();
        $this->assertSame(EstadoGasto::Confirmado, $gasto->fresh()->estado);
    }

    public function test_b06_quien_edita_el_borrador_de_pago_no_lo_autoriza(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $pago = $this->borradorPago($gasto, '500');
        // Sofía (gestora y aprobadora) edita el borrador preparado por Laura.
        $this->actingAs($this->sofia)->put(route('operaciones.presupuesto.pagos.update', [$this->operacion, $pago]), [
            'gasto_id' => $gasto->id, 'importe' => '400', 'fecha_pago' => Operacion::hoy(), 'metodo' => 'transferencia',
            'referencia' => 'TRF-EDITADA', 'token_envio' => (string) Str::uuid(), 'version' => $pago->fresh()->version,
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.pagos.solicitar', [$this->operacion, $pago]), [
            'token_envio' => (string) Str::uuid(), 'version' => $pago->fresh()->version,
        ])->assertSessionHasNoErrors();
        $solicitud = SolicitudPago::query()->where('abierta_pago_id', $pago->id)->sole();
        $autorizar = fn (User $actor) => $this->actingAs($actor)->post(route('operaciones.presupuesto.pagos.autorizar', [$this->operacion, $pago, $solicitud]), [
            'token_envio' => (string) Str::uuid(),
        ]);
        $this->actingAs($this->sofia)->get(route('operaciones.presupuesto.pagos.show', [$this->operacion, $pago]))->assertOk()
            ->assertDontSee(route('operaciones.presupuesto.pagos.autorizar', [$this->operacion, $pago, $solicitud]), false);
        $autorizar($this->sofia)->assertSessionHasErrors('solicitud');
        $this->assertStringContainsString('editó el pago', (string) session('errors')->first('solicitud'));
        $this->assertSame('solicitada', $solicitud->fresh()->estado);

        $this->designar($this->marta, FacultadEconomica::Aprobador);
        $autorizar($this->marta)->assertSessionHasNoErrors();
        $this->assertSame('autorizada', $solicitud->fresh()->estado);
    }

    private function devolverHttp(CierreFinanciero $cierre, ?User $actor = null, ?string $motivo = 'Falta el acta de recepción del servicio.', ?string $token = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->marta)->from(route('operaciones.conciliacion.show', $this->operacion))
            ->post(route('operaciones.conciliacion.devolver', [$this->operacion, $cierre->id]), array_filter([
                'token_envio' => $token ?? (string) Str::uuid(), 'motivo_devolucion' => $motivo,
            ], fn ($v) => $v !== null));
    }

    public function test_d19_conciliadora_devuelve_con_motivo_y_el_gestor_puede_solicitar_de_nuevo(): void
    {
        $cierre = $this->solicitudPendiente();
        $this->actingAs($this->marta)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('Devolver solicitud')->assertSee('data-devolver-cierre', false);
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()->assertDontSee('data-devolver-cierre', false);

        $this->devolverHttp($cierre, motivo: null)->assertSessionHasErrors('motivo_devolucion');
        $this->devolverHttp($cierre, motivo: '    ')->assertSessionHasErrors('motivo_devolucion');
        $this->devolverHttp($cierre, motivo: str_repeat('x', 2001))->assertSessionHasErrors('motivo_devolucion');
        $this->assertSame(EstadoCierreFinanciero::PendienteAutorizacion, $cierre->fresh()->estado);

        $token = (string) Str::uuid();
        $this->devolverHttp($cierre, token: $token)->assertSessionHasNoErrors();
        $this->devolverHttp($cierre, token: strtoupper($token))->assertSessionHasNoErrors();
        $this->devolverHttp($cierre, motivo: 'Otro motivo distinto', token: $token)->assertSessionHasErrors('token_envio');
        $cierre->refresh();
        $this->assertSame([EstadoCierreFinanciero::Devuelto, null, $this->marta->id, 'Falta el acta de recepción del servicio.', null],
            [$cierre->estado, $cierre->abierta_operacion_id, (int) $cierre->devuelto_por_id, $cierre->motivo_devolucion, $cierre->confirmado_por_id]);
        $eventos = DB::table('eventos_auditoria')->where('accion', 'cierre_financiero.devuelto')->get();
        $this->assertCount(1, $eventos);
        $this->assertStringNotContainsString('acta de recepci', json_encode($eventos->first(), JSON_UNESCAPED_UNICODE));
        // Sin efecto económico ni rechazo definitivo: el requisito sigue pendiente y puede presentarse otra solicitud.
        $this->assertSame(EstadoRequisito::Pendiente, $this->requisito());
        $this->devolverHttp($cierre)->assertSessionHasErrors('cierre');
        $this->confirmarHttp($cierre)->assertSessionHasErrors('cierre');
        $this->solicitarHttp()->assertSessionHasNoErrors();
        $this->assertSame(2, CierreFinanciero::query()->count());
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('Devuelta por Marta Rivas')->assertSee('Falta el acta de recepción del servicio.');
    }

    public function test_d19_sin_facultad_solicitante_o_autorizador_de_pagos_no_devuelven(): void
    {
        $cierre = $this->solicitudPendiente();
        foreach ([$this->admin, $this->laura, $this->auditor, $this->pedro, $this->otroSupervisor] as $actor) {
            $this->devolverHttp($cierre, $actor)->assertForbidden();
        }
        $this->devolverHttp($cierre, $this->sofia)->assertSessionHasErrors('cierre');
        $this->assertStringContainsString('Autorizaste pagos', (string) session('errors')->first('cierre'));
        $this->designar($this->laura, FacultadEconomica::Conciliador);
        $this->devolverHttp($cierre, $this->laura)->assertSessionHasErrors('cierre');
        $this->assertStringContainsString('solicitaste', (string) session('errors')->first('cierre'));
        // Un cierre de otra orden no se resuelve por su URL.
        $otra = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)->create(['proceso_id' => $this->procesoOrden->id]);
        $this->actingAs($this->marta)->post(route('operaciones.conciliacion.devolver', [$otra, $cierre->id]), [
            'token_envio' => (string) Str::uuid(), 'motivo_devolucion' => 'URL ajena',
        ])->assertNotFound();
        $designacion = DesignacionEconomica::query()->where('user_id', $this->marta->id)->sole();
        app(GestionarDesignacionEconomica::class)->revocar($this->admin, $designacion, 'Cambio de funciones de la conciliadora.');
        $this->devolverHttp($cierre)->assertForbidden();
        $this->assertSame(EstadoCierreFinanciero::PendienteAutorizacion, $cierre->fresh()->estado);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'cierre_financiero.devuelto')->count());
    }

    public function test_d19_un_cierre_confirmado_no_se_devuelve_y_la_base_exige_datos_coherentes(): void
    {
        $cierre = $this->solicitudPendiente();
        foreach ([['estado' => 'devuelto', 'abierta_operacion_id' => null],
            ['estado' => 'devuelto', 'abierta_operacion_id' => null, 'devuelto_por_id' => $this->laura->id, 'devuelto_at' => now(),
                'motivo_devolucion' => 'Autodevolución', 'token_devolucion' => (string) Str::uuid()]] as $cambio) {
            try {
                DB::table('cierres_financieros')->where('id', $cierre->id)->update($cambio);
                $this->fail('Una devolución incompleta o del propio solicitante debe rechazarse.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('cierre financiero inconsistente', $e->getMessage());
            }
        }
        $this->devolverHttp($cierre)->assertSessionHasNoErrors();
        try {
            DB::table('cierres_financieros')->where('id', $cierre->id)->update(['motivo_devolucion' => 'Texto reescrito']);
            $this->fail('Una devolución registrada es inmutable.');
        } catch (QueryException $e) {
            $this->assertMatchesRegularExpression('/inmutable|inconsistente/', $e->getMessage());
        }

        $this->solicitarHttp()->assertSessionHasNoErrors();
        $nueva = CierreFinanciero::query()->latest('id')->firstOrFail();
        $this->confirmarHttp($nueva)->assertSessionHasNoErrors();
        $this->devolverHttp($nueva)->assertSessionHasErrors('cierre');
        $this->assertSame(EstadoCierreFinanciero::Confirmado, $nueva->fresh()->estado);
    }
}
