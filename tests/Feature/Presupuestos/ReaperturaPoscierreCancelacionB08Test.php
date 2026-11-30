<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\GestionAjustesPoscierre;
use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Actions\Presupuestos\GestionCorreccionesPago;
use App\Actions\Presupuestos\GestionReaperturaCierre;
use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Enums\EstadoCierreFinanciero;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoPago;
use App\Enums\EstadoRequisito;
use App\Enums\FacultadEconomica;
use App\Models\AjustePoscierre;
use App\Models\CierreFinanciero;
use App\Models\CompromisoPresupuestario;
use App\Models\DesignacionEconomica;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\ReaperturaCierreFinanciero;
use App\Models\User;
use App\Support\Presupuestos\DecisionesFinancieras;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\ResolverFiltrosReporte;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Feature\Reportes\LecturaDocumentos;
use Tests\TestCase;

/**
 * B-08, Fase 6 Etapa A: reapertura del cierre financiero (D-20) con separación de funciones (D-21), ajustes posteriores
 * al cierre (D-22) bloqueados hasta ratificar la facultad (D-23), cierre de cancelación (D-24) y detección de la orden
 * cancelada sin registros (D-25), sin exención.
 */
class ReaperturaPoscierreCancelacionB08Test extends TestCase
{
    use ContextoConciliacion, LecturaDocumentos, RefreshDatabase;

    private User $marta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        Storage::fake('public');
        // Marta concilia y confirma el cierre; Sofía es otra conciliadora designada (y aprobadora del escenario).
        $this->marta = $this->supervisorDesignado('Marta Rivas', FacultadEconomica::Conciliador);
    }

    private function supervisorDesignado(string $nombre, FacultadEconomica $facultad, array $cambios = []): User
    {
        $usuario = User::factory()->rol('supervisor')->create(['name' => $nombre]);
        $this->area->supervisores()->attach($usuario->id);
        $this->procesoOrden->usuarios()->attach($usuario, ['activo' => true]);
        $this->designar($usuario, $facultad, $cambios);

        return $usuario;
    }

    private function designar(User $usuario, FacultadEconomica $facultad, array $cambios = []): DesignacionEconomica
    {
        return app(GestionarDesignacionEconomica::class)->designar($this->admin, $cambios + [
            'user_id' => $usuario->id, 'facultad' => $facultad->value, 'area_id' => $this->area->id,
            'proceso_id' => $this->procesoOrden->id, 'excepcional' => false,
            'vigente_desde' => now()->format('Y-m-d H:i:s'), 'motivo' => 'Designación explícita de la prueba B-08 Etapa A.',
        ]);
    }

    private function archivo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('constancia.pdf', '%PDF-1.4 constancia '.Str::uuid());
    }

    private function cierreConfirmado(): CierreFinanciero
    {
        $this->ordenConciliable();
        $this->solicitarHttp()->assertSessionHasNoErrors();
        $cierre = CierreFinanciero::query()->sole();
        $this->confirmarHttp($cierre)->assertSessionHasNoErrors();
        $this->flushSession();

        return $cierre->fresh();
    }

    private function confirmarHttp(CierreFinanciero $cierre, ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->marta)->from(route('operaciones.conciliacion.show', $this->operacion))
            ->post(route('operaciones.conciliacion.confirmar', [$this->operacion, $cierre->id]), [
                'token_envio' => (string) Str::uuid(), 'huella' => $cierre->fresh()->huella, 'confirmacion_cierre' => '1',
            ]);
    }

    private function solicitarReapertura(CierreFinanciero $cierre, ?User $actor = null, ?string $token = null, ?UploadedFile $archivo = null, string $motivo = 'Factura del proveedor emitida con importe erróneo'): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.conciliacion.show', $this->operacion))
            ->post(route('operaciones.conciliacion.reaperturas.store', [$this->operacion, $cierre->id]), [
                'token_envio' => $token ?? (string) Str::uuid(), 'motivo_reapertura' => $motivo, 'archivo' => $archivo ?? $this->archivo(),
            ]);
    }

    private function autorizarReapertura(ReaperturaCierreFinanciero $reapertura, User $actor, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor)->from(route('operaciones.conciliacion.show', $this->operacion))
            ->post(route('operaciones.conciliacion.reaperturas.autorizar', [$this->operacion, $reapertura->id]), [
                'token_envio' => $token ?? (string) Str::uuid(), 'confirmacion_reapertura' => '1',
            ]);
    }

    private function requisito(): EstadoRequisito
    {
        return app(ControlFinancieroOrden::class)->requisito($this->operacion->fresh())->estado;
    }

    private function reaperturaSolicitada(CierreFinanciero $cierre): ReaperturaCierreFinanciero
    {
        $this->solicitarReapertura($cierre)->assertSessionHasNoErrors();
        $this->flushSession();

        return ReaperturaCierreFinanciero::query()->latest('id')->firstOrFail();
    }

    private function habilitarD23(): void
    {
        config(['decisiones_financieras.d23_facultad_ajuste_poscierre' => 'conciliador']);
    }

    /** El acto ordinario de B-06 no procede en la orden terminal (sin ajuste autorizado para él). */
    private function assertAnulacionRechazada(Pago $pago, string $mensaje): void
    {
        try {
            app(GestionCorreccionesPago::class)->solicitarAnulacion($this->laura, $this->operacion->fresh(), $pago->id, 'Transferencia devuelta', $this->archivo(), (string) Str::uuid());
            $this->fail($mensaje);
        } catch (ValidationException|AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    // ------------------------------------------------------------------ D-20 / D-21: reapertura

    public function test_reapertura_autorizada_conserva_el_cierre_y_abre_un_nuevo_ciclo(): void
    {
        $cierre = $this->cierreConfirmado();
        $antes = $cierre->only(['estado', 'huella', 'huella_decision', 'confirmado_por_id', 'confirmado_at', 'ciclo', 'tipo']);
        $this->assertSame(EstadoRequisito::Cumplido, $this->requisito());

        $reapertura = $this->reaperturaSolicitada($cierre);
        $this->assertSame([ReaperturaCierreFinanciero::SOLICITADA, $this->laura->id], [$reapertura->estado, (int) $reapertura->solicitado_por_id]);
        $this->assertNotNull($reapertura->evidencia);
        $this->assertMatchesRegularExpression('/^RCF-\d{4}-\d{6}$/', $reapertura->codigo);
        // Pendiente de decisión: el cierre sigue vigente pero no habilita la finalización.
        $this->assertTrue($cierre->fresh()->vigente());
        $this->assertNotSame(EstadoRequisito::Cumplido, $this->requisito());
        $this->pasarA('finalizada')->assertSessionHasErrors('estado');

        // Solicitante y confirmadora (regla protectora provisional D-21) no deciden; el gestor sin facultad recibe 403.
        $this->autorizarReapertura($reapertura, $this->laura)->assertForbidden();
        $this->autorizarReapertura($reapertura, $this->marta)->assertSessionHasErrors('reapertura');
        $this->assertStringContainsString('D-21', (string) session('errors')->first('reapertura'));
        $this->assertSame(ReaperturaCierreFinanciero::SOLICITADA, $reapertura->fresh()->estado);

        $token = (string) Str::uuid();
        $this->autorizarReapertura($reapertura, $this->sofia, $token)->assertSessionHasNoErrors();
        $this->autorizarReapertura($reapertura, $this->sofia, $token)->assertSessionHasNoErrors();
        $reapertura->refresh();
        $this->assertSame([ReaperturaCierreFinanciero::AUTORIZADA, $this->sofia->id, $cierre->id, true],
            [$reapertura->estado, (int) $reapertura->decidido_por_id, (int) $reapertura->reabierto_cierre_id, (bool) $reapertura->excluye_confirmador]);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'cierre_financiero.reabierto')->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'cierre_financiero.reapertura_solicitada')->count());

        // Historia íntegra: el cierre original conserva todos sus datos, pero ya no es vigente.
        $cierre->refresh();
        $this->assertEquals($antes, $cierre->only(array_keys($antes)));
        $this->assertSame(EstadoCierreFinanciero::Confirmado, $cierre->estado);
        $this->assertFalse($cierre->vigente());
        $this->assertNull(CierreFinanciero::vigenteDe($this->operacion->id));
        $this->assertSame(1, CierreFinanciero::cicloActual($this->operacion->id));
        $this->assertSame(EstadoRequisito::Pendiente, $this->requisito());
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()->assertSee('data-reabierto', false);

        // Nuevo ciclo de conciliación (los movimientos readmitidos se comprueban en otra prueba).
        $this->solicitarHttp()->assertSessionHasNoErrors();
        $nuevo = CierreFinanciero::query()->latest('id')->firstOrFail();
        $this->assertSame([1, CierreFinanciero::ORDINARIO], [(int) $nuevo->ciclo, $nuevo->tipo]);
        $this->confirmarHttp($nuevo)->assertSessionHasNoErrors();
        $this->assertSame($nuevo->id, CierreFinanciero::vigenteDe($this->operacion->id)?->id);
        $this->assertSame(EstadoRequisito::Cumplido, $this->requisito());
        $this->assertSame(2, CierreFinanciero::query()->where('estado', EstadoCierreFinanciero::Confirmado->value)->count());
    }

    public function test_tras_la_reapertura_la_orden_vuelve_a_admitir_movimientos(): void
    {
        $cierre = $this->cierreConfirmado();
        $this->registrarCompromiso('100')->assertSessionHasErrorsIn('compromiso', 'cierre');
        $this->flushSession();
        $reapertura = $this->reaperturaSolicitada($cierre);
        // Mientras la reapertura está pendiente, el cierre sigue vigente y bloquea movimientos.
        $this->registrarCompromiso('100')->assertSessionHasErrorsIn('compromiso', 'cierre');
        $this->flushSession();
        $this->autorizarReapertura($reapertura, $this->sofia)->assertSessionHasNoErrors();
        $compromisos = CompromisoPresupuestario::query()->count();
        $this->registrarCompromiso('100')->assertSessionHasNoErrors();
        $this->assertSame($compromisos + 1, CompromisoPresupuestario::query()->count());
        // El compromiso propuesto sin resolver impide el nuevo cierre hasta conciliarlo.
        $this->flushSession();
        $this->solicitarHttp()->assertSessionHasErrors('cierre');
    }

    public function test_d21_ratificada_sin_exclusion_permite_al_confirmador_pero_nunca_al_solicitante(): void
    {
        config(['decisiones_financieras.d21_excluir_confirmador' => false]);
        $this->assertFalse(DecisionesFinancieras::d21Pendiente());
        $cierre = $this->cierreConfirmado();
        // Marta, además de conciliadora, solicita como gestora: no decide su propia solicitud.
        $this->designar($this->marta, FacultadEconomica::Gestor);
        $this->solicitarReapertura($cierre, $this->marta)->assertSessionHasNoErrors();
        $propia = ReaperturaCierreFinanciero::query()->sole();
        $this->autorizarReapertura($propia, $this->marta)->assertSessionHasErrors('reapertura');
        $this->actingAs($this->laura)->post(route('operaciones.conciliacion.reaperturas.retirar', [$this->operacion, $propia->id]), ['token_envio' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
        $this->assertSame(ReaperturaCierreFinanciero::RETIRADA, $propia->fresh()->estado);

        $reapertura = $this->reaperturaSolicitada($cierre);
        $this->autorizarReapertura($reapertura, $this->marta)->assertSessionHasNoErrors();
        $this->assertSame([ReaperturaCierreFinanciero::AUTORIZADA, false], [$reapertura->fresh()->estado, (bool) $reapertura->fresh()->excluye_confirmador]);
    }

    public function test_solicitud_idempotente_denegacion_motivada_y_retiro_conservan_el_cierre_vigente(): void
    {
        $cierre = $this->cierreConfirmado();
        $token = (string) Str::uuid();
        $archivo = $this->archivo();
        $this->solicitarReapertura($cierre, token: $token, archivo: $archivo)->assertSessionHasNoErrors();
        $this->solicitarReapertura($cierre, token: $token, archivo: $archivo)->assertSessionHasNoErrors();
        $this->assertSame(1, ReaperturaCierreFinanciero::query()->count());
        // Mismo token con otros datos o una segunda solicitud abierta se rechazan.
        $this->solicitarReapertura($cierre, token: $token, motivo: 'Otro motivo distinto del original')->assertSessionHasErrors('token_envio');
        $this->solicitarReapertura($cierre)->assertSessionHasErrors('motivo_reapertura');
        $reapertura = ReaperturaCierreFinanciero::query()->sole();

        $denegar = fn (?string $motivo) => $this->actingAs($this->sofia)->from(route('operaciones.conciliacion.show', $this->operacion))
            ->post(route('operaciones.conciliacion.reaperturas.denegar', [$this->operacion, $reapertura->id]), array_filter(['token_envio' => (string) Str::uuid(), 'motivo_decision' => $motivo]));
        $denegar(null)->assertSessionHasErrors('motivo_decision');
        $denegar('La evidencia no acredita el error alegado')->assertSessionHasNoErrors();
        $this->assertSame(ReaperturaCierreFinanciero::DENEGADA, $reapertura->fresh()->estado);
        $this->assertTrue($cierre->fresh()->vigente());
        $this->assertSame(EstadoRequisito::Cumplido, $this->requisito());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'cierre_financiero.reapertura_denegada')->count());

        // Una nueva solicitud no reutiliza la evidencia de otra reapertura de ese cierre; puede retirarse sin decidir.
        $this->solicitarReapertura($cierre, archivo: $archivo)->assertSessionHasErrors('archivo');
        $nueva = $this->reaperturaSolicitada($cierre);
        $this->actingAs($this->laura)->post(route('operaciones.conciliacion.reaperturas.retirar', [$this->operacion, $nueva->id]), ['token_envio' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
        $this->assertSame(ReaperturaCierreFinanciero::RETIRADA, $nueva->fresh()->estado);
        $this->autorizarReapertura($nueva, $this->sofia)->assertSessionHasErrors('reapertura');
        $this->assertTrue($cierre->fresh()->vigente());
        $this->assertSame(2, ReaperturaCierreFinanciero::query()->count());
    }

    public function test_orden_finalizada_no_se_reabre(): void
    {
        $cierre = $this->cierreConfirmado();
        $this->pasarA('finalizada')->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::Finalizada, $this->operacion->fresh()->estado);

        // La facultad de gestor se limita a órdenes no terminales: 403 por HTTP y rechazo en la Action.
        $this->solicitarReapertura($cierre)->assertForbidden();
        try {
            app(GestionReaperturaCierre::class)->solicitar($this->laura, $this->operacion->fresh(), $cierre->id, 'Reapertura de una orden finalizada', $this->archivo(), (string) Str::uuid());
            $this->fail('Una orden finalizada no se reabre.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('no se reabre', $e->errors()['reapertura'][0]);
        }
        $this->assertSame(0, ReaperturaCierreFinanciero::query()->count());
        $this->assertTrue($cierre->fresh()->vigente());
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertDontSee('data-solicitar-reapertura', false);
    }

    public function test_roles_sin_facultad_ids_ajenos_y_consulta_del_auditor(): void
    {
        $cierre = $this->cierreConfirmado();
        foreach ([$this->pedro, $this->auditor, $this->admin, $this->marta] as $actor) {
            $this->solicitarReapertura($cierre, $actor)->assertForbidden();
        }
        $this->assertSame(0, ReaperturaCierreFinanciero::query()->count());
        $this->actingAs($this->auditor)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertDontSee('data-solicitar-reapertura', false);
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('data-solicitar-reapertura', false);

        // IDs inexistentes o ajenos a la orden: 404, sin escritura.
        $this->actingAs($this->laura)->post(route('operaciones.conciliacion.reaperturas.store', [$this->operacion, 999999]), [
            'token_envio' => (string) Str::uuid(), 'motivo_reapertura' => 'Cierre que no pertenece a la orden', 'archivo' => $this->archivo()])->assertNotFound();
        $reapertura = $this->reaperturaSolicitada($cierre);
        foreach ([$this->pedro, $this->auditor, $this->admin] as $actor) {
            $this->autorizarReapertura($reapertura, $actor)->assertForbidden();
        }
        $this->actingAs($this->sofia)->post(route('operaciones.conciliacion.reaperturas.autorizar', [$this->operacion, 999999]), [
            'token_envio' => (string) Str::uuid(), 'confirmacion_reapertura' => '1'])->assertNotFound();
        $this->assertSame(ReaperturaCierreFinanciero::SOLICITADA, $reapertura->fresh()->estado);
    }

    public function test_designacion_revocada_o_vencida_no_autoriza_la_reapertura(): void
    {
        $cierre = $this->cierreConfirmado();
        $reapertura = $this->reaperturaSolicitada($cierre);
        $designacion = DesignacionEconomica::query()->where('user_id', $this->sofia->id)->where('facultad', FacultadEconomica::Conciliador->value)->sole();
        app(GestionarDesignacionEconomica::class)->revocar($this->admin, $designacion, 'Fin del encargo de conciliación de la prueba.');
        $this->autorizarReapertura($reapertura, $this->sofia)->assertForbidden();

        $temporal = $this->supervisorDesignado('Víctor Temporal', FacultadEconomica::Conciliador, ['vigente_hasta' => now()->addHour()->format('Y-m-d H:i:s')]);
        $this->travel(2)->hours();
        $this->autorizarReapertura($reapertura, $temporal)->assertForbidden();
        $this->travelBack();
        $this->assertSame(ReaperturaCierreFinanciero::SOLICITADA, $reapertura->fresh()->estado);
        $this->assertTrue($cierre->fresh()->vigente());

        // Una designación vigente e independiente sí decide.
        $vigente = $this->supervisorDesignado('Vera Vigente', FacultadEconomica::Conciliador);
        $this->autorizarReapertura($reapertura, $vigente)->assertSessionHasNoErrors();
        $this->assertSame(ReaperturaCierreFinanciero::AUTORIZADA, $reapertura->fresh()->estado);
    }

    public function test_la_base_de_datos_protege_historia_vigencia_y_tipo(): void
    {
        $cierre = $this->cierreConfirmado();
        $reapertura = $this->reaperturaSolicitada($cierre);
        $intentos = [
            'tipo inmutable' => fn () => DB::table('cierres_financieros')->where('id', $cierre->id)->update(['tipo' => CierreFinanciero::CANCELACION]),
            'ciclo inmutable' => fn () => DB::table('cierres_financieros')->where('id', $cierre->id)->update(['ciclo' => 5]),
            'reapertura sin borrado' => fn () => DB::table('reaperturas_cierre_financiero')->where('id', $reapertura->id)->delete(),
            'alta fuera de estado' => fn () => DB::table('reaperturas_cierre_financiero')->insert([
                'operacion_id' => $this->operacion->id, 'cierre_financiero_id' => $cierre->id, 'motivo' => 'Alta directa', 'huella' => str_repeat('a', 64),
                'estado' => ReaperturaCierreFinanciero::AUTORIZADA, 'solicitado_por_id' => $this->laura->id, 'solicitado_at' => now(),
                'token_envio' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]),
            'cancelación en orden no cancelada' => fn () => DB::table('cierres_financieros')->insert(array_merge(
                collect(DB::table('cierres_financieros')->where('id', $cierre->id)->first())->except(['id', 'codigo'])->all(),
                ['tipo' => CierreFinanciero::CANCELACION, 'estado' => EstadoCierreFinanciero::PendienteAutorizacion->value, 'token_envio' => (string) Str::uuid()])),
        ];
        foreach ($intentos as $caso => $intento) {
            try {
                $intento();
                $this->fail("La base de datos admitió: {$caso}.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([0, CierreFinanciero::ORDINARIO], [(int) $cierre->fresh()->ciclo, $cierre->fresh()->tipo]);
        $this->assertSame(1, ReaperturaCierreFinanciero::query()->count());
    }

    public function test_la_migracion_no_se_revierte_con_reaperturas_registradas(): void
    {
        $this->reaperturaSolicitada($this->cierreConfirmado());
        $migracion = require database_path('migrations/2028_04_01_000001_habilitar_reapertura_poscierre_cancelacion_b08.php');
        $this->expectException(RuntimeException::class);
        $migracion->down();
    }

    // ------------------------------------------------------------------ D-22 / D-23: ajustes poscierre

    public function test_ajustes_poscierre_bloqueados_mientras_d23_no_se_ratifique(): void
    {
        $cierre = $this->cierreConfirmado();
        $this->pasarA('finalizada')->assertSessionHasNoErrors();
        $pago = Pago::query()->sole();
        $this->assertNull(DecisionesFinancieras::facultadAjustePoscierre());

        foreach ([$this->laura, $this->sofia, $this->marta, $this->admin] as $actor) {
            $this->actingAs($actor)->post(route('operaciones.conciliacion.ajustes.store', $this->operacion), [
                'token_envio' => (string) Str::uuid(), 'acto' => AjustePoscierre::ANULACION_PAGO, 'objetivo_id' => $pago->id,
                'motivo_ajuste' => 'Transferencia devuelta por el banco', 'archivo' => $this->archivo()])->assertForbidden();
        }
        try {
            app(GestionAjustesPoscierre::class)->solicitar($this->laura, $this->operacion->fresh(), AjustePoscierre::ANULACION_PAGO, $pago->id,
                'Transferencia devuelta por el banco', $this->archivo(), (string) Str::uuid());
            $this->fail('El ajuste debía estar bloqueado por D-23.');
        } catch (ValidationException $e) {
            $this->assertSame(DecisionesFinancieras::MOTIVO_D23, $e->errors()['ajuste'][0]);
        }
        // Tampoco se corrige el pago por el circuito ordinario en la orden finalizada.
        $this->assertAnulacionRechazada($pago, 'La anulación ordinaria no procede en una orden finalizada.');
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()->assertSee('data-ajustes-bloqueados', false);
        $this->assertSame([0, EstadoPago::Registrado], [AjustePoscierre::query()->count(), $pago->fresh()->estado]);
        $this->assertTrue($cierre->fresh()->vigente());
    }

    public function test_con_d23_configurada_el_ajuste_se_autoriza_aparte_y_aplica_por_el_circuito_b06(): void
    {
        $this->habilitarD23();
        $cierre = $this->cierreConfirmado();
        $antes = $cierre->only(['huella', 'huella_decision', 'estado', 'ciclo']);
        $this->pasarA('finalizada')->assertSessionHasNoErrors();
        $pago = Pago::query()->sole();
        $rebeca = $this->revisoraAnulaciones();
        $tomas = $this->supervisorDesignado('Tomás Aprobador', FacultadEconomica::Aprobador);
        $ajustes = app(GestionAjustesPoscierre::class);

        // Sin ajuste autorizado, el acto B-06 sigue bloqueado en la orden finalizada.
        $this->assertAnulacionRechazada($pago, 'Sin ajuste autorizado no hay anulación poscierre.');

        $token = (string) Str::uuid();
        $archivo = $this->archivo();
        $ajuste = $ajustes->solicitar($this->laura, $this->operacion->fresh(), AjustePoscierre::ANULACION_PAGO, $pago->id, 'Transferencia devuelta por el banco', $archivo, $token);
        $this->assertSame($ajuste->id, $ajustes->solicitar($this->laura, $this->operacion->fresh(), AjustePoscierre::ANULACION_PAGO, $pago->id, 'Transferencia devuelta por el banco', $archivo, $token)->id);
        $this->assertSame([AjustePoscierre::SOLICITADO, $cierre->id], [$ajuste->estado, (int) $ajuste->cierre_financiero_id]);

        // Separación: solicitante, participantes del pago (Sofía autorizó el borrador) y confirmadora del cierre.
        foreach ([$this->laura, $this->sofia, $this->marta] as $incompatible) {
            try {
                $ajustes->autorizar($incompatible, $this->operacion->fresh(), $ajuste->id, (string) Str::uuid());
                $this->fail("{$incompatible->name} no debía autorizar el ajuste.");
            } catch (ValidationException|AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
        // Tomás es aprobador, pero la facultad ratificada en la prueba es la de conciliador.
        $this->actingAs($tomas)->post(route('operaciones.conciliacion.ajustes.autorizar', [$this->operacion, $ajuste->id]), ['token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($rebeca)->post(route('operaciones.conciliacion.ajustes.autorizar', [$this->operacion, $ajuste->id]), ['token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $ajuste->refresh();
        $this->assertSame([AjustePoscierre::AUTORIZADO, $rebeca->id, 'conciliador'], [$ajuste->estado, (int) $ajuste->decidido_por_id, $ajuste->facultad_autorizacion]);

        // Acto B-06 ordinario, vinculado al ajuste: solicitud del gestor y autorización de un aprobador independiente.
        $correcciones = app(GestionCorreccionesPago::class);
        $solicitud = $correcciones->solicitarAnulacion($this->laura, $this->operacion->fresh(), $pago->id, 'Transferencia devuelta por el banco', $this->archivo(), (string) Str::uuid());
        $this->assertSame($ajuste->id, (int) $solicitud->ajuste_poscierre_id);
        $correcciones->autorizarAnulacion($tomas, $this->operacion->fresh(), $pago->id, $solicitud->id, (string) Str::uuid());
        $this->assertSame(EstadoPago::Anulado, $pago->fresh()->estado);
        $this->assertSame(AjustePoscierre::APLICADO, $ajuste->fresh()->estado);
        $this->assertNull($ajuste->fresh()->abierto_clave);

        // El cierre certificado no cambia y sigue siendo el vigente; no se duplica el gasto ni hay importes negativos.
        $this->assertEquals($antes, $cierre->fresh()->only(array_keys($antes)));
        $this->assertSame($cierre->id, CierreFinanciero::vigenteDe($this->operacion->id)?->id);
        $this->assertSame(1, Gasto::query()->count());
        foreach (['cierre_financiero.ajuste_solicitado', 'cierre_financiero.ajuste_autorizado'] as $accion) {
            $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', $accion)->count(), $accion);
        }
        $this->assertNotNull($ajuste->fresh()->evidencia);

        // Informe: certificado, ajustes posteriores y situación neta actual por separado (vista previa, PDF y XLSX).
        $filtros = ['fecha' => 'creacion', 'desde' => Operacion::hoy(), 'hasta' => Operacion::hoy()];
        $reporte = app(CatalogoReportes::class)->obtener('economico');
        $fila = collect($reporte->filas($this->admin, app(ResolverFiltrosReporte::class)->resolver($reporte, $this->admin, $filtros), 0, 100))
            ->firstWhere('orden', $this->operacion->codigo);
        $this->assertSame(['8000.00', '8000.00', '0.00', '1 aplicado(s) de 1 solicitado(s)'],
            [$fila['gastado_certificado'], $fila['pagado_certificado'], (string) $fila['pagado'], $fila['ajustes_poscierre']]);
        $pdf = $this->textoPdf($this->actingAs($this->admin)->get(route('reportes.exportar', ['reporte' => 'economico', 'formato' => 'pdf'] + $filtros))->assertOk()->getContent());
        foreach (['Gastado certificado al cierre', 'Pagado neto certificado al cierre', 'aplicado(s)', 'solicitado(s)'] as $esperado) {
            $this->assertStringContainsString($esperado, $pdf);
        }
        $this->assertStringNotContainsString('-8,000.00', $pdf);
        $hojas = $this->leerXlsx($this->actingAs($this->admin)->get(route('reportes.exportar', ['reporte' => 'economico', 'formato' => 'xlsx'] + $filtros))->assertOk()->getContent());
        $encabezados = $this->encabezadosXlsx($hojas);
        $primera = $this->datosXlsx($hojas)[0];
        $datos = array_combine(array_slice($encabezados, 0, count($primera)), $primera);
        $this->assertSame('8000.00', number_format($datos['Pagado neto certificado al cierre'], 2, '.', ''));
        $this->assertIsNumeric($datos['Gastado certificado al cierre']);
        $this->assertSame('1 aplicado(s) de 1 solicitado(s)', $datos['Ajustes posteriores al cierre']);
    }

    public function test_ajuste_denegado_o_retirado_no_habilita_el_acto_y_un_id_ajeno_responde_404(): void
    {
        $this->habilitarD23();
        $this->cierreConfirmado();
        $this->pasarA('finalizada')->assertSessionHasNoErrors();
        $pago = Pago::query()->sole();
        $ajustes = app(GestionAjustesPoscierre::class);
        $rebeca = $this->revisoraAnulaciones();

        $this->actingAs($this->laura)->post(route('operaciones.conciliacion.ajustes.store', $this->operacion), [
            'token_envio' => (string) Str::uuid(), 'acto' => AjustePoscierre::ANULACION_PAGO, 'objetivo_id' => 999999,
            'motivo_ajuste' => 'Registro que no pertenece a la orden', 'archivo' => $this->archivo()])->assertNotFound();
        $this->actingAs($this->pedro)->post(route('operaciones.conciliacion.ajustes.store', $this->operacion), [
            'token_envio' => (string) Str::uuid(), 'acto' => AjustePoscierre::ANULACION_PAGO, 'objetivo_id' => $pago->id,
            'motivo_ajuste' => 'Intento sin facultad de gestor', 'archivo' => $this->archivo()])->assertForbidden();

        $primero = $ajustes->solicitar($this->laura, $this->operacion->fresh(), AjustePoscierre::ANULACION_PAGO, $pago->id, 'Transferencia devuelta por el banco', $this->archivo(), (string) Str::uuid());
        $ajustes->denegar($rebeca, $this->operacion->fresh(), $primero->id, 'No consta la devolución en el extracto', (string) Str::uuid());
        $segundo = $ajustes->solicitar($this->laura, $this->operacion->fresh(), AjustePoscierre::ANULACION_PAGO, $pago->id, 'Nueva constancia de devolución', $this->archivo(), (string) Str::uuid());
        $ajustes->retirar($this->laura, $this->operacion->fresh(), $segundo->id, (string) Str::uuid());
        $this->assertSame([AjustePoscierre::DENEGADO, AjustePoscierre::RETIRADO], [$primero->fresh()->estado, $segundo->fresh()->estado]);

        $this->assertAnulacionRechazada($pago, 'Un ajuste denegado o retirado no habilita la anulación.');
        $this->assertSame(EstadoPago::Registrado, $pago->fresh()->estado);
        try {
            DB::table('ajustes_poscierre')->where('id', $primero->id)->delete();
            $this->fail('La base de datos admitió borrar un ajuste.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    // ------------------------------------------------------------------ D-24 / D-25: órdenes canceladas

    public function test_cierre_de_cancelacion_distinto_de_la_finalizacion(): void
    {
        $this->autorizado('1000');
        $this->incidenciasResueltas();
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('data-cierre-cancelacion', false)->assertDontSee('data-d25', false);
        // Roles sin la facultad no preparan; el Administrador no sustituye la designación.
        foreach ([$this->pedro, $this->auditor, $this->admin] as $actor) {
            $this->solicitarHttp($actor)->assertForbidden();
        }
        $this->solicitarHttp()->assertSessionHasNoErrors();
        $cierre = CierreFinanciero::query()->sole();
        $this->assertSame([CierreFinanciero::CANCELACION, 0, EstadoCierreFinanciero::PendienteAutorizacion], [$cierre->tipo, (int) $cierre->ciclo, $cierre->estado]);
        // La solicitante no confirma su propio cierre; una conciliadora independiente sí.
        $this->confirmarHttp($cierre, $this->laura)->assertForbidden();
        $this->confirmarHttp($cierre)->assertSessionHasNoErrors();
        $cierre->refresh();
        $this->assertSame(EstadoCierreFinanciero::Confirmado, $cierre->estado);
        $this->assertTrue($cierre->esCancelacion());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'cierre_financiero.confirmado')->count());

        // Un cierre de cancelación nunca acredita la finalización ni permite finalizar una orden cancelada.
        $this->assertNotSame(EstadoRequisito::Cumplido, $this->requisito());
        $this->pasarA('finalizada');
        $this->assertSame(EstadoOperacion::Cancelada, $this->operacion->fresh()->estado);
        // Tampoco se reabre ni admite movimientos: la orden es terminal.
        $this->solicitarReapertura($cierre)->assertForbidden();
        $this->registrarCompromiso('100');
        $this->assertSame(0, CompromisoPresupuestario::query()->count());
    }

    public function test_orden_cancelada_sin_registros_se_detecta_sin_exencion(): void
    {
        $this->incidenciasResueltas();
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->assertTrue(DecisionesFinancieras::d25Pendiente());
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('data-d25', false)->assertSee('D-25');
        // Sin exención: ni «no aplica» justificado ni cierre de cancelación mientras D-25 esté pendiente.
        $this->solicitarHttp()->assertSessionHasErrors('cierre');
        $this->assertSame(DecisionesFinancieras::MOTIVO_D25, session('errors')->first('cierre'));
        $this->actingAs($this->laura)->from(route('operaciones.conciliacion.show', $this->operacion))
            ->post(route('operaciones.conciliacion.solicitar', $this->operacion), ['token_envio' => (string) Str::uuid(),
                'huella' => $this->conciliacion()['huella'], 'confirmacion' => '1', 'justificacion' => 'La orden se canceló antes de iniciar.'])
            ->assertSessionHasErrors('cierre');
        $this->assertSame(0, CierreFinanciero::query()->count());
        $this->assertSame(EstadoOperacion::Cancelada, $this->operacion->fresh()->estado);
    }
}
