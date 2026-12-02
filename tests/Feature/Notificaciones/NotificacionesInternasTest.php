<?php

namespace Tests\Feature\Notificaciones;

use App\Actions\Actividades\ActualizarActividad;
use App\Actions\Actividades\CrearActividad;
use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Operaciones\DecidirAutorizacion;
use App\Actions\Recursos\CambiarEstadoReserva;
use App\Actions\Recursos\CrearReserva;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\EstadoTicket;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\SolicitudAutorizacion;
use App\Models\Ticket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * M11.2: avisos internos de eventos de negocio (canal database de Laravel). Destinatarios determinables, sin duplicados
 * ni cuentas inactivas, idempotencia por clave, entrega solo tras el commit, fallo secundario aislado y centro de
 * notificaciones limitado a las propias.
 */
class NotificacionesInternasTest extends TestCase
{
    use ContextoActividades, ContextoActivos, RefreshDatabase;

    private User $sofia;

    private User $lucia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2026, 11, 27, 10, 0, 0, Operacion::ZONA));
        $this->prepararContexto(EstadoOperacion::Planificada);
        $this->lucia = User::factory()->create(['name' => 'Lucía Paz', 'area_id' => $this->area->id]);
        $this->sofia = User::factory()->rol('supervisor')->create(['name' => 'Sofía Herrera']);
        $this->area->supervisores()->attach($this->sofia->id);
    }

    private function avisos(?User $usuario = null): Collection
    {
        return DatabaseNotification::query()->when($usuario, fn ($q) => $q->where('notifiable_id', $usuario->id))->get();
    }

    private function crearActividad(User $actor, User $responsable): Actividad
    {
        return app(CrearActividad::class)->ejecutar($actor, $this->operacion->id, $this->datosActividad(['responsable_id' => $responsable->id]));
    }

    public function test_asignar_actividad_avisa_solo_al_responsable_con_contenido_minimo(): void
    {
        $actividad = $this->crearActividad($this->laura, $this->pedro);

        $this->assertCount(1, $this->avisos());
        $aviso = $this->avisos($this->pedro)->sole();
        $this->assertSame('actividad.asignada', $aviso->type);
        $this->assertSame(['tipo', 'titulo', 'mensaje', 'entidad_tipo', 'entidad_id'], array_keys($aviso->data));
        $this->assertSame(['actividad', $actividad->id], [$aviso->data['entidad_tipo'], $aviso->data['entidad_id']]);
        $this->assertStringContainsString($actividad->codigo, $aviso->data['titulo']);
        $this->assertSame("actividad.asignada:actividad:{$actividad->id}:creacion:{$this->pedro->id}", DB::table('notifications')->value('clave'));
        $this->assertNull($aviso->read_at);
        $this->assertStringNotContainsString('<', json_encode($aviso->data, JSON_UNESCAPED_UNICODE));
        $this->assertCount(0, $this->avisos($this->laura));
        $this->assertCount(0, $this->avisos($this->admin));
    }

    public function test_reasignacion_es_una_transicion_nueva_y_el_reenvio_no_duplica(): void
    {
        $actividad = $this->crearActividad($this->laura, $this->pedro);
        $datos = fn (User $u) => ['nombre' => $actividad->nombre, 'descripcion' => $actividad->descripcion, 'responsable_id' => $u->id,
            'prioridad' => 'alta', 'fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10'];
        app(ActualizarActividad::class)->ejecutar($this->laura, $actividad->fresh(), $datos($this->lucia));
        app(ActualizarActividad::class)->ejecutar($this->laura, $actividad->fresh(), $datos($this->pedro));
        // Guardar sin cambiar responsable no avisa.
        app(ActualizarActividad::class)->ejecutar($this->laura, $actividad->fresh(), ['nombre' => 'Nuevo nombre'] + $datos($this->pedro));

        $this->assertCount(2, $this->avisos($this->pedro));
        $this->assertCount(1, $this->avisos($this->lucia));
        $this->assertSame(3, DB::table('notifications')->distinct()->count('clave'));

        // Reenvío del mismo formulario (token): devuelve la actividad sin repetir el aviso.
        $token = (string) Str::uuid();
        $datosNuevos = $this->datosActividad(['nombre' => 'Con token']);
        app(CrearActividad::class)->ejecutar($this->laura, $this->operacion->id, $datosNuevos, [], $token);
        app(CrearActividad::class)->ejecutar($this->laura, $this->operacion->id, $datosNuevos, [], $token);
        $this->assertCount(3, $this->avisos($this->pedro));
    }

    public function test_idempotencia_destinatarios_unicos_actor_e_inactivos_excluidos(): void
    {
        $inactivo = User::factory()->inactivo()->create();
        $notificar = app(NotificarEvento::class);
        foreach (range(1, 2) as $i) {
            $notificar->despuesDelCommit('actividad.asignada', 'actividad', 99, 'v1', [$this->pedro, $this->pedro->id, $inactivo, $this->laura, null, 0],
                $this->laura, 'Título', 'Mensaje');
        }
        $notificar->despuesDelCommit('actividad.asignada', 'actividad', 99, 'v2', [$this->pedro], $this->laura, 'Título', 'Mensaje');

        $this->assertSame(['v1', 'v2'], $this->avisos($this->pedro)->map(fn ($a) => explode(':', DB::table('notifications')->where('id', $a->id)->value('clave'))[3])->sort()->values()->all());
        $this->assertCount(0, $this->avisos($inactivo));
        $this->assertCount(0, $this->avisos($this->laura));
    }

    public function test_rollback_no_notifica_y_fallo_secundario_no_rompe_la_operacion(): void
    {
        try {
            DB::transaction(function () {
                $this->crearActividad($this->laura, $this->pedro);
                throw new RuntimeException('fallo posterior');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame(0, Actividad::query()->count());
        $this->assertCount(0, $this->avisos());

        DB::unprepared("CREATE TRIGGER notificaciones_fallo BEFORE INSERT ON notifications BEGIN SELECT RAISE(ABORT, 'sin espacio'); END");
        $actividad = $this->crearActividad($this->laura, $this->pedro);
        $this->assertTrue(Actividad::query()->whereKey($actividad->id)->exists(), 'La operación principal se confirma aunque el aviso falle.');
        $this->assertCount(0, $this->avisos());
        DB::unprepared('DROP TRIGGER notificaciones_fallo');
    }

    public function test_solicitud_y_decision_de_autorizacion_avisan_a_destinatarios_reales(): void
    {
        $proceso = $this->proceso(['area_id' => $this->area->id]);
        $aprobadorInactivo = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach($aprobadorInactivo->id);
        $aprobadorOtraArea = $this->otroSupervisor;
        foreach ([$this->laura, $this->pedro, $this->sofia, $aprobadorInactivo, $aprobadorOtraArea] as $usuario) {
            $proceso->usuarios()->attach($usuario, ['activo' => true]);
        }
        $this->operacion->forceFill(['proceso_id' => $proceso->id])->save();
        $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);
        foreach ([[$this->area, $this->sofia], [$this->area, $aprobadorInactivo], [$this->otraArea, $aprobadorOtraArea]] as [$area, $usuario]) {
            $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $area), ['user_id' => $usuario->id])->assertSessionHasNoErrors();
        }
        $aprobadorInactivo->forceFill(['activo' => false])->save();
        DB::table('notifications')->delete();

        $this->actingAs($this->laura)->post(route('operaciones.autorizaciones.store', $this->operacion), ['tipo' => 'tecnica'])->assertSessionHasNoErrors();
        $this->assertSame([$this->sofia->id], $this->avisos()->pluck('notifiable_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame('autorizacion.solicitada', $this->avisos($this->sofia)->sole()->type);

        $solicitud = SolicitudAutorizacion::query()->sole();
        app(DecidirAutorizacion::class)->ejecutar($this->sofia, $this->operacion, $solicitud, EstadoSolicitudAutorizacion::Devuelta, 'Motivo reservado del aprobador');
        $decision = $this->avisos($this->laura)->sole();
        $this->assertSame('autorizacion.decidida', $decision->type);
        $this->assertStringContainsString('devuelta', $decision->data['titulo']);
        $this->assertStringNotContainsString('Motivo reservado', json_encode($decision->data, JSON_UNESCAPED_UNICODE));
        $this->assertCount(0, $this->avisos($this->admin), 'Ningún aviso a Administradores (D-04/D-05).');

        // Leer el aviso no decide ni cambia la solicitud.
        $this->actingAs($this->sofia)->patch(route('notificaciones.leer', $this->avisos($this->sofia)->sole()->id))->assertRedirect();
        $this->assertSame(EstadoSolicitudAutorizacion::Devuelta, $solicitud->fresh()->estado);
    }

    public function test_asignacion_y_reasignacion_de_ticket_avisan_al_operador(): void
    {
        $proceso = $this->proceso(['area_id' => $this->area->id]);
        foreach ([$this->laura, $this->pedro, $this->lucia] as $usuario) {
            $proceso->usuarios()->attach($usuario, ['activo' => true]);
        }
        $ticket = (new Ticket)->forceFill(['codigo' => 'TCK-NOTIF-1', 'token_envio' => (string) Str::uuid(), 'tipo' => 'falla', 'titulo' => 'Falla del tablero',
            'descripcion' => 'El tablero principal se detuvo sin aviso.', 'proceso_id' => $proceso->id, 'creado_por_id' => $this->lucia->id,
            'estado' => EstadoTicket::PendienteClasificacion, 'version' => 1]);
        $ticket->save();
        $this->actingAs($this->laura)->patch(route('tickets.clasificar', $ticket), ['version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
        $this->assertCount(0, $this->avisos(), 'Clasificar no tiene destinatario determinable: no avisa.');
        $this->actingAs($this->laura)->patch(route('tickets.asignar', $ticket), ['version' => 2, 'responsable_id' => $this->pedro->id])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('tickets.asignar', $ticket), ['version' => 3, 'responsable_id' => $this->lucia->id,
            'motivo' => 'Comentario sensible sobre la reasignación'])->assertSessionHasNoErrors();

        $this->assertSame('ticket.asignado', $this->avisos($this->pedro)->sole()->type);
        $this->assertSame('Se te asignó el ticket TCK-NOTIF-1', $this->avisos($this->lucia)->sole()->data['titulo']);
        $this->assertStringNotContainsString('Comentario sensible', $this->avisos()->toJson(JSON_UNESCAPED_UNICODE));
        $this->actingAs($this->lucia)->post(route('notificaciones.abrir', $this->avisos($this->lucia)->sole()->id))->assertRedirect(route('tickets.show', $ticket));
    }

    public function test_reservas_avisan_al_responsable_de_la_actividad(): void
    {
        $this->operacion->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $actividad = $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);
        $recurso = Recurso::factory()->en($this->area)->porCantidad(5)->create(['nombre' => 'Andamio']);
        $reserva = app(CrearReserva::class)->ejecutar($this->laura, $recurso->id, ['operacion_id' => $this->operacion->id, 'actividad_id' => $actividad->id,
            'cantidad' => 1, 'inicio' => CarbonImmutable::parse('2026-12-06 08:00', Operacion::ZONA)->utc(), 'fin' => CarbonImmutable::parse('2026-12-06 12:00', Operacion::ZONA)->utc()]);
        app(CambiarEstadoReserva::class)->cancelar($this->laura, $reserva, 'Motivo interno de cancelación');

        $this->assertSame(['reserva.cancelada', 'reserva.registrada'], $this->avisos($this->pedro)->pluck('type')->sort()->values()->all());
        $this->assertStringNotContainsString('Motivo interno', $this->avisos($this->pedro)->toJson(JSON_UNESCAPED_UNICODE));
        $this->assertCount(0, $this->avisos($this->laura));
    }

    public function test_centro_lista_solo_propias_y_marcado_idempotente(): void
    {
        $this->crearActividad($this->laura, $this->pedro);
        $this->crearActividad($this->laura, $this->lucia);
        $propia = $this->avisos($this->pedro)->sole();
        $ajena = $this->avisos($this->lucia)->sole();

        $this->actingAs($this->pedro)->get(route('notificaciones.index'))->assertOk()
            ->assertSee($propia->data['titulo'])->assertDontSee($ajena->data['titulo'])
            ->assertSee('Notificaciones: 1 sin leer')->assertSee('name="_token"', false);
        $this->assertNull($propia->fresh()->read_at, 'Consultar no marca como leída.');

        $this->actingAs($this->pedro)->patch(route('notificaciones.leer', $ajena->id))->assertNotFound();
        $this->actingAs($this->pedro)->post(route('notificaciones.abrir', $ajena->id))->assertNotFound();
        $this->actingAs($this->pedro)->patch(route('notificaciones.leer', 'no-es-uuid'))->assertNotFound();
        $this->assertNull($ajena->fresh()->read_at);

        $this->actingAs($this->pedro)->patch(route('notificaciones.leer', $propia->id))->assertRedirect();
        $leida = $propia->fresh()->read_at;
        $this->travel(5)->minutes();
        $this->actingAs($this->pedro)->patch(route('notificaciones.leer', $propia->id))->assertRedirect();
        $this->assertEquals($leida, $propia->fresh()->read_at, 'Repetir no cambia la fecha de lectura.');
        $this->actingAs($this->pedro)->get(route('notificaciones.index'))->assertSee('Notificaciones: ninguna sin leer');
    }

    public function test_marcar_seleccionadas_ignora_ajenas(): void
    {
        $this->crearActividad($this->laura, $this->pedro);
        $this->crearActividad($this->laura, $this->pedro);
        $this->crearActividad($this->laura, $this->lucia);
        $propias = $this->avisos($this->pedro)->pluck('id')->all();
        $ajena = $this->avisos($this->lucia)->sole()->id;

        $this->actingAs($this->pedro)->patch(route('notificaciones.leer-seleccionadas'), ['ids' => [...$propias, $ajena]])
            ->assertSessionHas('status', 'Se marcaron 2 notificaciones como leídas.');
        $this->assertSame(0, $this->pedro->unreadNotifications()->count());
        $this->assertNull(DatabaseNotification::query()->find($ajena)->read_at);
        $this->actingAs($this->pedro)->patch(route('notificaciones.leer-seleccionadas'), ['ids' => []])->assertSessionHasErrors('ids');
        $this->actingAs($this->pedro)->patch(route('notificaciones.leer-seleccionadas'), ['ids' => ['1 OR 1=1']])->assertSessionHasErrors('ids.0');
    }

    public function test_abrir_reautoriza_la_entidad(): void
    {
        $actividad = $this->crearActividad($this->laura, $this->pedro);
        $aviso = $this->avisos($this->pedro)->sole();
        $this->actingAs($this->pedro)->post(route('notificaciones.abrir', $aviso->id))->assertRedirect(route('actividades.show', $actividad));
        $this->assertNotNull($aviso->fresh()->read_at);

        DB::table('actividades')->where('id', $actividad->id)->update(['responsable_id' => $this->lucia->id]);
        $this->actingAs($this->pedro->fresh())->post(route('notificaciones.abrir', $aviso->id))
            ->assertRedirect(route('notificaciones.index'))->assertSessionHas('status', 'El elemento de esta notificación ya no está disponible para tu cuenta.');
        $this->actingAs($this->pedro->fresh())->get(route('actividades.show', $actividad))->assertForbidden();
    }

    public function test_estados_vacios_distinguen_sin_avisos_sin_pendientes_y_filtros(): void
    {
        $this->actingAs($this->pedro)->get(route('notificaciones.index'))->assertOk()->assertSee('No tienes notificaciones.');
        $this->crearActividad($this->laura, $this->pedro);
        $this->pedro->unreadNotifications()->update(['read_at' => now()]);
        $this->actingAs($this->pedro)->get(route('notificaciones.index', ['estado' => 'no_leidas']))->assertOk()->assertSee('No tienes notificaciones sin leer.');
        $this->actingAs($this->pedro)->get(route('notificaciones.index', ['tipo' => 'ticket.asignado']))->assertOk()->assertSee('No hay notificaciones visibles con los filtros actuales.');
        $this->actingAs($this->pedro)->get(route('notificaciones.index', ['tipo' => '<b>x</b>']))->assertSessionHasErrors('tipo');
        $this->actingAs($this->pedro)->get(route('notificaciones.index'))->assertOk()->assertSee('Leída');
    }

    public function test_recordatorios_calculados_sin_generar_avisos(): void
    {
        $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-11-20', 'fecha_limite' => '2026-11-25']);
        $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-11-27', 'fecha_limite' => '2026-11-30']);
        $this->actingAs($this->pedro)->get(route('notificaciones.index'))->assertOk()
            ->assertSee('Recordatorios de fechas')->assertSeeInOrder(['fecha límite vencida', '1', 'próximos 7 días', '1'])
            ->assertSee('no generan notificaciones');
        $this->assertCount(0, $this->avisos());
    }

    public function test_acceso_anonimo_inactivo_y_panel(): void
    {
        $this->get(route('notificaciones.index'))->assertRedirect(route('login'));
        $this->patch(route('notificaciones.leer-seleccionadas'), ['ids' => []])->assertRedirect(route('login'));
        $this->crearActividad($this->laura, $this->pedro);
        $this->actingAs($this->pedro)->get(route('panel.indicadores'))->assertOk()->assertSee('Notificaciones · 1 sin leer')->assertSee(route('calendario'), false);
        $this->pedro->forceFill(['activo' => false])->save();
        $this->actingAs($this->pedro->fresh())->get(route('notificaciones.index'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_ver_calendario_no_crea_avisos(): void
    {
        $this->crearActividad($this->laura, $this->pedro);
        $antes = DB::table('notifications')->count();
        foreach ([$this->pedro, $this->laura, $this->admin, $this->auditor] as $usuario) {
            $this->actingAs($usuario)->get(route('calendario', ['fecha' => '2026-12-01']))->assertOk();
        }
        $this->assertSame($antes, DB::table('notifications')->count());
        $this->assertSame(1, Area::query()->where('codigo', 'AREA-MNT')->count());
    }
}
