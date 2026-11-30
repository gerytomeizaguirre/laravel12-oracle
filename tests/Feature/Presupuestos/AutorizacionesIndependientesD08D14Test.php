<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\AjustarCompromiso;
use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Actions\Presupuestos\GestionCierreCompromiso;
use App\Actions\Presupuestos\GestionGastos;
use App\Enums\EstadoCierreFinanciero;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoGasto;
use App\Enums\EstadoOperacion;
use App\Enums\FacultadEconomica;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\CierreFinanciero;
use App\Models\CompromisoPresupuestario;
use App\Models\DesignacionEconomica;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\SolicitudAnulacionGasto;
use App\Models\SolicitudCierreCompromiso;
use App\Models\User;
use App\Queries\Notificaciones\DestinatariosAviso;
use App\Queries\Presupuestos\GastosReales;
use App\Support\Presupuestos\Dinero;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

/**
 * Primera ronda tras el diseño de B-06–B-08: D-08 (anulación de gasto confirmado) y D-14 (liberación o cancelación de
 * compromisos, con o sin gastos) se solicitan y las autoriza otra persona con designación ordinaria vigente. Cubre
 * autorización por rol, independencia, idempotencia, operaciones no permitidas, IDs ajenos, base de datos y el bloqueo
 * del cierre financiero mientras haya solicitudes abiertas.
 */
class AutorizacionesIndependientesD08D14Test extends TestCase
{
    use ContextoConciliacion, RefreshDatabase;

    private User $marta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        Storage::fake('public');
        $this->marta = User::factory()->rol('supervisor')->create(['name' => 'Marta Rivas']);
        $this->area->supervisores()->attach($this->marta->id);
        $this->procesoOrden->usuarios()->attach($this->marta, ['activo' => true]);
        $this->designar($this->marta, FacultadEconomica::Conciliador);
    }

    private function designar(User $usuario, FacultadEconomica $facultad): void
    {
        app(GestionarDesignacionEconomica::class)->designar($this->admin, [
            'user_id' => $usuario->id, 'facultad' => $facultad->value, 'area_id' => $this->area->id,
            'proceso_id' => $this->procesoOrden->id, 'excepcional' => false,
            'vigente_desde' => now()->format('Y-m-d H:i:s'), 'motivo' => 'Designación explícita de la prueba D-08/D-14.',
        ]);
    }

    private function solicitudAnulacion(Gasto $gasto): SolicitudAnulacionGasto
    {
        $this->solicitarAnulacionGasto($gasto)->assertSessionHasNoErrors();
        $this->flushSession();

        return SolicitudAnulacionGasto::query()->where('abierta_gasto_id', $gasto->id)->sole();
    }

    private function solicitudCierre(CompromisoPresupuestario $compromiso, string $tipo = 'cancelacion'): SolicitudCierreCompromiso
    {
        $this->solicitarCierreCompromiso($compromiso, $tipo)->assertSessionHasNoErrors();
        $this->flushSession();

        return SolicitudCierreCompromiso::query()->where('abierta_compromiso_presupuestario_id', $compromiso->id)->sole();
    }

    // ---------------------------------------------------------------- D-08

    public function test_d08_la_solicitud_no_anula_y_la_revisora_independiente_autoriza(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('700', $this->compromisoActivo('1000')->id);
        $solicitud = $this->solicitudAnulacion($gasto);

        $this->assertSame(EstadoGasto::Confirmado, $gasto->fresh()->estado);
        $this->assertSame('700.00', app(GastosReales::class)->totalOrden($this->operacion->id));
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'gasto.anulacion_solicitada')->count());
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.show', [$this->operacion, $gasto]))->assertOk()
            ->assertSee('data-anulacion-pendiente', false)->assertSee('Retirar solicitud de anulación')
            ->assertDontSee(route('operaciones.presupuesto.gastos.anulaciones.autorizar', [$this->operacion, $gasto, $solicitud->id]), false);
        // D-08-bis: Sofía confirmó el gasto y no ve la autorización; Marta (conciliadora ajena) sí.
        $autorizar = route('operaciones.presupuesto.gastos.anulaciones.autorizar', [$this->operacion, $gasto, $solicitud->id]);
        $this->actingAs($this->sofia)->get(route('operaciones.presupuesto.gastos.show', [$this->operacion, $gasto]))->assertOk()
            ->assertSee('data-revisor-incompatible', false)->assertDontSee($autorizar, false);
        $this->actingAs($this->marta)->get(route('operaciones.presupuesto.gastos.show', [$this->operacion, $gasto]))->assertOk()
            ->assertSee($autorizar, false);

        $this->autorizarAnulacionGasto($gasto, $solicitud, $this->marta)->assertSessionHasNoErrors();
        $gasto->refresh();
        $solicitud->refresh();
        $this->assertSame([EstadoGasto::Anulado, $this->marta->id, 'Registrado por error en la orden'],
            [$gasto->estado, (int) $gasto->anulado_por_id, $gasto->motivo_anulacion]);
        $this->assertSame([SolicitudAnulacionGasto::AUTORIZADA, null, $this->marta->id],
            [$solicitud->estado, $solicitud->abierta_gasto_id, (int) $solicitud->autorizado_por_id]);
        $this->assertSame('0.00', app(GastosReales::class)->totalOrden($this->operacion->id));
        $evento = DB::table('eventos_auditoria')->where('accion', 'gasto.anulado')->sole();
        $this->assertSame($this->marta->id, (int) $evento->actor_id);
        $this->assertStringNotContainsString('Registrado por error', (string) DB::table('eventos_auditoria')
            ->where('accion', 'gasto.anulacion_solicitada')->value('valores'));
    }

    public function test_d08_roles_sin_facultad_solicitante_y_participantes_no_autorizan(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('1000');
        // Laura registra; Sofía adjunta el comprobante (participa); Marta confirma.
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), [
            'concepto' => 'Servicio', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '400',
            'compromiso_presupuestario_id' => $compromiso->id, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $gasto = Gasto::query()->latest('id')->firstOrFail();
        $this->actingAs($this->sofia)->post(route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'factura',
            'archivo' => UploadedFile::fake()->createWithContent('factura.pdf', '%PDF-1.4 '.Str::uuid()),
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->marta)->post(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'version' => $gasto->fresh()->version,
        ])->assertSessionHasNoErrors();
        $this->flushSession();

        // Solicitar exige gestionar el presupuesto.
        foreach ([$this->admin, $this->auditor, $this->pedro, $this->otroSupervisor] as $actor) {
            $this->solicitarAnulacionGasto($gasto->fresh(), actor: $actor)->assertForbidden();
        }
        $solicitud = $this->solicitudAnulacion($gasto->fresh());
        foreach ([$this->admin, $this->laura, $this->auditor, $this->pedro, $this->otroSupervisor] as $actor) {
            $this->autorizarAnulacionGasto($gasto, $solicitud, $actor)->assertForbidden();
        }
        // Sofía es revisora designada, pero adjuntó el comprobante.
        $this->actingAs($this->sofia)->get(route('operaciones.presupuesto.gastos.show', [$this->operacion, $gasto]))->assertOk()
            ->assertSee('data-revisor-incompatible', false);
        $this->autorizarAnulacionGasto($gasto, $solicitud, $this->sofia)->assertSessionHasErrors('solicitud');
        // Laura, aun designada revisora, no autoriza su propia solicitud.
        $this->designar($this->laura, FacultadEconomica::Conciliador);
        $this->autorizarAnulacionGasto($gasto, $solicitud, $this->laura)->assertSessionHasErrors('solicitud');
        $this->assertSame(EstadoGasto::Confirmado, $gasto->fresh()->estado);
        // D-08-bis: Marta confirmó el gasto y tampoco autoriza su anulación; sí una conciliadora ajena al expediente.
        $this->autorizarAnulacionGasto($gasto, $solicitud, $this->marta)->assertSessionHasErrors('solicitud');
        $this->assertStringContainsString('quien lo confirmó', (string) session('errors')->first('solicitud'));
        $this->assertSame(EstadoGasto::Confirmado, $gasto->fresh()->estado);
        $this->autorizarAnulacionGasto($gasto, $solicitud, $this->revisoraAnulaciones())->assertSessionHasNoErrors();
        $this->assertSame(EstadoGasto::Anulado, $gasto->fresh()->estado);
    }

    // ---------------------------------------------------------------- D-08-bis

    public function test_d08bis_el_confirmador_no_autoriza_y_un_conciliador_independiente_si(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('600', $this->compromisoActivo('1000')->id);
        $this->assertSame($this->sofia->id, (int) $gasto->confirmado_por_id);
        $solicitud = $this->solicitudAnulacion($gasto);

        $this->autorizarAnulacionGasto($gasto, $solicitud, $this->sofia)->assertSessionHasErrors('solicitud');
        $this->assertStringContainsString('quien lo confirmó', (string) session('errors')->first('solicitud'));
        $this->assertSame([EstadoGasto::Confirmado, SolicitudAnulacionGasto::SOLICITADA], [$gasto->fresh()->estado, $solicitud->fresh()->estado]);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'gasto.anulado')->count());

        $this->autorizarAnulacionGasto($gasto, $solicitud, $this->marta)->assertSessionHasNoErrors();
        $this->assertSame([EstadoGasto::Anulado, $this->marta->id], [$gasto->fresh()->estado, (int) $gasto->fresh()->anulado_por_id]);
    }

    public function test_d08bis_el_confirmador_no_figura_como_decisor_del_aviso_d6(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('600', $this->compromisoActivo('1000')->id);
        $incompatibles = app(GestionGastos::class)->incompatiblesAnulacion($gasto);
        $this->assertContains($this->sofia->id, $incompatibles);
        // Sofía y Marta son conciliadoras designadas; solo Marta es elegible.
        $this->assertSame([$this->marta->id], app(DestinatariosAviso::class)
            ->autorizadoresAnulacionGasto($this->operacion, [$this->laura->id, ...$incompatibles]));
        $this->solicitudAnulacion($gasto);
        $this->assertSame(0, DatabaseNotification::query()->where('type', 'economico.sin_decisor')->count());
        $this->assertSame(0, DatabaseNotification::query()->where('notifiable_id', $this->sofia->id)
            ->where('type', 'economico.sin_decisor')->count());
    }

    public function test_d08bis_sin_conciliador_elegible_la_solicitud_queda_pendiente_y_se_avisa_al_administrador(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('600', $this->compromisoActivo('1000')->id);
        // Marta deja de ser conciliadora: la única designada restante es Sofía, que confirmó el gasto.
        app(GestionarDesignacionEconomica::class)->revocar($this->admin,
            DesignacionEconomica::query()->where('user_id', $this->marta->id)->sole(), 'Cambio de funciones de la conciliadora.');
        $solicitud = $this->solicitudAnulacion($gasto);

        $aviso = DatabaseNotification::query()->where('type', 'economico.sin_decisor')->sole();
        $this->assertSame($this->admin->id, (int) $aviso->notifiable_id);
        $this->assertSame(0, DatabaseNotification::query()->where('notifiable_id', $this->sofia->id)->where('type', 'economico.sin_decisor')->count());
        $this->autorizarAnulacionGasto($gasto, $solicitud, $this->sofia)->assertSessionHasErrors('solicitud');
        $this->autorizarAnulacionGasto($gasto, $solicitud, $this->marta)->assertForbidden();
        $this->assertSame([EstadoGasto::Confirmado, SolicitudAnulacionGasto::SOLICITADA, null],
            [$gasto->fresh()->estado, $solicitud->fresh()->estado, $solicitud->fresh()->autorizado_por_id]);
    }

    public function test_d08bis_la_llamada_directa_a_la_action_no_elude_la_regla(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('600', $this->compromisoActivo('1000')->id);
        $solicitud = $this->solicitudAnulacion($gasto);
        try {
            app(GestionGastos::class)->autorizarAnulacion($this->sofia, $this->operacion, $gasto->id, $solicitud->id, (string) Str::uuid());
            $this->fail('La Action debía rechazar al confirmador del gasto.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('quien lo confirmó', $e->errors()['solicitud'][0]);
        }
        $this->assertSame([EstadoGasto::Confirmado, SolicitudAnulacionGasto::SOLICITADA], [$gasto->fresh()->estado, $solicitud->fresh()->estado]);
        $this->assertSame(0, DB::table('movimientos_gasto')->where('gasto_id', $gasto->id)->where('tipo', 'anulacion')->count());
    }

    public function test_d08_retiro_solicitud_unica_idempotencia_y_operaciones_no_permitidas(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('500', $this->compromisoActivo('1000')->id);
        $solicitud = $this->solicitudAnulacion($gasto);
        $this->solicitarAnulacionGasto($gasto, 'Otra solicitud distinta')->assertSessionHasErrors('motivo_anulacion');
        $this->solicitarAnulacionGasto($gasto, 'Cort', actor: $this->laura)->assertSessionHasErrors('motivo_anulacion');

        $retirar = fn (string $token, ?User $actor = null) => $this->actingAs($actor ?? $this->laura)
            ->post(route('operaciones.presupuesto.gastos.anulaciones.retirar', [$this->operacion, $gasto, $solicitud->id]), ['token_envio' => $token]);
        $retirar((string) Str::uuid(), $this->auditor)->assertForbidden();
        $token = (string) Str::uuid();
        $retirar($token)->assertSessionHasNoErrors();
        $retirar(strtoupper($token))->assertSessionHasNoErrors();
        $this->assertSame(SolicitudAnulacionGasto::RETIRADA, $solicitud->fresh()->estado);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'gasto.anulacion_retirada')->count());
        $this->autorizarAnulacionGasto($gasto, $solicitud)->assertSessionHasErrors('solicitud');
        $this->assertSame(EstadoGasto::Confirmado, $gasto->fresh()->estado);

        // Una solicitud nueva es posible; un gasto en borrador no admite solicitud.
        $nueva = $this->solicitudAnulacion($gasto);
        $this->assertNotSame($solicitud->id, $nueva->id);
        $this->post(route('operaciones.presupuesto.gastos.store', $this->operacion), [
            'concepto' => 'Borrador', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '10',
            'compromiso_presupuestario_id' => $gasto->compromiso_presupuestario_id, 'token_envio' => (string) Str::uuid(),
        ]);
        $borrador = Gasto::query()->where('estado', EstadoGasto::Borrador->value)->latest('id')->firstOrFail();
        $this->solicitarAnulacionGasto($borrador)->assertSessionHasErrors('motivo_anulacion');
    }

    public function test_d08_un_pago_registrado_despues_de_solicitar_impide_autorizar(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('1000')->id);
        $solicitud = $this->solicitudAnulacion($gasto);
        $this->pagoRegistrado($gasto, '100');
        $this->autorizarAnulacionGasto($gasto, $solicitud)->assertSessionHasErrors('motivo_anulacion');
        $this->assertSame(EstadoGasto::Confirmado, $gasto->fresh()->estado);
        $this->assertSame(SolicitudAnulacionGasto::SOLICITADA, $solicitud->fresh()->estado);
    }

    public function test_d08_ids_ajenos_y_llamadas_directas(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('2000');
        $a = $this->gastoConfirmado('100', $compromiso->id);
        $b = $this->gastoConfirmado('200', $compromiso->id);
        $solicitud = $this->solicitudAnulacion($a);
        // La solicitud de otro gasto no se resuelve por la URL de este.
        $this->autorizarAnulacionGasto($b, $solicitud)->assertNotFound();
        $this->assertSame(EstadoGasto::Confirmado, $a->fresh()->estado);
        try {
            app(GestionGastos::class)->autorizarAnulacion($this->auditor, $this->operacion, $a->id, $solicitud->id, (string) Str::uuid());
            $this->fail('La Action debía reautorizar.');
        } catch (AuthorizationException) {
        }
        $this->assertSame(SolicitudAnulacionGasto::SOLICITADA, $solicitud->fresh()->estado);
    }

    public function test_d08_y_d14_la_base_protege_las_solicitudes(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('1000');
        $gasto = $this->gastoConfirmado('100', $compromiso->id);
        $solicitud = $this->solicitudAnulacion($gasto);
        $cierre = $this->solicitudCierre($this->compromisoPropuesto('50'));

        $casos = [
            // Alta que no nace «solicitada».
            fn () => DB::table('solicitudes_anulacion_gasto')->insert(['gasto_id' => $gasto->id, 'motivo' => 'x', 'huella' => str_repeat('a', 64),
                'estado' => 'autorizada', 'solicitado_por_id' => $this->laura->id, 'solicitado_at' => now(), 'token_envio' => (string) Str::uuid(),
                'autorizado_por_id' => $this->sofia->id, 'autorizado_at' => now(), 'token_decision' => (string) Str::uuid()]),
            // Autorización por el propio solicitante o sin datos de decisión.
            fn () => DB::table('solicitudes_anulacion_gasto')->where('id', $solicitud->id)->update(['estado' => 'autorizada', 'abierta_gasto_id' => null,
                'autorizado_por_id' => $this->laura->id, 'autorizado_at' => now(), 'token_decision' => (string) Str::uuid()]),
            fn () => DB::table('solicitudes_cierre_compromiso')->where('id', $cierre->id)->update(['estado' => 'autorizada', 'abierta_compromiso_presupuestario_id' => null]),
            // Contenido inmutable y sin borrado.
            fn () => DB::table('solicitudes_anulacion_gasto')->where('id', $solicitud->id)->update(['motivo' => 'Motivo reescrito']),
            fn () => DB::table('solicitudes_cierre_compromiso')->where('id', $cierre->id)->update(['tipo' => 'liberacion']),
            fn () => DB::table('solicitudes_anulacion_gasto')->where('id', $solicitud->id)->delete(),
            // Una segunda solicitud abierta para el mismo gasto.
            fn () => DB::table('solicitudes_anulacion_gasto')->insert(['gasto_id' => $gasto->id, 'abierta_gasto_id' => $gasto->id, 'motivo' => 'Duplicada',
                'huella' => str_repeat('b', 64), 'estado' => 'solicitada', 'solicitado_por_id' => $this->laura->id, 'solicitado_at' => now(),
                'token_envio' => (string) Str::uuid()]),
        ];
        foreach ($casos as $i => $caso) {
            try {
                $caso();
                $this->fail("El caso {$i} debía rechazarse en la base.");
            } catch (QueryException $e) {
                $this->assertMatchesRegularExpression('/inconsistente|inmutable|protegido|UNIQUE/i', $e->getMessage());
            }
        }
        $this->autorizarAnulacionGasto($gasto, $solicitud)->assertSessionHasNoErrors();
        try {
            DB::table('solicitudes_anulacion_gasto')->where('id', $solicitud->id)->update(['estado' => 'retirada', 'retirado_por_id' => $this->laura->id,
                'retirado_at' => now(), 'token_retiro' => (string) Str::uuid(), 'autorizado_por_id' => null, 'autorizado_at' => null, 'token_decision' => null]);
            $this->fail('Una solicitud autorizada es definitiva.');
        } catch (QueryException $e) {
            $this->assertMatchesRegularExpression('/inmutable|inconsistente/', $e->getMessage());
        }
        $migracion = require database_path('migrations/2028_02_02_000001_crear_autorizaciones_anulacion_cierre_compromiso.php');
        $this->expectException(RuntimeException::class);
        $migracion->down();
    }

    // ---------------------------------------------------------------- D-14

    public function test_d14_cancelacion_sin_gastos_requiere_aprobador_independiente(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('3000');
        $solicitud = $this->solicitudCierre($compromiso);
        $this->assertSame(EstadoCompromiso::Activo, $compromiso->fresh()->estado);
        $this->assertMontos('3000', '7000');
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee('data-cierre-compromiso-pendiente', false)->assertDontSee('data-autorizar-cierre-compromiso', false);
        $this->actingAs($this->sofia)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee('data-autorizar-cierre-compromiso', false);

        $this->autorizarCierreCompromiso($compromiso, $solicitud)->assertSessionHasNoErrors();
        $compromiso->refresh();
        $this->assertSame([EstadoCompromiso::Cancelado, $this->sofia->id], [$compromiso->estado, (int) $compromiso->cerrado_por_id]);
        $this->assertMontos('0', '10000');
        $this->assertSame(SolicitudCierreCompromiso::AUTORIZADA, $solicitud->fresh()->estado);
        $this->assertSame($this->sofia->id, (int) $compromiso->movimientos()->where('tipo', 'cancelacion')->sole()->actor_id);
        foreach (['compromiso.cierre_solicitado', 'compromiso.cierre_autorizado'] as $accion) {
            $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', $accion)->count(), $accion);
        }
    }

    public function test_d14_roles_solicitante_y_compromiso_modificado_no_autorizan(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('3000');
        foreach ([$this->admin, $this->auditor, $this->pedro, $this->otroSupervisor] as $actor) {
            $this->solicitarCierreCompromiso($compromiso, actor: $actor)->assertForbidden();
        }
        $solicitud = $this->solicitudCierre($compromiso, 'liberacion');
        foreach ([$this->admin, $this->laura, $this->auditor, $this->pedro, $this->otroSupervisor, $this->marta] as $actor) {
            $this->autorizarCierreCompromiso($compromiso, $solicitud, $actor)->assertForbidden();
        }
        $this->designar($this->laura, FacultadEconomica::Aprobador);
        $this->autorizarCierreCompromiso($compromiso, $solicitud, $this->laura)->assertSessionHasErrorsIn('compromiso', 'estado');
        // Un cambio del compromiso después de solicitar invalida la solicitud (huella).
        $this->ajustarCompromiso($compromiso, 'incremento', '100')->assertSessionHasNoErrors();
        $this->autorizarCierreCompromiso($compromiso, $solicitud)->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->assertStringContainsString('cambió', (string) session('errors')->getBag('compromiso')->first('estado'));
        $this->assertSame(EstadoCompromiso::Activo, $compromiso->fresh()->estado);
        $this->assertSame(SolicitudCierreCompromiso::SOLICITADA, $solicitud->fresh()->estado);
    }

    public function test_d14_retiro_unica_abierta_idempotencia_y_reglas_de_cierre(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('3000');
        $solicitud = $this->solicitudCierre($compromiso);
        $this->solicitarCierreCompromiso($compromiso, 'liberacion', motivo: 'Otra solicitud')->assertSessionHasErrorsIn('compromiso', 'estado');
        $retirar = fn (string $token) => $this->actingAs($this->laura)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.compromisos.cierres.retirar', [$this->operacion, $compromiso->id, $solicitud->id]), ['token_envio' => $token]);
        $token = (string) Str::uuid();
        $retirar($token)->assertSessionHasNoErrors();
        $retirar(strtoupper($token))->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'compromiso.cierre_retirado')->count());
        $this->autorizarCierreCompromiso($compromiso, $solicitud)->assertSessionHasErrorsIn('compromiso', 'estado');

        // Autorización idempotente con el mismo token.
        $nueva = $this->solicitudCierre($compromiso);
        $decision = (string) Str::uuid();
        $this->autorizarCierreCompromiso($compromiso, $nueva, token: $decision)->assertSessionHasNoErrors();
        $this->autorizarCierreCompromiso($compromiso, $nueva, token: strtoupper($decision))->assertSessionHasNoErrors();
        $this->assertSame(1, $compromiso->movimientos()->where('tipo', 'cancelacion')->count());

        // Las reglas de cierre se aplican al solicitar: un propuesto no se libera; uno con gastos confirmados no se cierra.
        $propuesto = $this->compromisoPropuesto('100');
        $this->solicitarCierreCompromiso($propuesto, 'liberacion')->assertSessionHasErrorsIn('compromiso', 'estado');
        $conGasto = $this->compromisoActivo('500');
        $this->gastoConfirmado('100', $conGasto->id);
        $this->solicitarCierreCompromiso($conGasto)->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->assertSame(0, SolicitudCierreCompromiso::query()->whereIn('compromiso_presupuestario_id', [$propuesto->id, $conGasto->id])->count());
    }

    public function test_d14_ids_ajenos_y_llamadas_directas(): void
    {
        $this->autorizado('10000');
        $a = $this->compromisoActivo('1000');
        $b = $this->compromisoActivo('1000');
        $solicitud = $this->solicitudCierre($a);
        $this->autorizarCierreCompromiso($b, $solicitud)->assertNotFound();
        try {
            app(GestionCierreCompromiso::class)->autorizar($this->laura, $this->operacion, $a->id, $solicitud->id, (string) Str::uuid());
            $this->fail('La Action debía reautorizar.');
        } catch (AuthorizationException) {
        }
        try {
            app(GestionCierreCompromiso::class)->solicitar($this->auditor, $this->operacion, $a->id, TipoMovimientoCompromiso::Cancelacion, 'Llamada directa', (string) Str::uuid());
            $this->fail('La Action debía reautorizar.');
        } catch (AuthorizationException) {
        }
        $this->assertSame(EstadoCompromiso::Activo, $a->fresh()->estado);
        $this->assertSame(SolicitudCierreCompromiso::SOLICITADA, $solicitud->fresh()->estado);
    }

    public function test_d14_cancelar_la_orden_retira_la_solicitud_abierta_de_un_propuesto(): void
    {
        $this->autorizado('10000');
        $propuesto = $this->compromisoPropuesto('400');
        $solicitud = $this->solicitudCierre($propuesto);
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::Cancelada, $this->operacion->fresh()->estado);
        $this->assertSame(EstadoCompromiso::Cancelado, $propuesto->fresh()->estado);
        $this->assertSame(SolicitudCierreCompromiso::RETIRADA, $solicitud->fresh()->estado);
        $this->assertNull($solicitud->fresh()->autorizado_por_id);
    }

    public function test_d14_la_reduccion_requiere_aprobador_independiente_y_no_tiene_entrada_directa(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('3000');
        // Llamada directa a la Action: la reducción ya no se aplica sin autorización.
        try {
            app(AjustarCompromiso::class)->ejecutar($this->laura, $this->operacion, $compromiso->id, TipoMovimientoCompromiso::Reduccion, '2999.99', 'Reducción directa', (string) Str::uuid());
            $this->fail('La reducción directa debía rechazarse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('tipo', $e->errors());
        }
        $this->solicitarAjusteCompromiso($compromiso, 'reduccion', '2999.99')->assertSessionHasNoErrors();
        $this->flushSession();
        $solicitud = SolicitudCierreCompromiso::query()->where('abierta_compromiso_presupuestario_id', $compromiso->id)->sole();
        $this->assertSame(['reduccion', '2999.99'], [$solicitud->tipo, (string) Dinero::normalizar($solicitud->importe)]);
        $this->assertMontos('3000', '7000');
        $this->actingAs($this->sofia)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee('Reducción (liberación parcial)')->assertSee('data-autorizar-cierre-compromiso', false);

        // Independencia: la solicitante, aun designada aprobadora, no autoriza; los demás roles no tienen la facultad.
        foreach ([$this->admin, $this->auditor, $this->pedro, $this->otroSupervisor, $this->marta] as $actor) {
            $this->autorizarCierreCompromiso($compromiso, $solicitud, $actor)->assertForbidden();
        }
        $this->designar($this->laura, FacultadEconomica::Aprobador);
        $this->autorizarCierreCompromiso($compromiso, $solicitud, $this->laura)->assertSessionHasErrorsIn('compromiso', 'estado');
        // Otra reducción mientras hay una solicitud abierta se rechaza.
        $this->solicitarAjusteCompromiso($compromiso, 'reduccion', '10')->assertSessionHasErrorsIn('compromiso', 'estado');

        $decision = (string) Str::uuid();
        $this->autorizarCierreCompromiso($compromiso, $solicitud, token: $decision)->assertSessionHasNoErrors();
        $this->autorizarCierreCompromiso($compromiso, $solicitud, token: strtoupper($decision))->assertSessionHasNoErrors();
        $compromiso->refresh();
        $this->assertSame([EstadoCompromiso::Activo, '0.01'], [$compromiso->estado, (string) Dinero::normalizar($compromiso->importe_vigente)]);
        $this->assertMontos('0.01', '9999.99');
        $movimiento = $compromiso->movimientos()->where('tipo', 'reduccion')->sole();
        $this->assertSame([$this->sofia->id, '2999.99'], [(int) $movimiento->actor_id, (string) Dinero::normalizar($movimiento->importe)]);
        $this->assertSame(SolicitudCierreCompromiso::AUTORIZADA, $solicitud->fresh()->estado);
    }

    public function test_d14_reduccion_rechazada_por_cambio_reglas_o_base(): void
    {
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('3000');
        // Reglas al solicitar: no reduce el total (usar liberar); con gastos confirmados exige evidencia (B-07, D-11 provisional).
        $this->solicitarAjusteCompromiso($compromiso, 'reduccion', '3000')->assertSessionHasErrorsIn('compromiso', 'importe');
        $conGasto = $this->compromisoActivo('500');
        $this->gastoConfirmado('100', $conGasto->id);
        $this->solicitarAjusteCompromiso($conGasto, 'reduccion', '50')->assertSessionHasErrorsIn('compromiso', 'archivo');
        $this->assertSame(0, SolicitudCierreCompromiso::query()->count());

        // Un incremento posterior a la solicitud invalida su huella.
        $this->solicitarAjusteCompromiso($compromiso, 'reduccion', '500')->assertSessionHasNoErrors();
        $this->flushSession();
        $solicitud = SolicitudCierreCompromiso::query()->sole();
        $this->ajustarCompromiso($compromiso, 'incremento', '100')->assertSessionHasNoErrors();
        $this->autorizarCierreCompromiso($compromiso, $solicitud)->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->assertSame('3100.00', (string) Dinero::normalizar($compromiso->fresh()->importe_vigente));

        // Base: la reducción exige importe; liberar o cancelar no lo admiten; el importe es inmutable.
        $base = ['compromiso_presupuestario_id' => $conGasto->id, 'abierta_compromiso_presupuestario_id' => $conGasto->id, 'motivo' => 'x',
            'huella' => str_repeat('d', 64), 'estado' => 'solicitada', 'solicitado_por_id' => $this->laura->id, 'solicitado_at' => now()];
        foreach ([['tipo' => 'reduccion', 'importe' => null], ['tipo' => 'reduccion', 'importe' => '0'], ['tipo' => 'liberacion', 'importe' => '10']] as $i => $caso) {
            try {
                DB::table('solicitudes_cierre_compromiso')->insert($base + $caso + ['token_envio' => (string) Str::uuid()]);
                $this->fail("El caso {$i} debía rechazarse.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('inconsistente', $e->getMessage());
            }
        }
        try {
            DB::table('solicitudes_cierre_compromiso')->where('id', $solicitud->id)->update(['importe' => '1.00']);
            $this->fail('El importe solicitado es inmutable.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('inmutable', $e->getMessage());
        }
    }
    // ---------------------------------------------------------------- Cierre financiero

    public function test_solicitudes_abiertas_impiden_confirmar_el_cierre_financiero(): void
    {
        $this->ordenConciliable();
        $this->solicitarHttp()->assertSessionHasNoErrors();
        $cierre = CierreFinanciero::query()->sole();
        $compromiso = CompromisoPresupuestario::query()->firstOrFail();
        // Solicitud abierta registrada directamente (el compromiso ya respalda gastos y la Action no la admitiría).
        $abierta = (new SolicitudCierreCompromiso)->forceFill(['compromiso_presupuestario_id' => $compromiso->id,
            'abierta_compromiso_presupuestario_id' => $compromiso->id, 'tipo' => 'liberacion', 'motivo' => 'Escenario de bloqueo',
            'huella' => str_repeat('c', 64), 'estado' => SolicitudCierreCompromiso::SOLICITADA, 'solicitado_por_id' => $this->laura->id,
            'solicitado_at' => now(), 'token_envio' => (string) Str::uuid()]);
        $abierta->save();
        $confirmar = fn () => $this->actingAs($this->marta)->from(route('operaciones.conciliacion.show', $this->operacion))
            ->post(route('operaciones.conciliacion.confirmar', [$this->operacion, $cierre->id]), [
                'token_envio' => (string) Str::uuid(), 'huella' => $cierre->huella, 'confirmacion_cierre' => '1']);
        $confirmar()->assertSessionHasErrors('cierre');
        $this->assertStringContainsString('pendiente de autorización', (string) session('errors')->first('cierre'));
        $this->assertSame(EstadoCierreFinanciero::PendienteAutorizacion, $cierre->fresh()->estado);

        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.compromisos.cierres.retirar', [$this->operacion, $compromiso->id, $abierta->id]),
            ['token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->flushSession();
        $confirmar()->assertSessionHasNoErrors();
        $this->assertSame(EstadoCierreFinanciero::Confirmado, $cierre->fresh()->estado);
    }
}
