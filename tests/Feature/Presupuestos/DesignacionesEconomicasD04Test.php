<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Areas\ActualizarArea;
use App\Actions\Operaciones\CambiarEstadoOperacion;
use App\Actions\Operaciones\DecidirAutorizacion;
use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Actions\Presupuestos\RevocarDesignacionesEconomicas;
use App\Actions\Procesos\CambiarAcceso;
use App\Actions\Usuarios\AjustarResponsabilidadesDeArea;
use App\Actions\Usuarios\CambiarEstadoUsuario;
use App\Enums\ActoDesignacion;
use App\Enums\CausaRevocacionDesignacion;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\FacultadEconomica;
use App\Models\DesignacionEconomica;
use App\Models\Operacion;
use App\Models\SolicitudAutorizacion;
use App\Models\User;
use App\Queries\Presupuestos\FacultadesEconomicas;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * D-04 §2.4 (D3, D4, D5, D6, D11). Pruebas en SQLite en memoria; la concurrencia real (bloqueos FOR UPDATE, CHECK)
 * queda pendiente de certificar en Percona 8.4.
 */
class DesignacionesEconomicasD04Test extends TestCase
{
    use ContextoPresupuestos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
    }

    protected function designacionesDelEscenario(): bool
    {
        return false;
    }

    private function datos(User $usuario, FacultadEconomica $facultad = FacultadEconomica::Gestor, array $cambios = []): array
    {
        return $cambios + ['user_id' => $usuario->id, 'facultad' => $facultad->value, 'area_id' => $this->area->id,
            'proceso_id' => $this->procesoOrden->id, 'operacion_id' => null, 'excepcional' => false,
            'vigente_desde' => now()->format('Y-m-d H:i:s'), 'vigente_hasta' => null,
            'motivo' => 'Designación para el proceso de prueba.'];
    }

    private function designar(User $usuario, FacultadEconomica $facultad = FacultadEconomica::Gestor, array $cambios = []): DesignacionEconomica
    {
        return app(GestionarDesignacionEconomica::class)->designar($this->admin, $this->datos($usuario, $facultad, $cambios));
    }

    private function excepcion(User $usuario, int $actoId, array $cambios = []): array
    {
        return $this->datos($usuario, FacultadEconomica::Aprobador, $cambios + [
            'excepcional' => true, 'proceso_id' => null, 'operacion_id' => $this->operacion->id,
            'acto_tipo' => ActoDesignacion::SolicitudPresupuestaria->value, 'acto_id' => $actoId,
            'vigente_hasta' => now()->addDays(2)->format('Y-m-d H:i:s'), 'motivo' => 'Ausencia de aprobadores independientes del área.',
        ]);
    }

    private function rechaza(array $datos, string $campo): void
    {
        try {
            app(GestionarDesignacionEconomica::class)->designar($this->admin, $datos);
            $this->fail("Se esperaba un error en «{$campo}».");
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($campo, $error->errors());
        }
    }

    /** Laura gestiona y presenta; Sofía es la aprobadora ordinaria del área. */
    private function solicitudPendiente(): SolicitudAutorizacion
    {
        $this->designar($this->laura);
        $this->designar($this->sofia, FacultadEconomica::Aprobador);
        $this->presentado();

        return SolicitudAutorizacion::query()->sole();
    }

    public function test_revocacion_manual_efectiva_idempotente_y_sin_reactivacion(): void
    {
        $accion = app(GestionarDesignacionEconomica::class);
        $this->assertFalse($this->laura->can('gestionarPresupuesto', $this->operacion));
        $primera = $this->designar($this->laura);
        $this->assertTrue($this->laura->can('gestionarPresupuesto', $this->operacion));

        $accion->revocar($this->admin, $primera, 'Termina la facultad de prueba.');
        $accion->revocar($this->admin, $primera, 'Segunda revocación por doble envío.');
        $this->assertFalse($this->laura->can('gestionarPresupuesto', $this->operacion));
        $primera->refresh();
        $this->assertSame(CausaRevocacionDesignacion::Manual, $primera->causa_revocacion);
        $this->assertNull($primera->clave_alcance);
        $this->assertSame(['designada', 'revocada'], $primera->eventos()->orderBy('id')->pluck('accion')->all());

        // D11: la nueva designación del mismo alcance es otra fila; la anterior conserva sus parámetros.
        $segunda = $this->designar($this->laura);
        $this->assertNotSame($primera->id, $segunda->id);
        $this->assertSame(2, DesignacionEconomica::query()->count());
        $this->assertFalse($primera->fresh()->activa);
        $this->assertSame((int) $this->procesoOrden->id, (int) $primera->fresh()->proceso_id);

        // Una revocada no puede reactivarse ni siquiera escribiendo directamente la fila.
        $this->expectException(QueryException::class);
        $primera->forceFill(['activa' => true, 'clave_alcance' => 'x', 'revocada_at' => null, 'causa_revocacion' => null])->save();
    }

    public function test_solo_el_administrador_designa_y_solo_a_supervisores_activos(): void
    {
        foreach ([$this->admin, $this->pedro, $this->auditor] as $usuario) {
            $this->rechaza($this->datos($usuario), 'user_id');
        }
        $this->assertDatabaseCount('designaciones_economicas', 0);
        $this->expectException(AuthorizationException::class);
        app(GestionarDesignacionEconomica::class)->designar($this->laura, $this->datos($this->sofia));
    }

    public function test_d3_sin_limites_monetarios_en_esquema_ni_en_formulario(): void
    {
        $columnas = DB::getSchemaBuilder()->getColumnListing('designaciones_economicas');
        $this->assertNotContains('limite_importe', $columnas);
        $this->assertNotContains('moneda_id', $columnas);
        $this->actingAs($this->admin)->get(route('designaciones-economicas.index'))->assertOk()->assertDontSee('limite_importe', false);
        // Un campo de límite enviado se ignora: no forma parte de los datos validados.
        $this->actingAs($this->admin)->post(route('designaciones-economicas.store'), $this->datos($this->sofia, FacultadEconomica::Aprobador)
            + ['limite_importe' => '1.00'])->assertSessionHasNoErrors();
        $this->assertTrue(app(FacultadesEconomicas::class)->tiene($this->sofia, $this->operacion, FacultadEconomica::Aprobador));
    }

    public function test_vigencia_retroactiva_se_rechaza_salvo_el_margen_tecnico(): void
    {
        $this->rechaza($this->datos($this->laura, cambios: ['vigente_desde' => now()->subHour()->format('Y-m-d H:i:s')]), 'vigente_desde');
        $this->actingAs($this->admin)->post(route('designaciones-economicas.store'),
            $this->datos($this->laura, cambios: ['vigente_desde' => now()->subDay()->format('Y-m-d H:i:s')]))->assertSessionHasErrors('vigente_desde');
        $this->designar($this->laura, cambios: ['vigente_desde' => now()->subMinutes(2)->format('Y-m-d H:i:s')]);
        $this->assertDatabaseCount('designaciones_economicas', 1);
    }

    public function test_designacion_vencida_o_cuenta_inactiva_no_concede_acceso(): void
    {
        $this->designar($this->laura, cambios: ['vigente_hasta' => now()->addHour()->format('Y-m-d H:i:s')]);
        $this->assertTrue($this->laura->can('gestionarPresupuesto', $this->operacion));
        $this->travel(2)->hours();
        $this->assertFalse($this->laura->fresh()->can('gestionarPresupuesto', $this->operacion));
        $this->travelBack();
        $this->laura->forceFill(['activo' => false])->save();
        $this->assertFalse($this->laura->fresh()->can('gestionarPresupuesto', $this->operacion));
    }

    public function test_d11_cuenta_desactivada_revoca_y_reactivar_la_cuenta_no_restaura(): void
    {
        $designacion = $this->designar($this->sofia, FacultadEconomica::Aprobador);
        app(CambiarEstadoUsuario::class)->ejecutar($this->admin, $this->sofia, false);
        $this->assertSame(CausaRevocacionDesignacion::CuentaInactiva, $designacion->fresh()->causa_revocacion);

        app(CambiarEstadoUsuario::class)->ejecutar($this->admin, $this->sofia->fresh(), true);
        $this->area->supervisores()->syncWithoutDetaching([$this->sofia->id]);
        $this->assertFalse($designacion->fresh()->activa);
        $this->assertFalse(app(FacultadesEconomicas::class)->tiene($this->sofia->fresh(), $this->operacion, FacultadEconomica::Aprobador));
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'usuario.designacion_economica_revocada', 'user_id' => $this->sofia->id]);
    }

    public function test_d11_perdida_del_rol_revoca_y_restaurar_el_rol_no_reactiva(): void
    {
        $designacion = $this->designar($this->sofia, FacultadEconomica::Aprobador);
        DB::transaction(function () {
            app(AjustarResponsabilidadesDeArea::class)->aplicar($this->admin, $this->sofia, 'operador', true,
                $this->sofia->area_id === null ? null : (int) $this->sofia->area_id, 'rol');
            $this->sofia->forceFill(['rol' => 'operador'])->save();
        });
        $this->assertSame(CausaRevocacionDesignacion::PerdidaRol, $designacion->fresh()->causa_revocacion);

        $this->sofia->forceFill(['rol' => 'supervisor'])->save();
        $this->area->supervisores()->syncWithoutDetaching([$this->sofia->id]);
        $this->assertFalse(app(FacultadesEconomicas::class)->tiene($this->sofia->fresh(), $this->operacion, FacultadEconomica::Aprobador));
    }

    public function test_d11_salida_del_area_y_perdida_del_proceso_revocan_solo_lo_que_corresponde(): void
    {
        $porArea = $this->designar($this->sofia, FacultadEconomica::Aprobador, ['proceso_id' => null]);
        $porProceso = $this->designar($this->sofia, FacultadEconomica::Conciliador);

        app(CambiarAcceso::class)->ejecutar($this->admin, $this->procesoOrden, $this->sofia, false);
        $this->assertSame(CausaRevocacionDesignacion::PerdidaProceso, $porProceso->fresh()->causa_revocacion);
        $this->assertTrue($porArea->fresh()->activa, 'La designación de toda el área no se limita a ese proceso.');
        app(CambiarAcceso::class)->ejecutar($this->admin, $this->procesoOrden, $this->sofia, true);
        $this->assertFalse($porProceso->fresh()->activa, 'Recuperar el proceso no reactiva la designación.');

        $supervisores = $this->area->supervisores()->pluck('users.id')->map(fn ($id) => (int) $id)->reject(fn ($id) => $id === $this->sofia->id)->values()->all();
        app(ActualizarArea::class)->ejecutar($this->admin, $this->area, ['nombre' => $this->area->nombre, 'descripcion' => $this->area->descripcion,
            'responsable_id' => $this->area->responsable_id, 'supervisores' => $supervisores]);
        $this->assertSame(CausaRevocacionDesignacion::SalidaArea, $porArea->fresh()->causa_revocacion);
    }

    public function test_d11_orden_terminal_revoca_las_designaciones_de_esa_orden(): void
    {
        $deLaOrden = $this->designar($this->laura, cambios: ['operacion_id' => $this->operacion->id]);
        $general = $this->designar($this->laura, FacultadEconomica::Conciliador);
        app(CambiarEstadoOperacion::class)->ejecutar($this->laura, $this->operacion, EstadoOperacion::Cancelada, 'Cancelada en la prueba D11.');
        $this->assertSame(CausaRevocacionDesignacion::OrdenTerminal, $deLaOrden->fresh()->causa_revocacion);
        $this->assertTrue($general->fresh()->activa);
        $this->assertSame(0, app(RevocarDesignacionesEconomicas::class)->porOrdenTerminal($this->admin, $this->operacion->fresh()));
    }

    public function test_d4_excepcion_ligada_a_un_acto_pendiente_sin_acceso_general(): void
    {
        $solicitud = $this->solicitudPendiente();
        $externo = $this->otroSupervisor;
        $accesosAntes = DB::table('proceso_usuario')->where('user_id', $externo->id)->count();

        // Requisitos: acto, facultad del acto, vencimiento y supervisor ajeno al área.
        $this->rechaza($this->excepcion($externo, $solicitud->id, ['acto_id' => null]), 'excepcional');
        $this->rechaza($this->excepcion($externo, $solicitud->id, ['vigente_hasta' => null]), 'excepcional');
        $this->rechaza($this->excepcion($externo, $solicitud->id, ['facultad' => 'gestor']), 'facultad');
        $this->rechaza($this->excepcion($this->sofia, $solicitud->id), 'excepcional');
        $this->rechaza($this->excepcion($externo, $solicitud->id, ['acto_tipo' => ActoDesignacion::ConfirmacionGasto->value, 'facultad' => 'conciliador']), 'acto_id');

        $designacion = app(GestionarDesignacionEconomica::class)->designar($this->admin, $this->excepcion($externo, $solicitud->id));
        $facultades = app(FacultadesEconomicas::class);
        $this->assertFalse($facultades->tiene($externo, $this->operacion, FacultadEconomica::Aprobador));
        $this->assertTrue($facultades->tieneParaActo($externo, $this->operacion, ActoDesignacion::SolicitudPresupuestaria, $solicitud->id));
        $this->assertFalse($facultades->tieneParaActo($externo, $this->operacion, ActoDesignacion::SolicitudPresupuestaria, $solicitud->id + 1));
        $this->assertFalse($facultades->tieneParaActo($externo, $this->operacion, ActoDesignacion::SolicitudPago, $solicitud->id));
        // Sin listados ni `proceso_usuario`. Con B-01 integrada (Fase 6), mientras esté vigente y sin agotar abre el
        // presupuesto de esa orden (§2.4.1), pero no los gastos, pagos ni la conciliación (verDetalleEconomico).
        $this->assertNotContains($this->operacion->id, Operacion::query()->finanzasVisiblesPara($externo)->pluck('id')->all());
        $this->assertSame($accesosAntes, DB::table('proceso_usuario')->where('user_id', $externo->id)->count());
        $this->assertTrue($externo->can('verPresupuesto', $this->operacion));
        $this->assertFalse($externo->can('verDetalleEconomico', $this->operacion));
        $this->assertFalse($externo->can('autorizarPago', $this->operacion));
        $this->assertFalse($externo->can('confirmarGasto', $this->operacion));

        // Se agota al decidirse el acto aunque no haya vencido, y no se traslada a otra solicitud.
        app(DecidirAutorizacion::class)->ejecutar($this->sofia, $this->operacion, $solicitud, EstadoSolicitudAutorizacion::Devuelta, 'Ajustar partidas.');
        $designacion->refresh();
        $this->assertFalse($designacion->activa);
        $this->assertSame(CausaRevocacionDesignacion::ActoAgotado, $designacion->causa_revocacion);
        $this->assertTrue($designacion->vigente_hasta->isFuture());
        $this->assertFalse($externo->fresh()->can('verPresupuesto', $this->operacion));
        $this->rechaza($this->excepcion($externo, $solicitud->id), 'acto_id');
    }

    public function test_d4_idor_acto_de_otra_orden_por_formulario(): void
    {
        $solicitud = $this->solicitudPendiente();
        $ajena = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)
            ->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31', 'proceso_id' => $this->procesoOrden->id]);
        $this->actingAs($this->admin)->post(route('designaciones-economicas.store'),
            $this->excepcion($this->otroSupervisor, $solicitud->id, ['operacion_id' => $ajena->id]))->assertSessionHasErrors('acto_id');
        $this->actingAs($this->laura)->post(route('designaciones-economicas.store'),
            $this->excepcion($this->otroSupervisor, $solicitud->id))->assertForbidden();
        $this->assertDatabaseCount('designaciones_economicas', 2);
    }

    /** Fase 6 (integración con B-01): el designado excepcional decide su acto por la ruta real y la excepción se agota. */
    public function test_d4_designado_excepcional_decide_su_acto_y_la_excepcion_se_agota(): void
    {
        $solicitud = $this->solicitudPendiente();
        $designacion = app(GestionarDesignacionEconomica::class)->designar($this->admin, $this->excepcion($this->otroSupervisor, $solicitud->id));

        $this->actingAs($this->otroSupervisor)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee('Registrar decisión')->assertDontSee('Ver gastos y comprobantes');
        $this->actingAs($this->otroSupervisor)->get(route('operaciones.presupuesto.gastos.index', $this->operacion))->assertForbidden();
        $this->decidir($this->otroSupervisor, 'aprobada')->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(EstadoSolicitudAutorizacion::Aprobada, $solicitud->fresh()->estado);
        $this->assertSame((int) $this->otroSupervisor->id, (int) $solicitud->fresh()->decidida_por_id);
        $this->assertSame(CausaRevocacionDesignacion::ActoAgotado, $designacion->fresh()->causa_revocacion);
        // Agotada: ya no abre el presupuesto ni decide otra solicitud.
        $this->actingAs($this->otroSupervisor)->get(route('operaciones.presupuesto.show', $this->operacion))->assertForbidden();
        $this->assertFalse($this->otroSupervisor->fresh()->can('decidirPresupuesto', $this->operacion));
    }

    public function test_d5_quien_edito_partidas_de_la_version_no_la_decide_y_d6_avisa_al_administrador(): void
    {
        $this->designar($this->laura);
        $this->designar($this->sofia);
        $this->designar($this->sofia, FacultadEconomica::Aprobador);
        $this->crear()->assertSessionHasNoErrors();
        $this->partida(['concepto' => 'Cable', 'precio_unitario' => '500'])->assertSessionHasNoErrors();
        $this->partida(['concepto' => 'Tubo', 'precio_unitario' => '300'], $this->sofia)->assertSessionHasNoErrors();
        $this->presentar()->assertSessionHasNoErrors();
        $solicitud = SolicitudAutorizacion::query()->sole();

        try {
            app(DecidirAutorizacion::class)->ejecutar($this->sofia, $this->operacion, $solicitud, EstadoSolicitudAutorizacion::Aprobada, null);
            $this->fail('Quien editó partidas no puede decidir la versión.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('participaste', $error->errors()['decision'][0]);
        }
        $this->assertSame(EstadoSolicitudAutorizacion::Pendiente, $solicitud->fresh()->estado);

        // D6: ningún aprobador independiente; se avisa al Administrador sin importes ni partidas.
        $this->assertSame(0, DatabaseNotification::query()->where('type', 'autorizacion.solicitada')->count());
        $aviso = DatabaseNotification::query()->where('type', 'economico.sin_decisor')->sole();
        $this->assertSame($this->admin->id, (int) $aviso->notifiable_id);
        $texto = json_encode($aviso->data, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString($this->operacion->codigo, $texto);
        foreach (['500', '300', '800', 'Cable', 'Tubo'] as $sensible) {
            $this->assertStringNotContainsString($sensible, $texto);
        }
    }

    public function test_d6_con_aprobador_independiente_no_se_avisa_al_administrador(): void
    {
        $this->solicitudPendiente();
        $this->assertSame(0, DatabaseNotification::query()->where('type', 'economico.sin_decisor')->count());
        $this->assertSame([$this->sofia->id], DatabaseNotification::query()->where('type', 'autorizacion.solicitada')
            ->pluck('notifiable_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_el_alcance_financiero_agregado_no_hereda_la_lectura_operativa_global(): void
    {
        $this->designar($this->laura);
        $ajena = Operacion::factory()->en($this->otraArea, $this->otroSupervisor)->create();

        $ids = fn (User $usuario) => Operacion::query()->finanzasVisiblesPara($usuario)->pluck('id')->all();
        $this->assertContains($this->operacion->id, $ids($this->admin));
        $this->assertContains($ajena->id, $ids($this->admin));
        $this->assertSame([$this->operacion->id], $ids($this->laura));
        $this->assertSame([$this->operacion->id], $ids($this->auditor));
        $this->assertSame([], $ids($this->pedro));

        $this->procesoOrden->usuarios()->updateExistingPivot($this->auditor->id, ['activo' => false]);
        $this->assertSame([], $ids($this->auditor));
    }

    public function test_las_rutas_administrativas_revalidan_el_rol_y_conservan_el_historial(): void
    {
        $ruta = route('designaciones-economicas.index');
        $this->actingAs($this->laura)->get($ruta)->assertForbidden();
        $this->actingAs($this->admin)->get($ruta)->assertOk();
        $this->actingAs($this->laura)->post(route('designaciones-economicas.store'), $this->datos($this->sofia))->assertForbidden();
        $this->actingAs($this->admin)->post(route('designaciones-economicas.store'), $this->datos($this->sofia))->assertRedirect($ruta);
        $designacion = DesignacionEconomica::query()->sole();
        $this->assertSame($this->admin->id, $designacion->eventos()->sole()->actor_id);
        $this->actingAs($this->laura)->patch(route('designaciones-economicas.revocar', $designacion), [
            'motivo' => 'Revocación de prueba documentada.',
        ])->assertForbidden();
        $this->actingAs($this->admin)->patch(route('designaciones-economicas.revocar', $designacion), ['motivo' => 'corto'])
            ->assertSessionHasErrors('motivo');
        $this->actingAs($this->admin)->patch(route('designaciones-economicas.revocar', $designacion), [
            'motivo' => 'Revocación de prueba documentada.',
        ])->assertRedirect($ruta);
        $this->assertSame(2, $designacion->eventos()->count());
        $this->assertFalse($designacion->fresh()->activa);
        $this->actingAs($this->admin)->get($ruta)->assertOk()->assertSee('Revocación del Administrador');
    }
}
