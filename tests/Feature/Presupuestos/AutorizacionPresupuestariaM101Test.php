<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Operaciones\DecidirAutorizacion;
use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\EstadoVersionPresupuesto;
use App\Enums\TipoAutorizacion;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Models\Proyecto;
use App\Models\SolicitudAutorizacion;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use App\Queries\Presupuestos\ControlFinancieroCierre;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * M10.1 (RF-085): autorización presupuestaria sobre el motor M5.3 (sin motor propio), separación de funciones,
 * bloqueo del inicio de ejecución, compatibilidad histórica, integración con M6/M8 y concurrencia.
 */
class AutorizacionPresupuestariaM101Test extends TestCase
{
    use ContextoPresupuestos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
    }

    public function test_presentar_crea_una_solicitud_m53_presupuestaria_con_alcance_y_huella(): void
    {
        $version = $this->presentado();
        $solicitud = SolicitudAutorizacion::query()->sole();

        $this->assertSame([TipoAutorizacion::Presupuestaria, 1, EstadoSolicitudAutorizacion::Pendiente, $this->laura->id],
            [$solicitud->tipo, $solicitud->numero, $solicitud->estado, (int) $solicitud->solicitada_por_id]);
        $this->assertSame([$version->id, 1, 'XTS', '800.00'], [$solicitud->alcance['version_id'], $solicitud->alcance['version_numero'],
            $solicitud->alcance['moneda'], $solicitud->alcance['total']]);
        $this->assertSame(['500.00', '300.00'], array_column($solicitud->alcance['partidas'], 'importe'));
        $this->assertSame(64, strlen($solicitud->huella));
        $this->assertSame([EstadoVersionPresupuesto::Presentada, $solicitud->id, $this->laura->id],
            [$version->estado, (int) $version->solicitud_autorizacion_id, (int) $version->presentada_por_id]);

        // La técnica sigue sin solicitar: los estados de autorización son independientes.
        $this->assertNull(app(AutorizacionOrden::class)->ultima($this->operacion));
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()->assertSee('Autorización no solicitada');
        $this->assertSame(['solicitud_id' => $solicitud->id, 'solicitud_tipo' => 'presupuestaria', 'solicitud_numero' => 1],
            json_decode(DB::table('eventos_auditoria')->where('accion', 'operacion.autorizacion_solicitada')->value('valores'), true));

        // Presentar dos veces no crea otra solicitud.
        $this->presentar(null, $version->id)->assertSessionHasNoErrors();
        $this->assertSame(1, SolicitudAutorizacion::query()->count());
    }

    public function test_la_solicitud_presupuestaria_no_se_crea_desde_el_panel_tecnico(): void
    {
        $this->actingAs($this->laura)->post(route('operaciones.autorizaciones.store', $this->operacion), ['tipo' => 'presupuestaria'])
            ->assertSessionHasErrors('tipo');
        $this->assertSame(0, SolicitudAutorizacion::query()->count());
    }

    public function test_aprobador_designado_aprueba_y_la_decision_queda_auditada(): void
    {
        $this->presentado();
        $this->actingAs($this->sofia)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee(['Decidir la versión 1', 'Registrar decisión']);

        $this->decidir($this->sofia, 'aprobada')->assertRedirect(route('operaciones.presupuesto.show', $this->operacion))->assertSessionHasNoErrors();
        $version = $this->vigente();
        $this->assertSame([EstadoVersionPresupuesto::Aprobada, EstadoSolicitudAutorizacion::Aprobada, $this->sofia->id],
            [$version->estado, $version->solicitud->estado, (int) $version->solicitud->decidida_por_id]);
        $this->assertSame(['presupuesto.creado', 'presupuesto.partida_agregada', 'presupuesto.partida_agregada', 'presupuesto.presentado', 'presupuesto.aprobado', 'presupuesto.version_autorizada_cambiada'],
            DB::table('eventos_auditoria')->where('entidad_tipo', 'presupuesto')->orderBy('id')->pluck('accion')->all());
        $cambio = json_decode(DB::table('eventos_auditoria')->where('accion', 'presupuesto.version_autorizada_cambiada')->value('valores'), true);
        $this->assertSame(['antes' => null, 'despues' => $version->id], $cambio['version_autorizada_id']);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'operacion.autorizacion_decidida')->count());
    }

    public function test_devolver_y_rechazar_exigen_motivo_que_no_se_copia_a_la_auditoria(): void
    {
        $this->presentado();
        $this->decidir($this->sofia, 'devuelta')->assertSessionHasErrors('motivo');
        $this->decidir($this->sofia, 'devuelta', 'Falta cotización formal.')->assertSessionHasNoErrors();
        $this->assertSame(EstadoVersionPresupuesto::Devuelta, $this->vigente()->estado);
        $this->assertStringNotContainsString('cotización', (string) DB::table('eventos_auditoria')->where('accion', 'presupuesto.devuelto')->value('valores'));
    }

    public function test_quien_prepara_o_presenta_no_aprueba_y_el_administrador_no_puede_saltarse_la_aprobacion(): void
    {
        $this->presentado();
        // Laura supervisa la orden y presentó: no decide (aunque se la designe aprobadora).
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $this->laura->id]);
        $this->decidir($this->laura, 'aprobada')->assertForbidden();
        // El Administrador no aprueba.
        $this->decidir($this->admin, 'aprobada')->assertForbidden();
        $this->assertSame(EstadoVersionPresupuesto::Presentada, $this->vigente()->estado);

        // Sofía prepara una versión nueva y Laura la presenta: Sofía tampoco decide.
        $this->decidir($this->sofia, 'rechazada', 'No procede.')->assertSessionHasNoErrors();
        $this->nuevaVersion($this->sofia)->assertSessionHasNoErrors();
        $this->presentar($this->laura)->assertSessionHasNoErrors();
        $this->flushSession();
        $this->decidir($this->sofia, 'aprobada')->assertSessionHasErrors('decision');
        $this->assertSame(EstadoVersionPresupuesto::Presentada, $this->vigente()->estado);
        $this->actingAs($this->sofia)->get(route('operaciones.presupuesto.show', $this->operacion))->assertDontSee('Registrar decisión');
    }

    public function test_aprobador_revocado_sin_proceso_o_inactivo_no_decide(): void
    {
        $this->presentado();
        $this->procesoOrden->usuarios()->updateExistingPivot($this->sofia->id, ['activo' => false]);
        $this->decidir($this->sofia, 'aprobada')->assertForbidden();
        $this->procesoOrden->usuarios()->updateExistingPivot($this->sofia->id, ['activo' => true]);

        $this->actingAs($this->admin)->patch(route('areas.aprobadores.revocar', [$this->area, $this->sofia]))->assertSessionHasNoErrors();
        $this->decidir($this->sofia, 'aprobada')->assertForbidden();

        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $this->sofia->id])->assertSessionHasNoErrors();
        $this->sofia->forceFill(['activo' => false])->save();
        // Cuenta desactivada: la sesión se invalida y no llega a decidir.
        $this->decidir($this->sofia, 'aprobada')->assertRedirect(route('login'));
        $this->assertSame(EstadoVersionPresupuesto::Presentada, $this->vigente()->estado);
    }

    public function test_huella_alterada_impide_decidir_y_una_decision_repetida_no_cambia_nada(): void
    {
        $this->presentado();
        $solicitud = SolicitudAutorizacion::query()->sole();
        DB::table('solicitudes_autorizacion')->where('id', $solicitud->id)->update(['huella' => str_repeat('0', 64)]);
        $this->decidir($this->sofia, 'aprobada')->assertSessionHasErrors('decision');
        $this->assertSame(EstadoVersionPresupuesto::Presentada, $this->vigente()->estado);

        DB::table('solicitudes_autorizacion')->where('id', $solicitud->id)->update(['huella' => $solicitud->huella]);
        $this->decidir($this->sofia, 'aprobada')->assertSessionHasNoErrors();
        $this->decidir($this->sofia, 'rechazada', 'Segunda decisión.')->assertSessionHasErrors('decision');
        $this->assertSame([EstadoVersionPresupuesto::Aprobada, EstadoSolicitudAutorizacion::Aprobada], [$this->vigente()->estado, $solicitud->fresh()->estado]);
    }

    public function test_iniciar_ejecucion_se_bloquea_sin_version_aprobada_y_se_permite_con_ella(): void
    {
        $this->autorizarAlcanceVigente($this->operacion);
        $this->presentado();
        $this->pasarA('en_ejecucion')->assertSessionHasErrors('estado');
        $this->assertStringContainsString('pendiente de autorización presupuestaria', (string) session('errors')->first('estado'));

        $this->decidir($this->sofia, 'devuelta', 'Corregir importes.')->assertSessionHasNoErrors();
        $this->pasarA('en_ejecucion')->assertSessionHasErrors('estado');
        $this->assertStringContainsString('devuelta para corregir', (string) session('errors')->first('estado'));

        $this->nuevaVersion()->assertSessionHasNoErrors();
        $this->presentar()->assertSessionHasNoErrors();
        $this->flushSession();
        $this->decidir($this->sofia, 'rechazada', 'No procede.')->assertSessionHasNoErrors();
        $this->pasarA('en_ejecucion')->assertSessionHasErrors('estado');
        $this->assertStringContainsString('fue rechazada', (string) session('errors')->first('estado'));
        $this->assertStringNotContainsString('800', (string) session('errors')->first('estado'));

        $this->nuevaVersion()->assertSessionHasNoErrors();
        $this->presentar()->assertSessionHasNoErrors();
        $this->flushSession();
        $this->decidir($this->sofia, 'aprobada')->assertSessionHasNoErrors();
        $this->pasarA('en_ejecucion')->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnEjecucion, $this->operacion->fresh()->estado);
    }

    public function test_presupuesto_en_borrador_tambien_bloquea_el_inicio(): void
    {
        $this->autorizarAlcanceVigente($this->operacion);
        $this->crear()->assertSessionHasNoErrors();
        $this->pasarA('en_ejecucion')->assertSessionHasErrors('estado');
        $this->assertStringContainsString('preséntalo para autorización presupuestaria', (string) session('errors')->first('estado'));
    }

    public function test_orden_sin_presupuesto_conserva_el_comportamiento_de_m5(): void
    {
        $this->autorizarAlcanceVigente($this->operacion);
        $this->pasarA('en_ejecucion')->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnEjecucion, $this->operacion->fresh()->estado);
        $this->assertSame(0, Presupuesto::query()->count());
    }

    public function test_presupuesto_registrado_en_ejecucion_no_bloquea_continuar_y_aprobado_vigente_se_mantiene(): void
    {
        $this->autorizarAlcanceVigente($this->operacion);
        $this->pasarA('en_ejecucion')->assertSessionHasNoErrors();
        $this->presentado();
        $this->assertNull(app(AutorizacionOrden::class)->impedimentoParaContinuar($this->operacion->fresh()));

        $this->decidir($this->sofia, 'aprobada')->assertSessionHasNoErrors();
        $this->nuevaVersion()->assertSessionHasNoErrors();
        $this->partida(['precio_unitario' => '50'])->assertSessionHasNoErrors();
        $this->presentar()->assertSessionHasNoErrors();
        $this->assertNull(app(AutorizacionOrden::class)->impedimentoParaContinuar($this->operacion->fresh()));
        $this->assertSame(1, $this->presupuesto()->versionAutorizada->numero);
    }

    public function test_cancelar_la_orden_con_presupuesto_pendiente_impide_decidirlo_y_versionarlo(): void
    {
        $this->presentado();
        $this->operacion->forceFill(['estado' => EstadoOperacion::Cancelada])->save();
        $this->decidir($this->sofia, 'aprobada')->assertForbidden();
        $this->nuevaVersion()->assertForbidden();
        $this->assertSame(EstadoVersionPresupuesto::Presentada, $this->vigente()->estado);
        // Consulta histórica: sigue visible.
        $this->actingAs($this->auditor)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()->assertSee('800.00');
    }

    public function test_llamada_directa_a_la_decision_revalida_la_designacion(): void
    {
        $this->presentado();
        $solicitud = SolicitudAutorizacion::query()->sole();
        $this->expectException(AuthorizationException::class);
        app(DecidirAutorizacion::class)->ejecutar($this->admin, $this->operacion, $solicitud, EstadoSolicitudAutorizacion::Aprobada, null);
    }

    public function test_nueva_version_mientras_hay_una_presentada_se_rechaza_y_la_decision_posterior_es_valida(): void
    {
        $this->presentado();
        $this->nuevaVersion()->assertSessionHasErrors('version');
        $this->decidir($this->sofia, 'aprobada')->assertSessionHasNoErrors();
        $this->assertSame(1, $this->presupuesto()->versiones()->count());
    }

    public function test_proyecto_y_mantenimiento_usan_el_presupuesto_de_su_orden_sin_duplicarlo(): void
    {
        Storage::fake('privado');
        $this->actingAs($this->laura)->post(route('proyectos.store'), [
            'nombre' => 'Modernización de tableros', 'objetivo' => 'Sustituir protecciones obsoletas del tablero principal.',
            'alcance' => 'Ingeniería, sustitución de interruptores y pruebas.', 'modalidad' => 'interna',
            'proceso_id' => $this->procesoOrden->id, 'subarea_id' => '', 'activo_id' => '', 'supervisor_id' => $this->laura->id,
            'coordinador_id' => '', 'prioridad' => 'media', 'fecha_inicio' => now()->addDays(10)->toDateString(), 'fecha_limite' => now()->addDays(60)->toDateString(),
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $proyecto = Proyecto::query()->latest('id')->firstOrFail();
        $orden = Operacion::query()->findOrFail($proyecto->operacion_id);

        $this->actingAs($this->laura)->get(route('proyectos.show', $proyecto))->assertOk()
            ->assertSee(route('operaciones.presupuesto.show', $orden), false)->assertSee('Presupuesto de la orden central');
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.store', $orden), ['moneda_id' => $this->moneda->id, 'token_envio' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.store', $orden), ['moneda_id' => $this->moneda->id, 'token_envio' => (string) Str::uuid()])
            ->assertSessionHasErrors('presupuesto');
        $this->assertSame(1, Presupuesto::query()->where('operacion_id', $orden->id)->count());
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $orden))->assertOk()
            ->assertSee('Orden central del proyecto')->assertSee(route('proyectos.show', $proyecto), false);

        // B-08: sin cierre financiero confirmado por un conciliador independiente, el requisito queda pendiente.
        $this->assertInstanceOf(ControlFinancieroCierre::class, app(ControlFinancieroOrden::class));
        $this->assertSame(EstadoRequisito::Pendiente, app(ControlFinancieroOrden::class)->requisito($this->operacion->fresh())->estado);
    }

    public function test_alta_simultanea_y_numeracion_duplicada_las_impide_la_base(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $presupuesto = $this->presupuesto();
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('presupuestos')->insert(['operacion_id' => $this->operacion->id, 'moneda_id' => $this->moneda->id, 'token_envio' => (string) Str::uuid(),
            'huella_envio' => str_repeat('a', 64), 'creado_por_id' => $this->laura->id, 'created_at' => now(), 'updated_at' => now()]);
        unset($presupuesto);
    }

    public function test_numero_de_version_duplicado_lo_rechaza_la_base(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('versiones_presupuesto')->insert(['presupuesto_id' => $this->presupuesto()->id, 'numero' => 1, 'estado' => 'borrador',
            'total_estimado' => 0, 'creada_por_id' => $this->laura->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_decision_concurrente_sobre_version_ya_decidida_se_rechaza_en_la_accion(): void
    {
        $this->presentado();
        $solicitud = SolicitudAutorizacion::query()->sole();
        $sofia2 = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach($sofia2->id);
        $this->procesoOrden->usuarios()->attach($sofia2, ['activo' => true]);
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $sofia2->id])->assertSessionHasNoErrors();
        app(GestionarDesignacionEconomica::class)->designar($this->admin, [
            'user_id' => $sofia2->id, 'facultad' => 'aprobador', 'area_id' => $this->area->id,
            'proceso_id' => $this->procesoOrden->id, 'excepcional' => false,
            'vigente_desde' => now()->format('Y-m-d H:i:s'),
            'motivo' => 'Segunda aprobadora independiente para la carrera de decisiones.',
        ]);

        app(DecidirAutorizacion::class)->ejecutar($this->sofia, $this->operacion, $solicitud, EstadoSolicitudAutorizacion::Aprobada, null);
        try {
            app(DecidirAutorizacion::class)->ejecutar($sofia2, $this->operacion, $solicitud, EstadoSolicitudAutorizacion::Rechazada, 'Tarde.');
            $this->fail('La segunda decisión debía rechazarse.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('decision', $error->errors());
        }
        $this->assertSame(EstadoVersionPresupuesto::Aprobada, $this->vigente()->estado);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'presupuesto.aprobado')->count());
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'presupuesto.rechazado')->count());
    }
}
