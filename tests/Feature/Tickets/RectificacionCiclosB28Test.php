<?php

namespace Tests\Feature\Tickets;

use App\Actions\Tickets\SolicitarRectificacionTicket;
use App\Enums\DecisionVerificacionTicket;
use App\Enums\EstadoRectificacionTicket;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoTicket;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\RectificacionVerificacionTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Models\VerificacionTicket;
use App\Queries\Tickets\VigenciaResolucionTicket;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use RuntimeException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * B-28 (D-07 §4.4.8 y §5), complemento de RectificacionB28Test: transiciones inválidas, ciclos sucesivos con
 * garantía de una decisión por ciclo, auditoría, designaciones revocadas, procesos inactivos (B-18), inmutabilidad y
 * la exclusión de quien propuso la resolución (contrato que B-20 aprovechará al integrarse).
 */
class RectificacionCiclosB28Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private Area $area;

    private Proceso $proceso;

    private User $admin;

    private User $laura;

    private User $verificador;

    private User $decisor;

    private User $tercero;

    private User $operador;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $this->area->id]);
        $this->laura = $this->supervisor('Laura Solicitante');
        $this->verificador = $this->supervisor('Víctor Verificador');
        $this->decisor = $this->supervisor('Dora Decisora');
        $this->tercero = $this->supervisor('Tomás Tercero');
        $this->operador = User::factory()->rol('operador')->create(['name' => 'Óscar Operador', 'area_id' => $this->area->id]);
        $this->proceso->usuarios()->attach($this->operador, ['activo' => true]);
        $this->ticket = $this->cerrado($this->operador);
    }

    private function supervisor(string $nombre): User
    {
        $usuario = User::factory()->rol('supervisor')->create(['name' => $nombre, 'area_id' => $this->area->id]);
        $this->area->supervisores()->attach($usuario->id);
        $this->area->aprobadores()->attach($usuario->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        $this->proceso->usuarios()->attach($usuario, ['activo' => true]);

        return $usuario;
    }

    /** Ticket sin orden cerrado con una resolución propuesta por $proponente y verificada conforme por Víctor. */
    private function cerrado(User $proponente, ?User $responsable = null): Ticket
    {
        $ticket = Ticket::query()->forceCreate([
            'codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Bomba sin presión', 'descripcion' => 'La bomba no levanta presión.',
            'proceso_id' => $this->proceso->id, 'creado_por_id' => $this->operador->id,
            'responsable_id' => ($responsable ?? $this->operador)->id, 'estado' => EstadoTicket::Cerrado,
            'version' => 4, 'cerrado_at' => now(),
        ]);
        $resolucion = $ticket->resoluciones()->forceCreate([
            'numero' => 1, 'token_envio' => (string) Str::uuid(), 'propuesta_por_id' => $proponente->id,
            'solucion' => 'Se reemplazó el sello mecánico.', 'resultado' => 'Presión estable.',
        ]);
        $ticket->verificaciones()->forceCreate(['resolucion_ticket_id' => $resolucion->id,
            'verificada_por_id' => $this->verificador->id, 'decision' => 'conforme']);

        return $ticket->fresh();
    }

    private function solicitar(User $actor, ?Ticket $ticket = null, array $cambios = []): TestResponse
    {
        $ticket = ($ticket ?? $this->ticket)->fresh();

        return $this->actingAs($actor)->post(route('tickets.rectificaciones.store', $ticket), $cambios + [
            'version' => $ticket->version, 'token_envio' => (string) Str::uuid(),
            'motivo' => 'La verificación aprobó una reparación que no se realizó en sitio.',
            'archivo' => UploadedFile::fake()->create('acta.pdf', 12, 'application/pdf'),
        ]);
    }

    private function decidir(User $actor, string $decision = 'autorizada', ?Ticket $ticket = null, array $cambios = []): TestResponse
    {
        $ticket = ($ticket ?? $this->ticket)->fresh();
        $solicitud = $ticket->rectificaciones()->latest('id')->firstOrFail();

        return $this->actingAs($actor)->patch(route('tickets.rectificaciones.decidir', [$ticket, $solicitud]), $cambios + [
            'version' => $ticket->version, 'decision' => $decision, 'motivo' => 'El acta de sitio acredita el error de verificación.',
        ]);
    }

    private function verificar(User $actor, string $decision = 'conforme', ?Ticket $ticket = null): TestResponse
    {
        $ticket = ($ticket ?? $this->ticket)->fresh();

        return $this->actingAs($actor)->patch(route('tickets.resoluciones.verificar', [$ticket, $ticket->resoluciones()->firstOrFail()]),
            ['version' => $ticket->version, 'decision' => $decision, 'motivo' => $decision === 'devuelta' ? 'Falta la prueba de presión.' : null]);
    }

    public function test_ciclos_sucesivos_conservan_cada_verificacion_y_excluyen_a_los_verificadores_rectificados(): void
    {
        // Ciclo 1 rectificado; Laura (solicitante, no excluida por D-07) verifica el ciclo 2.
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->decidir($this->decisor)->assertSessionHasNoErrors();
        $this->assertSame(EstadoRequisito::Pendiente, app(VigenciaResolucionTicket::class)->cierreVigente($this->ticket->fresh())['estado']);
        $this->actingAs($this->tercero)->get(route('tickets.show', $this->ticket))->assertOk()->assertSee('data-verificacion-rectificada', false);
        $this->verificar($this->verificador)->assertSessionHasErrors('decision', null, 'verificacion');
        $this->verificar($this->laura)->assertSessionHasNoErrors();
        // Reenvío de la misma decisión del ciclo 2: idempotente.
        $this->verificar($this->laura)->assertSessionHasNoErrors();
        $this->assertSame(EstadoRequisito::Cumplido, app(VigenciaResolucionTicket::class)->cierreVigente($this->ticket->fresh())['estado']);

        // El ciclo 2 también se rectifica: lo solicita Víctor (verificador original) y lo decide Tomás.
        $this->solicitar($this->verificador)->assertSessionHasNoErrors();
        $this->decidir($this->laura)->assertSessionHasErrors('decision', null, 'decision_rectificacion');
        $this->decidir($this->tercero)->assertSessionHasNoErrors();
        // Quien emitió cualquier verificación rectificada de la propuesta no vuelve a verificarla.
        foreach ([$this->verificador, $this->laura] as $excluido) {
            $this->verificar($excluido)->assertSessionHasErrors('decision', null, 'verificacion');
        }
        $this->verificar($this->decisor)->assertSessionHasNoErrors();

        $verificaciones = VerificacionTicket::query()->orderBy('ciclo')->get();
        $this->assertSame([1, 2, 3], $verificaciones->pluck('ciclo')->all());
        $this->assertSame([true, true, false], $verificaciones->map->rectificada()->all());
        $this->assertSame([$this->verificador->id, $this->laura->id, $this->decisor->id], $verificaciones->pluck('verificada_por_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([EstadoTicket::Cerrado, 2], [$this->ticket->fresh()->estado, RectificacionVerificacionTicket::query()->where('estado', 'autorizada')->count()]);
        $this->actingAs($this->tercero)->get(route('tickets.show', $this->ticket))->assertOk()->assertSee('Ciclo 3');
    }

    public function test_transiciones_invalidas_versiones_y_tokens_no_cambian_el_expediente(): void
    {
        // Ticket todavía pendiente de verificación: no hay verificación que rectificar.
        $pendiente = $this->cerrado($this->operador);
        $pendiente->forceFill(['estado' => EstadoTicket::PendienteVerificacion, 'cerrado_at' => null])->save();
        $this->solicitar($this->laura, $pendiente)->assertSessionHasErrors('version', null, 'rectificacion');
        // Versión desactualizada.
        $this->solicitar($this->laura, null, ['version' => 1])->assertSessionHasErrors('version', null, 'rectificacion');
        $this->assertSame(0, RectificacionVerificacionTicket::query()->count());

        $token = (string) Str::uuid();
        $this->solicitar($this->laura, null, ['token_envio' => $token])->assertSessionHasNoErrors();
        // Una segunda solicitud pendiente sobre la misma verificación se rechaza; el token no se reutiliza en otra cuenta
        // ni en otro ticket.
        $this->solicitar($this->verificador)->assertSessionHasErrors('rectificacion', null, 'rectificacion');
        $this->solicitar($this->verificador, null, ['token_envio' => $token])->assertSessionHasErrors('rectificacion', null, 'rectificacion');
        $otro = $this->cerrado($this->operador);
        $this->solicitar($this->laura, $otro, ['token_envio' => $token])->assertSessionHasErrors('rectificacion', null, 'rectificacion');
        $this->assertSame(1, RectificacionVerificacionTicket::query()->count());

        // Decisión con versión desactualizada, y doble decisión.
        $this->decidir($this->decisor, 'autorizada', null, ['version' => 2])->assertSessionHasErrors('version', null, 'decision_rectificacion');
        $this->decidir($this->decisor, 'rechazada')->assertSessionHasNoErrors();
        $this->decidir($this->tercero, 'autorizada')->assertSessionHasErrors('version', null, 'decision_rectificacion');
        $solicitud = RectificacionVerificacionTicket::query()->sole();
        $this->assertSame([EstadoRectificacionTicket::Rechazada, $this->decisor->id], [$solicitud->estado, (int) $solicitud->decidida_por_id]);
        $this->assertSame([EstadoTicket::Cerrado, 4, 1], [$this->ticket->fresh()->estado, $this->ticket->fresh()->version, $this->ticket->verificaciones()->count()]);
        // El rechazo conserva el cierre vigente y permite una nueva solicitud documentada.
        $this->assertSame(EstadoRequisito::Cumplido, app(VigenciaResolucionTicket::class)->cierreVigente($this->ticket->fresh())['estado']);
        $this->solicitar($this->verificador)->assertSessionHasNoErrors();
    }

    public function test_roles_ambitos_y_designaciones_revocadas(): void
    {
        $ajenaArea = Area::factory()->create();
        $ajeno = User::factory()->rol('supervisor')->create(['area_id' => $ajenaArea->id]);
        $ajenaArea->supervisores()->attach($ajeno->id);
        $ajenaArea->aprobadores()->attach($ajeno->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        $sinProceso = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->area->supervisores()->attach($sinProceso->id);
        $auditor = User::factory()->rol('auditor')->create();
        foreach ([$this->admin, $auditor, $this->operador, $ajeno, $sinProceso] as $actor) {
            $this->solicitar($actor)->assertForbidden();
        }
        $this->assertThrows(fn () => app(SolicitarRectificacionTicket::class)->ejecutar($this->admin, $this->ticket,
            ['version' => 4, 'token_envio' => (string) Str::uuid(), 'motivo' => 'Intento directo del Administrador.'],
            UploadedFile::fake()->create('acta.pdf', 5, 'application/pdf')), AuthorizationException::class);
        $this->actingAs($this->admin)->get(route('tickets.show', $this->ticket))->assertOk()
            ->assertDontSee(route('tickets.rectificaciones.store', $this->ticket), false);

        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        foreach ([$this->admin, $auditor, $this->operador, $ajeno, $sinProceso] as $actor) {
            $this->decidir($actor)->assertForbidden();
        }
        // La designación de aprobador revocada retira la facultad de decidir en la siguiente petición.
        DB::table('aprobadores_area')->where('area_id', $this->area->id)->where('user_id', $this->decisor->id)->update(['activo' => false]);
        $this->decidir($this->decisor)->assertForbidden();
        // También la supervisión del área retirada al solicitante impide otra solicitud.
        $this->area->supervisores()->detach($this->verificador->id);
        $this->decidir($this->tercero, 'rechazada')->assertSessionHasNoErrors();
        $this->solicitar($this->verificador)->assertForbidden();
        $this->assertSame([EstadoTicket::Cerrado, 1], [$this->ticket->fresh()->estado, RectificacionVerificacionTicket::query()->count()]);
    }

    public function test_auditoria_de_solicitud_y_decision_sin_textos_libres(): void
    {
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->decidir($this->decisor)->assertSessionHasNoErrors();
        $solicitud = RectificacionVerificacionTicket::query()->sole();
        $eventos = DB::table('eventos_auditoria')->whereIn('accion', ['ticket.rectificacion_solicitada', 'ticket.rectificacion_autorizada'])
            ->orderBy('id')->get();
        $this->assertSame(['ticket.rectificacion_solicitada', 'ticket.rectificacion_autorizada'], $eventos->pluck('accion')->all());
        $this->assertSame([$this->laura->id, $this->decisor->id], $eventos->pluck('actor_id')->map(fn ($id) => (int) $id)->all());
        $autorizada = json_decode($eventos[1]->valores, true);
        $this->assertSame([$solicitud->id, 5], [$autorizada['rectificacion_id'], $autorizada['version']]);
        $this->assertContains('estado', json_decode($eventos[1]->campos, true));
        foreach ($eventos as $evento) {
            $this->assertStringNotContainsString('acta de sitio', (string) $evento->valores);
            $this->assertStringNotContainsString('no se realizó', (string) $evento->valores);
        }
        // En el historial del expediente el evento no se duplica con su seguimiento ni aparece sin etiqueta.
        $this->actingAs($this->tercero)->get(route('tickets.show', $this->ticket))->assertOk()
            ->assertDontSee('ticket.rectificacion_autorizada')->assertSee('Rectificación de verificación');
    }

    public function test_nueva_verificacion_devuelta_regresa_a_atencion_con_el_responsable(): void
    {
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->decidir($this->decisor)->assertSessionHasNoErrors();
        $this->verificar($this->tercero, 'devuelta')->assertSessionHasNoErrors();
        $ticket = $this->ticket->fresh();
        $this->assertSame([EstadoTicket::EnAtencion, $this->operador->id, null], [$ticket->estado, (int) $ticket->responsable_id, $ticket->cerrado_at]);
        $this->assertSame([DecisionVerificacionTicket::Conforme, DecisionVerificacionTicket::Devuelta],
            VerificacionTicket::query()->orderBy('ciclo')->pluck('decision')->all());
        // Sin ticket cerrado no hay nada que rectificar.
        $this->solicitar($this->laura)->assertSessionHasErrors('version', null, 'rectificacion');
    }

    public function test_quien_propuso_la_resolucion_no_decide_la_rectificacion(): void
    {
        // Laura propuso la resolución (como hará B-20 al registrar en resoluciones_ticket a quien propone el cierre sin
        // intervención): aunque sea Supervisora aprobadora del área, D-07 §5 le impide decidir la rectificación.
        $ticket = $this->cerrado($this->laura, $this->operador);
        $this->solicitar($this->verificador, $ticket)->assertSessionHasNoErrors();
        $this->decidir($this->laura, 'autorizada', $ticket)->assertSessionHasErrors('decision', null, 'decision_rectificacion');
        $this->decidir($this->decisor, 'autorizada', $ticket)->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::PendienteVerificacion, $ticket->fresh()->estado);
    }

    public function test_proceso_inactivo_permite_rectificar_tickets_anteriores_sin_reactivar_el_proceso(): void
    {
        $this->travel(1)->minutes();
        $this->actingAs($this->admin)->patch(route('procesos.desactivar', $this->proceso), ['motivo' => 'El proceso se fusiona con otro de la misma área.'])
            ->assertSessionHasNoErrors();
        $this->travel(1)->minutes();

        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->decidir($this->decisor)->assertSessionHasNoErrors();
        $this->verificar($this->tercero)->assertSessionHasNoErrors();
        $this->assertFalse($this->proceso->fresh()->activo);
        $this->assertSame(EstadoTicket::Cerrado, $this->ticket->fresh()->estado);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'ticket.continuidad.rectificacion_solicitada')->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'ticket.continuidad.rectificacion_decidida')->count());
        // El Administrador sigue sin facultad aunque el proceso esté inactivo.
        $this->solicitar($this->admin)->assertForbidden();
    }

    public function test_registros_inmutables_y_reversion_protegida(): void
    {
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->decidir($this->decisor)->assertSessionHasNoErrors();
        $solicitud = RectificacionVerificacionTicket::query()->sole();
        $this->assertThrows(fn () => $solicitud->forceFill(['estado' => EstadoRectificacionTicket::Rechazada])->save(), LogicException::class);
        $this->assertThrows(fn () => $solicitud->delete(), LogicException::class);
        $original = VerificacionTicket::query()->where('ciclo', 1)->sole();
        $this->assertThrows(fn () => $original->delete(), LogicException::class);
        // La base impide una segunda decisión en el mismo ciclo, aun fuera de la Action.
        $this->assertThrows(fn () => DB::table('verificaciones_ticket')->insert(['ticket_id' => $this->ticket->id,
            'resolucion_ticket_id' => $original->resolucion_ticket_id, 'ciclo' => 1, 'verificada_por_id' => $this->tercero->id,
            'decision' => 'conforme', 'created_at' => now()]));

        $migracion = require database_path('migrations/2028_07_01_000002_rectificaciones_verificacion_ticket_b28.php');
        $this->assertThrows(fn () => $migracion->down(), RuntimeException::class);
        $this->assertSame(1, RectificacionVerificacionTicket::query()->count());
    }
}
