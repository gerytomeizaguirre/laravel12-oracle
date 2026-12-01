<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Actions\Presupuestos\GestionCierreFinanciero;
use App\Actions\Presupuestos\GestionCorreccionesPago;
use App\Enums\ActoDesignacion;
use App\Enums\EstadoPago;
use App\Enums\FacultadEconomica;
use App\Models\DesignacionEconomica;
use App\Models\EvidenciaCorreccionEconomica;
use App\Models\Gasto;
use App\Models\MovimientoPago;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\ReintegroPago;
use App\Models\SolicitudAnulacionPago;
use App\Models\SolicitudPago;
use App\Models\User;
use App\Queries\Dashboard\IndicadoresEconomicos;
use App\Queries\Presupuestos\ConciliacionEconomica;
use App\Queries\Presupuestos\PagosRealizados;
use Carbon\Carbon;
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
use Tests\TestCase;

/**
 * B-06 (D-01–D-07): anulación acreditada de un pago registrado, pago sustituto y reintegros. Laura (gestora) prepara y
 * registra los pagos; Sofía (aprobadora) autoriza sus solicitudes de pago, por lo que no autoriza su anulación (D-02),
 * aunque sí un reintegro; Marta es aprobadora designada ajena. Cubre roles, designaciones ordinarias, revocadas y
 * excepcionales, separación de funciones, importes, idempotencia, IDs ajenos, evidencia privada, historial, auditoría,
 * base de datos, conciliación, panel, informe y reversión de la migración.
 */
class CorreccionesPagoB06Test extends TestCase
{
    use ContextoConciliacion, RefreshDatabase;

    private User $marta;

    private DesignacionEconomica $designacionMarta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        Storage::fake('public');
        $this->marta = User::factory()->rol('supervisor')->create(['name' => 'Marta Rivas']);
        $this->area->supervisores()->attach($this->marta->id);
        $this->procesoOrden->usuarios()->attach($this->marta, ['activo' => true]);
        $this->designacionMarta = app(GestionarDesignacionEconomica::class)->designar($this->admin, [
            'user_id' => $this->marta->id, 'facultad' => FacultadEconomica::Aprobador->value, 'area_id' => $this->area->id,
            'proceso_id' => $this->procesoOrden->id, 'excepcional' => false,
            'vigente_desde' => now()->format('Y-m-d H:i:s'), 'motivo' => 'Aprobadora independiente de la prueba B-06.',
        ]);
        $this->flushSession();
    }

    private function archivo(?string $contenido = null): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('constancia.pdf', $contenido ?? '%PDF-1.4 constancia '.Str::uuid());
    }

    /** Gasto confirmado de 1000 y pago registrado de 600 (Laura prepara y registra; Sofía autoriza la solicitud). */
    private function escenario(string $pago = '600', string $gasto = '1000'): Pago
    {
        $this->autorizado('10000');

        return $this->pagoRegistrado($this->gastoConfirmado($gasto, $this->compromisoActivo($gasto)->id), $pago);
    }

    private function solicitarAnulacion(Pago $pago, ?User $actor = null, ?string $token = null, ?UploadedFile $archivo = null, string $motivo = 'La transferencia fue rechazada por el banco'): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->post(route('operaciones.presupuesto.pagos.anulaciones.store', [$this->operacion, $pago]), [
            'motivo_anulacion' => $motivo, 'archivo' => $archivo ?? $this->archivo(), 'token_envio' => $token ?? (string) Str::uuid(),
        ]);
    }

    private function anulacionAbierta(Pago $pago): SolicitudAnulacionPago
    {
        $this->solicitarAnulacion($pago)->assertSessionHasNoErrors();
        $this->flushSession();

        return SolicitudAnulacionPago::query()->where('abierta_pago_id', $pago->id)->sole();
    }

    private function autorizarAnulacion(Pago $pago, SolicitudAnulacionPago $solicitud, ?User $actor = null, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->marta)->post(route('operaciones.presupuesto.pagos.anulaciones.autorizar', [$this->operacion, $pago, $solicitud]), [
            'token_envio' => $token ?? (string) Str::uuid(),
        ]);
    }

    private function anular(Pago $pago): Pago
    {
        $this->autorizarAnulacion($pago, $this->anulacionAbierta($pago))->assertSessionHasNoErrors();
        $this->flushSession();

        return $pago->fresh();
    }

    private function solicitarReintegro(Pago $pago, string $importe, ?User $actor = null, ?string $token = null, array $datos = []): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->post(route('operaciones.presupuesto.pagos.reintegros.store', [$this->operacion, $pago]), $datos + [
            'importe' => $importe, 'fecha_ingreso' => Operacion::hoy(), 'referencia_ingreso' => 'DEP-001', 'motivo' => 'Devolución parcial del proveedor',
            'archivo' => $this->archivo(), 'token_envio' => $token ?? (string) Str::uuid(),
        ]);
    }

    private function reintegro(Pago $pago, string $importe, ?User $autoriza = null): ReintegroPago
    {
        $this->solicitarReintegro($pago, $importe)->assertSessionHasNoErrors();
        $this->flushSession();
        $reintegro = ReintegroPago::query()->where('abierto_pago_id', $pago->id)->sole();
        $this->autorizarReintegro($pago, $reintegro, $autoriza)->assertSessionHasNoErrors();
        $this->flushSession();

        return $reintegro->fresh();
    }

    private function autorizarReintegro(Pago $pago, ReintegroPago $reintegro, ?User $actor = null, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->sofia)->post(route('operaciones.presupuesto.pagos.reintegros.autorizar', [$this->operacion, $pago, $reintegro]), [
            'token_envio' => $token ?? (string) Str::uuid(),
        ]);
    }

    private function pagos(): PagosRealizados
    {
        return app(PagosRealizados::class);
    }

    // ------------------------------------------------------------ anulación (D-01, D-02)

    public function test_anulacion_acreditada_conserva_el_pago_y_deja_de_contar(): void
    {
        $pago = $this->escenario();
        $solicitud = $this->anulacionAbierta($pago);

        // Solicitar no cambia nada económico.
        $this->assertSame(EstadoPago::Registrado, $pago->fresh()->estado);
        $this->assertSame('600.00', $this->pagos()->totalOrden($this->operacion->id));
        $evidencia = $solicitud->evidencia;
        Storage::disk('privado')->assertExists($evidencia->ruta);
        $this->assertStringStartsWith('correcciones-pago/'.$pago->id.'/', $evidencia->ruta);

        $token = (string) Str::uuid();
        $this->autorizarAnulacion($pago, $solicitud, token: $token)->assertSessionHasNoErrors();
        // Reintento del mismo envío: no duplica el movimiento ni la auditoría.
        $this->autorizarAnulacion($pago, $solicitud, token: $token)->assertSessionHasNoErrors();
        $pago->refresh();
        $this->assertSame([EstadoPago::Anulado, $this->marta->id, '600.00'], [$pago->estado, $pago->anulado_por_id, (string) $pago->importe]);
        $this->assertNotNull($pago->registrado_at);
        $this->assertSame(1, MovimientoPago::query()->where('pago_id', $pago->id)->where('tipo', 'anulacion')->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'pago.anulado')->count());
        $this->assertSame([SolicitudAnulacionPago::AUTORIZADA, null], [$solicitud->fresh()->estado, $solicitud->fresh()->abierta_pago_id]);
        // Pagado neto ↓ y pendiente ↑; sin pagos negativos.
        $this->assertSame(['0.00', '1000.00'], [$this->pagos()->totalOrden($this->operacion->id), $this->pagos()->pendienteOrden($this->operacion->id)]);
        $this->assertSame(0, Pago::query()->where('importe', '<', 0)->count());
        // Auditoría sin motivo ni datos del archivo.
        $valores = DB::table('eventos_auditoria')->where('accion', 'pago.anulacion_solicitada')->value('valores');
        $this->assertStringNotContainsString('rechazada por el banco', (string) $valores);
        $this->assertStringNotContainsString('constancia.pdf', (string) $valores);

        // Ficha: historial, evidencia descargable y enlace a sustituto.
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.pagos.show', [$this->operacion, $pago]))->assertOk()
            ->assertSee('data-historial-correcciones', false)->assertSee('data-enlace-sustituto', false)
            ->assertSee(route('operaciones.presupuesto.evidencias-correccion.download', [$this->operacion, $evidencia->id]), false);
    }

    public function test_anulacion_roles_independencia_designaciones_y_llamadas_directas(): void
    {
        $pago = $this->escenario();
        foreach ([$this->admin, $this->auditor, $this->pedro, $this->otroSupervisor] as $actor) {
            $this->solicitarAnulacion($pago, $actor)->assertForbidden();
        }
        $solicitud = $this->anulacionAbierta($pago);

        // Sin facultad de aprobador ordinaria: 403 (el Administrador designa, no ejecuta actos económicos).
        foreach ([$this->admin, $this->laura, $this->auditor, $this->pedro, $this->otroSupervisor] as $actor) {
            $this->autorizarAnulacion($pago, $solicitud, $actor)->assertForbidden();
        }
        // D-02: Sofía autorizó la solicitud de pago original; aunque es aprobadora, no autoriza su anulación.
        $this->autorizarAnulacion($pago, $solicitud, $this->sofia)->assertSessionHasErrors('solicitud');
        $this->actingAs($this->sofia)->get(route('operaciones.presupuesto.pagos.show', [$this->operacion, $pago]))->assertOk()
            ->assertDontSee(route('operaciones.presupuesto.pagos.anulaciones.autorizar', [$this->operacion, $pago, $solicitud]), false);
        $this->actingAs($this->marta)->get(route('operaciones.presupuesto.pagos.show', [$this->operacion, $pago]))->assertOk()
            ->assertSee(route('operaciones.presupuesto.pagos.anulaciones.autorizar', [$this->operacion, $pago, $solicitud]), false);

        // Una excepción para otro acto (solicitud de pago pendiente) no concede la corrección.
        $otro = $this->borradorPago(Gasto::query()->sole(), '100');
        $this->evidencia($otro)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.pagos.solicitar', [$this->operacion, $otro]), [
            'token_envio' => (string) Str::uuid(), 'version' => $otro->fresh()->version,
        ])->assertSessionHasNoErrors();
        app(GestionarDesignacionEconomica::class)->designar($this->admin, [
            'user_id' => $this->otroSupervisor->id, 'facultad' => FacultadEconomica::Aprobador->value, 'area_id' => $this->area->id,
            'proceso_id' => null, 'operacion_id' => $this->operacion->id, 'excepcional' => true,
            'acto_tipo' => ActoDesignacion::SolicitudPago->value, 'acto_id' => SolicitudPago::query()->where('abierta_pago_id', $otro->id)->value('id'),
            'vigente_desde' => now()->format('Y-m-d H:i:s'), 'vigente_hasta' => now()->addDay()->format('Y-m-d H:i:s'),
            'motivo' => 'Excepción para autorizar otra solicitud de pago.',
        ]);
        $this->autorizarAnulacion($pago, $solicitud, $this->otroSupervisor)->assertForbidden();

        // Revocación inmediata: Marta deja de poder autorizar (también por llamada directa a la Action).
        app(GestionarDesignacionEconomica::class)->revocar($this->admin, $this->designacionMarta, 'Termina la designación de la prueba.');
        $this->autorizarAnulacion($pago, $solicitud, $this->marta)->assertForbidden();
        try {
            app(GestionCorreccionesPago::class)->autorizarAnulacion($this->marta, $this->operacion, $pago->id, $solicitud->id, (string) Str::uuid());
            $this->fail('La Action revalida la designación.');
        } catch (AuthorizationException|ValidationException) {
        }
        try {
            app(GestionCorreccionesPago::class)->autorizarAnulacion($this->sofia, $this->operacion, $pago->id, $solicitud->id, (string) Str::uuid());
            $this->fail('La Action revalida la independencia.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('solicitud', $e->errors());
        }
        $this->assertSame(EstadoPago::Registrado, $pago->fresh()->estado);
    }

    public function test_aviso_d6_sin_aprobador_independiente_elegible(): void
    {
        $pago = $this->escenario();
        app(GestionarDesignacionEconomica::class)->revocar($this->admin, $this->designacionMarta, 'Sin aprobadores ajenos.');
        $antes = DB::table('notifications')->where('notifiable_id', $this->admin->id)->count();
        $this->anulacionAbierta($pago);
        // Sofía (aprobadora) autorizó el pago y Laura lo registró: nadie es elegible; se avisa al Administrador.
        $this->assertSame($antes + 1, DB::table('notifications')->where('notifiable_id', $this->admin->id)->count());
        // Con una aprobadora ajena vigente no hay aviso.
        $marta = app(GestionarDesignacionEconomica::class)->designar($this->admin, [
            'user_id' => $this->marta->id, 'facultad' => FacultadEconomica::Aprobador->value, 'area_id' => $this->area->id,
            'proceso_id' => $this->procesoOrden->id, 'excepcional' => false,
            'vigente_desde' => now()->format('Y-m-d H:i:s'), 'motivo' => 'Nueva designación de la prueba B-06.',
        ]);
        $this->assertTrue($marta->activa);
        $this->solicitarReintegro($pago->fresh(), '10')->assertSessionHasErrors('importe');
    }

    public function test_anulacion_reglas_duplicados_tokens_evidencia_e_ids_ajenos(): void
    {
        $pago = $this->escenario();
        $gasto = Gasto::query()->sole();
        // Un borrador no se anula: se cancela.
        $borrador = $this->borradorPago($gasto, '100');
        $this->solicitarAnulacion($borrador)->assertSessionHasErrors('motivo_anulacion');
        // La evidencia no puede ser el comprobante del propio pago.
        $contenido = '%PDF-1.4 reutilizado '.Str::uuid();
        $this->evidencia($borrador, UploadedFile::fake()->createWithContent('c.pdf', $contenido))->assertSessionHasNoErrors();
        $this->solicitarAnulacion($pago, archivo: $this->archivo($contenido))->assertSessionHasErrors('archivo');
        // Archivo no permitido.
        $this->solicitarAnulacion($pago, archivo: UploadedFile::fake()->createWithContent('x.pdf', 'no es un pdf'))->assertSessionHasErrors('archivo');

        $token = (string) Str::uuid();
        $archivo = '%PDF-1.4 misma evidencia '.Str::uuid();
        $this->solicitarAnulacion($pago, token: $token, archivo: $this->archivo($archivo))->assertSessionHasNoErrors();
        // Reenvío idéntico: misma solicitud; con otros datos: rechazado; una segunda solicitud abierta: rechazada.
        $this->solicitarAnulacion($pago, token: $token, archivo: $this->archivo($archivo))->assertSessionHasNoErrors();
        $this->solicitarAnulacion($pago, token: $token, archivo: $this->archivo($archivo), motivo: 'Otro motivo diferente')->assertSessionHasErrors('token_envio');
        $this->solicitarAnulacion($pago)->assertSessionHasErrors('motivo_anulacion');
        $this->assertSame(1, SolicitudAnulacionPago::query()->count());
        $this->assertSame(1, EvidenciaCorreccionEconomica::query()->count());
        $solicitud = SolicitudAnulacionPago::query()->sole();

        // Solicitud de un pago usada en la ruta de otro pago: 404.
        $this->autorizarAnulacion($borrador, $solicitud)->assertNotFound();
        // Pago de otra orden: 404.
        $original = $this->operacion;
        $this->operacion = Operacion::factory()->create(['area_id' => $this->area->id, 'supervisor_id' => $this->laura->id, 'proceso_id' => $this->procesoOrden->id,
            'estado' => 'planificada', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $otraOrden = $this->operacion;
        $this->autorizado('5000');
        $this->operacion = $original;
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.pagos.anulaciones.store', [$otraOrden, $pago]), [
            'motivo_anulacion' => 'Intento con un ID ajeno', 'archivo' => $this->archivo(), 'token_envio' => (string) Str::uuid(),
        ])->assertNotFound();
        $this->actingAs($this->marta)->get(route('operaciones.presupuesto.evidencias-correccion.download', [$otraOrden, $solicitud->evidencia->id]))->assertNotFound();

        // Retiro con historial; luego puede solicitarse de nuevo con la misma evidencia.
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.pagos.anulaciones.retirar', [$this->operacion, $pago, $solicitud]), [
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $this->assertSame(SolicitudAnulacionPago::RETIRADA, $solicitud->fresh()->estado);
        $this->solicitarAnulacion($pago, archivo: $this->archivo($archivo))->assertSessionHasNoErrors();
        $this->autorizarAnulacion($pago, $solicitud)->assertSessionHasErrors('solicitud');
    }

    // ------------------------------------------------------------ pago sustituto (D-03)

    public function test_pago_sustituto_vinculado_sin_doble_conteo(): void
    {
        $pago = $this->anular($this->escenario());
        $gasto = Gasto::query()->sole();
        // Sobre un pago no anulado, de otro gasto o por encima del pendiente: rechazado.
        $otroGasto = $this->gastoConfirmado('300', $this->compromisoActivo('300')->id);
        $registrado = $this->pagoRegistrado($otroGasto, '100');
        $this->enviarPago($otroGasto, '50', ['corrige_pago_id' => $registrado->id])->assertSessionHasErrors('corrige_pago_id');
        $this->enviarPago($otroGasto, '50', ['corrige_pago_id' => $pago->id])->assertSessionHasErrors('corrige_pago_id');
        $this->enviarPago($gasto, '1000.01', ['corrige_pago_id' => $pago->id])->assertSessionHasErrors('importe');

        // La ficha de pagos ofrece el sustituto con el vínculo oculto.
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.pagos.index', [$this->operacion, 'gasto' => $gasto->id, 'corrige' => $pago->id]))
            ->assertOk()->assertSee('data-sustituye-a', false)->assertSee('name="corrige_pago_id" value="'.$pago->id.'"', false);
        $sustituto = $this->borradorPago($gasto, '650', ['corrige_pago_id' => $pago->id]);
        $this->assertSame($pago->id, $sustituto->corrige_pago_id);
        // Solo un sustituto vigente.
        $this->enviarPago($gasto, '10', ['corrige_pago_id' => $pago->id])->assertSessionHasErrors('corrige_pago_id');
        // Circuito ordinario: evidencia, solicitud, autorización independiente y registro.
        $this->evidencia($sustituto)->assertSessionHasNoErrors();
        $this->registrarPago($sustituto)->assertSessionHasNoErrors();
        $this->assertSame(EstadoPago::Registrado, $sustituto->fresh()->estado);
        $this->assertSame(EstadoPago::Anulado, $pago->fresh()->estado);
        // El anulado no cuenta ni se resta: pagado = 650 + 100 del otro gasto.
        $this->assertSame('750.00', $this->pagos()->totalOrden($this->operacion->id));
        $this->assertSame('350.00', $this->pagos()->pendienteGasto($gasto->fresh()));
        $this->assertSame(['registrado' => '750.00', 'anulado' => '600.00', 'reintegrado' => '0.00', 'neto' => '750.00'],
            $this->pagos()->desgloseOrden($this->operacion->id));
        // Un sustituto cancelado libera el vínculo; el vínculo es inmutable en la base.
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.pagos.show', [$this->operacion, $sustituto]))->assertOk()->assertSee('data-corrige-pago', false);
        $this->expectException(QueryException::class);
        DB::table('pagos')->where('id', $sustituto->id)->update(['corrige_pago_id' => null]);
    }

    // ------------------------------------------------------------ reintegros (D-05, D-06, D-07)

    public function test_reintegros_parciales_y_totales_hasta_el_neto(): void
    {
        $pago = $this->escenario();
        $gasto = Gasto::query()->sole();
        // D-07: con pagado neto positivo el gasto no se anula.
        $this->solicitarAnulacionGasto($gasto)->assertSessionHasErrors('motivo_anulacion');

        $this->solicitarReintegro($pago, '600.01')->assertSessionHasErrors('importe');
        $this->solicitarReintegro($pago, '100', datos: ['fecha_ingreso' => Carbon::parse(Operacion::hoy())->addDay()->toDateString()])->assertSessionHasErrors('fecha_ingreso');
        $this->solicitarReintegro($pago, '100', datos: ['referencia_ingreso' => '<script>'])->assertSessionHasErrors('referencia_ingreso');
        $token = (string) Str::uuid();
        $this->solicitarReintegro($pago, '200', token: $token)->assertSessionHasNoErrors();
        $reintegro = ReintegroPago::query()->sole();
        // Solicitado: todavía no cambia el pagado; un segundo reintegro abierto no se admite; la anulación tampoco.
        $this->assertSame('600.00', $this->pagos()->totalOrden($this->operacion->id));
        $this->solicitarReintegro($pago, '10')->assertSessionHasErrors('importe');
        $this->solicitarAnulacion($pago)->assertSessionHasErrors('motivo_anulacion');

        // Independencia: Laura preparó y registró el pago; el Administrador y el Auditor no deciden.
        $this->autorizarReintegro($pago, $reintegro, $this->laura)->assertForbidden();
        $this->autorizarReintegro($pago, $reintegro, $this->admin)->assertForbidden();
        $this->autorizarReintegro($pago, $reintegro, $this->auditor)->assertForbidden();
        // Sofía autorizó la solicitud de pago, pero no lo preparó ni lo registró: puede autorizar el reintegro.
        $decision = (string) Str::uuid();
        $this->autorizarReintegro($pago, $reintegro, token: $decision)->assertSessionHasNoErrors();
        $this->autorizarReintegro($pago, $reintegro, token: $decision)->assertSessionHasNoErrors();
        $this->assertSame([ReintegroPago::AUTORIZADO, $this->sofia->id], [$reintegro->fresh()->estado, $reintegro->fresh()->autorizado_por_id]);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'pago.reintegro_autorizado')->count());
        $this->assertSame(['400.00', '600.00'], [$this->pagos()->totalOrden($this->operacion->id), $this->pagos()->pendienteOrden($this->operacion->id)]);
        $this->assertSame(['bruto' => '600.00', 'reintegrado' => '200.00', 'neto' => '400.00'], $this->pagos()->resumenPago($pago->fresh()));
        // Un pago reintegrado no se anula (el dinero salió).
        $this->solicitarAnulacion($pago)->assertSessionHasErrors('motivo_anulacion');

        // Reintegro total del resto; ya no queda neto reintegrable.
        $this->solicitarReintegro($pago, '400.01')->assertSessionHasErrors('importe');
        $this->reintegro($pago, '400');
        $this->assertSame('0.00', $this->pagos()->pagadoGasto($gasto->id));
        $this->solicitarReintegro($pago, '0.01')->assertSessionHasErrors('importe');
        // El gasto y el compromiso no cambiaron; con neto cero, el gasto ya puede anularse (D-07).
        $this->assertSame('1000.00', (string) $gasto->fresh()->importe);
        $this->solicitarAnulacionGasto($gasto->fresh())->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.pagos.show', [$this->operacion, $pago]))->assertOk()
            ->assertSee('data-monto="neto-pago"', false)->assertDontSee('data-form-reintegro', false);
    }

    public function test_reintegro_sin_doble_conteo_con_anulados_y_tokens_cruzados(): void
    {
        $pago = $this->escenario('600', '1000');
        $gasto = Gasto::query()->sole();
        $segundo = $this->pagoRegistrado($gasto, '300');
        $this->anular($pago);
        // Un pago anulado no admite reintegros.
        $this->solicitarReintegro($pago, '10')->assertSessionHasErrors('importe');
        $reintegro = $this->reintegro($segundo, '100');
        $this->assertSame('200.00', $this->pagos()->totalOrden($this->operacion->id));
        $this->assertSame(['registrado' => '300.00', 'anulado' => '600.00', 'reintegrado' => '100.00', 'neto' => '200.00'],
            $this->pagos()->desgloseOrden($this->operacion->id));
        // El token de una decisión no sirve para otro acto.
        $this->solicitarReintegro($segundo, '10', token: $reintegro->token_decision)->assertSessionHasErrors('token_envio');
    }

    // ------------------------------------------------------------ base de datos e historial

    public function test_base_de_datos_conserva_historia_y_limites(): void
    {
        $pago = $this->escenario();
        $reintegro = $this->reintegro($pago, '100');
        foreach ([
            fn () => DB::table('reintegros_pago')->where('id', $reintegro->id)->delete(),
            fn () => DB::table('reintegros_pago')->where('id', $reintegro->id)->update(['importe' => '50.00']),
            fn () => DB::table('evidencias_correccion_economica')->where('id', $reintegro->evidencia->id)->update(['nombre_original' => 'x.pdf']),
            fn () => DB::table('evidencias_correccion_economica')->delete(),
            // Anulación sin solicitud autorizada.
            fn () => DB::table('pagos')->where('id', $pago->id)->update(['estado' => 'anulado', 'anulado_por_id' => $this->marta->id, 'anulado_at' => now()]),
            // Reintegro que supera el neto.
            fn () => DB::table('reintegros_pago')->insert(['pago_id' => $pago->id, 'abierto_pago_id' => $pago->id, 'importe' => '600.00',
                'fecha_ingreso' => Operacion::hoy(), 'motivo' => 'Exceso', 'huella' => str_repeat('a', 64), 'estado' => 'solicitado',
                'solicitado_por_id' => $this->laura->id, 'solicitado_at' => now(), 'token_envio' => (string) Str::uuid(),
                'created_at' => now(), 'updated_at' => now()]),
        ] as $i => $intento) {
            try {
                DB::transaction($intento);
                $this->fail("La base de datos debía rechazar el intento {$i}.");
            } catch (QueryException) {
            }
        }
        $this->assertSame(EstadoPago::Registrado, $pago->fresh()->estado);
    }

    // ------------------------------------------------------------ evidencia privada

    public function test_evidencia_privada_solo_con_permiso_sobre_la_orden(): void
    {
        $pago = $this->escenario();
        $evidencia = $this->anulacionAbierta($pago)->evidencia;
        $ruta = route('operaciones.presupuesto.evidencias-correccion.download', [$this->operacion, $evidencia->id]);
        foreach ([$this->laura, $this->marta, $this->auditor] as $actor) {
            $respuesta = $this->actingAs($actor)->get($ruta)->assertOk();
            $this->assertStringContainsString('private', (string) $respuesta->headers->get('Cache-Control'));
            $this->assertSame('nosniff', $respuesta->headers->get('X-Content-Type-Options'));
        }
        $this->actingAs($this->admin)->get($ruta)->assertForbidden();
        $this->actingAs($this->pedro)->get($ruta)->assertForbidden();
        $this->actingAs($this->otroSupervisor)->get($ruta)->assertForbidden();
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.evidencias-correccion.download', [$this->operacion, $evidencia->id + 99]))->assertNotFound();
        $this->assertStringNotContainsString('constancia', $evidencia->ruta);
    }

    // ------------------------------------------------------------ integración (B-08, panel, informes)

    public function test_conciliacion_panel_e_informe_usan_el_pagado_neto(): void
    {
        $pago = $this->escenario('600', '1000');
        $segundo = $this->pagoRegistrado(Gasto::query()->sole(), '300');
        $this->anular($pago);
        $this->reintegro($segundo, '100');

        $conciliacion = app(ConciliacionEconomica::class)->evaluar($this->operacion->fresh());
        $this->assertSame(['1000.00', '200.00', '800.00'], [$conciliacion['importes']['gastado'], $conciliacion['importes']['pagado'], $conciliacion['importes']['pendiente_pago']]);
        $panel = app(IndicadoresEconomicos::class)->consultar(Operacion::query()->visiblePara($this->admin))['XTS'];
        $this->assertSame('200.00', $panel['pagado']);
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.pagos.index', $this->operacion))->assertOk()->assertSee('Pagado neto');
    }

    public function test_la_huella_de_la_conciliacion_cambia_con_un_reintegro_y_el_cierre_espera_las_correcciones(): void
    {
        $pago = $this->escenario('1000', '1000');
        $antes = app(ConciliacionEconomica::class)->evaluar($this->operacion->fresh())['huella'];
        $this->solicitarReintegro($pago, '100')->assertSessionHasNoErrors();
        $this->assertTrue(GestionCierreFinanciero::correccionesPendientes($this->operacion));
        $this->autorizarReintegro($pago, ReintegroPago::query()->sole())->assertSessionHasNoErrors();
        $this->assertFalse(GestionCierreFinanciero::correccionesPendientes($this->operacion));
        $this->assertNotSame($antes, app(ConciliacionEconomica::class)->evaluar($this->operacion->fresh())['huella']);
        $this->assertSame('900.00', app(ConciliacionEconomica::class)->evaluar($this->operacion->fresh())['importes']['pagado']);
    }

    // ------------------------------------------------------------ reversión

    public function test_reversion_de_la_migracion_se_niega_con_datos_y_procede_vacia(): void
    {
        // B-08 (D-20 a D-25) amplía las tablas de B-06: se revierte antes y se reaplica después, como la secuencia real.
        $b08 = require database_path('migrations/2028_04_01_000001_habilitar_reapertura_poscierre_cancelacion_b08.php');
        $b08->down();
        $migracion = require database_path('migrations/2028_03_01_000001_habilitar_correcciones_pago_b06.php');
        $migracion->down();
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('reintegros_pago'));
        $this->assertFalse(DB::getSchemaBuilder()->hasColumn('pagos', 'corrige_pago_id'));
        $migracion->up();
        $b08->up();
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('reintegros_pago'));

        $pago = $this->escenario();
        $this->anulacionAbierta($pago);
        $this->expectException(RuntimeException::class);
        $migracion->down();
    }
}
