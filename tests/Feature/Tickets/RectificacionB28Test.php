<?php

namespace Tests\Feature\Tickets;

use App\Actions\Tickets\DecidirRectificacionTicket;
use App\Enums\EstadoTicket;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Proceso;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

class RectificacionB28Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private Area $area;

    private Proceso $proceso;

    private User $admin;

    private User $solicitante;

    private User $verificador;

    private User $decisor;

    private User $operador;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $this->area->id]);
        $this->solicitante = $this->supervisor('Solicitante');
        $this->verificador = $this->supervisor('Verificador');
        $this->decisor = $this->supervisor('Decisor');
        $this->operador = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->proceso->usuarios()->attach($this->operador, ['activo' => true]);
        $this->ticket = Ticket::query()->forceCreate([
            'codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Falla de prueba B28', 'descripcion' => 'Falla documentada',
            'proceso_id' => $this->proceso->id, 'creado_por_id' => $this->operador->id,
            'responsable_id' => $this->operador->id, 'estado' => EstadoTicket::Cerrado,
            'version' => 4, 'cerrado_at' => now(),
        ]);
        $resolucion = $this->ticket->resoluciones()->forceCreate([
            'numero' => 1, 'token_envio' => (string) Str::uuid(), 'propuesta_por_id' => $this->operador->id,
            'solucion' => 'Equipo reparado', 'resultado' => 'Prueba satisfactoria',
        ]);
        $this->ticket->verificaciones()->forceCreate([
            'resolucion_ticket_id' => $resolucion->id, 'verificada_por_id' => $this->verificador->id,
            'decision' => 'conforme',
        ]);
    }

    private function supervisor(string $nombre): User
    {
        $usuario = User::factory()->rol('supervisor')->create(['name' => $nombre, 'area_id' => $this->area->id]);
        $this->area->supervisores()->attach($usuario->id);
        $this->area->aprobadores()->attach($usuario->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        $this->proceso->usuarios()->attach($usuario, ['activo' => true]);

        return $usuario;
    }

    private function datosSolicitud(?string $token = null): array
    {
        return ['version' => $this->ticket->fresh()->version, 'token_envio' => $token ?? (string) Str::uuid(),
            'motivo' => 'La verificación aprobó una reparación que falló nuevamente.',
            'archivo' => UploadedFile::fake()->create('error.pdf', 10, 'application/pdf')];
    }

    private function solicitar(?User $actor = null, ?string $token = null): void
    {
        $this->actingAs($actor ?? $this->solicitante)->post(route('tickets.rectificaciones.store', $this->ticket),
            $this->datosSolicitud($token))->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_solicitud_independiente_rectifica_y_admite_nueva_verificacion_sin_borrar_historia(): void
    {
        $this->solicitar();
        $rectificacion = $this->ticket->rectificaciones()->firstOrFail();
        $this->assertSame('pendiente', $rectificacion->estado->value);
        $this->assertSame(EstadoTicket::Cerrado, $this->ticket->fresh()->estado);
        $this->assertTrue(Storage::disk('privado')->exists($rectificacion->evidencia->ruta));
        $this->actingAs($this->decisor)->patch(route('tickets.rectificaciones.decidir', [$this->ticket, $rectificacion]),
            ['version' => 4, 'decision' => 'autorizada', 'motivo' => 'La evidencia acredita el error de verificación.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('autorizada', $rectificacion->fresh()->estado->value);
        $this->assertSame(EstadoTicket::PendienteVerificacion, $this->ticket->fresh()->estado);
        $this->assertNull($this->ticket->fresh()->cerrado_at);
        $this->assertSame(1, $this->ticket->verificaciones()->count());
        $this->actingAs($this->verificador)->patch(route('tickets.resoluciones.verificar', [$this->ticket, $this->ticket->resoluciones()->first()]),
            ['version' => 5, 'decision' => 'conforme'])->assertSessionHasErrors();
        $this->actingAs($this->solicitante)->patch(route('tickets.resoluciones.verificar', [$this->ticket, $this->ticket->resoluciones()->first()]),
            ['version' => 5, 'decision' => 'conforme'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $this->ticket->verificaciones()->count());
        $this->assertSame(EstadoTicket::Cerrado, $this->ticket->fresh()->estado);
        $this->assertSame(1, DB::table('rectificaciones_verificacion_ticket')->where('estado', 'autorizada')->count());
    }

    public function test_verificador_original_solicitante_y_roles_no_competentes_no_deciden(): void
    {
        $this->solicitar();
        $rectificacion = $this->ticket->rectificaciones()->firstOrFail();
        foreach ([$this->verificador, $this->solicitante] as $actor) {
            $this->actingAs($actor)->patch(route('tickets.rectificaciones.decidir', [$this->ticket, $rectificacion]),
                ['version' => 4, 'decision' => 'autorizada', 'motivo' => 'Intento incompatible documentado.'])
                ->assertSessionHasErrors();
        }
        foreach ([$this->admin, $this->operador, User::factory()->rol('auditor')->create()] as $actor) {
            $this->actingAs($actor)->patch(route('tickets.rectificaciones.decidir', [$this->ticket, $rectificacion]),
                ['version' => 4, 'decision' => 'autorizada', 'motivo' => 'Intento sin competencia documentado.'])
                ->assertForbidden();
        }
        $this->assertSame('pendiente', $rectificacion->fresh()->estado->value);
        $this->assertSame(EstadoTicket::Cerrado, $this->ticket->fresh()->estado);
    }

    public function test_rechazo_idempotencia_y_revocacion_de_ambito(): void
    {
        $token = (string) Str::uuid();
        $this->solicitar(token: $token);
        $this->solicitar(token: $token);
        $this->assertSame(1, $this->ticket->rectificaciones()->count());
        $rectificacion = $this->ticket->rectificaciones()->firstOrFail();
        $this->proceso->usuarios()->updateExistingPivot($this->decisor->id, ['activo' => false]);
        $this->actingAs($this->decisor)->patch(route('tickets.rectificaciones.decidir', [$this->ticket, $rectificacion]),
            ['version' => 4, 'decision' => 'autorizada', 'motivo' => 'Intento tras revocación.'])->assertForbidden();
        $this->proceso->usuarios()->updateExistingPivot($this->decisor->id, ['activo' => true]);
        $this->actingAs($this->decisor)->patch(route('tickets.rectificaciones.decidir', [$this->ticket, $rectificacion]),
            ['version' => 4, 'decision' => 'rechazada', 'motivo' => 'La evidencia no acredita el error.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::Cerrado, $this->ticket->fresh()->estado);
        $this->assertSame(1, $this->ticket->verificaciones()->count());
        $this->solicitar();
        $this->assertSame(2, $this->ticket->rectificaciones()->count());
    }

    public function test_solicitud_exige_evidencia_y_no_revela_tickets_de_otro_proceso(): void
    {
        $this->actingAs($this->admin)->post(route('tickets.rectificaciones.store', $this->ticket), $this->datosSolicitud())->assertForbidden();
        $datos = $this->datosSolicitud();
        unset($datos['archivo']);
        $this->actingAs($this->solicitante)->post(route('tickets.rectificaciones.store', $this->ticket), $datos)
            ->assertSessionHasErrors('archivo', null, 'rectificacion');
        $otraArea = Area::factory()->create();
        $ajeno = User::factory()->rol('supervisor')->create(['area_id' => $otraArea->id]);
        $otraArea->supervisores()->attach($ajeno->id);
        $this->actingAs($ajeno)->post(route('tickets.rectificaciones.store', $this->ticket), $this->datosSolicitud())->assertForbidden();
        $this->assertSame(0, $this->ticket->rectificaciones()->count());
    }

    public function test_verificador_original_puede_solicitar_pero_no_decidir_y_la_evidencia_es_privada(): void
    {
        $this->solicitar($this->verificador);
        $rectificacion = $this->ticket->rectificaciones()->firstOrFail();
        $evidencia = $rectificacion->evidencia;
        $ruta = route('tickets.evidencias.show', [$this->ticket, $evidencia->seguimiento_ticket_id, $evidencia]);
        $this->actingAs($this->verificador)->get($ruta)->assertOk();
        $this->actingAs(User::factory()->rol('auditor')->create())->get($ruta)->assertForbidden();
        $this->actingAs($this->verificador)->patch(route('tickets.rectificaciones.decidir', [$this->ticket, $rectificacion]),
            ['version' => 4, 'decision' => 'autorizada', 'motivo' => 'No se debe decidir el trabajo propio.'])
            ->assertSessionHasErrors();
        $this->assertSame('pendiente', $rectificacion->fresh()->estado->value);
        $evento = DB::table('eventos_auditoria')->where('accion', 'ticket.rectificacion_solicitada')->firstOrFail();
        $this->assertStringNotContainsString('La verificación aprobó', $evento->valores);
        $this->assertStringNotContainsString($evidencia->ruta, $evento->valores);
        $this->actingAs($this->verificador)->get(route('tickets.show', $this->ticket))
            ->assertOk()->assertSee('Historial de rectificaciones');
    }

    public function test_quien_atendio_el_ticket_no_decide_aunque_ahora_sea_supervisor_designado(): void
    {
        $this->solicitar();
        $rectificacion = $this->ticket->rectificaciones()->firstOrFail();
        $this->operador->forceFill(['rol' => 'supervisor'])->save();
        $this->area->supervisores()->attach($this->operador->id);
        $this->area->aprobadores()->attach($this->operador->id,
            ['activo' => true, 'designado_por_id' => $this->admin->id]);
        $this->actingAs($this->operador)->patch(route('tickets.rectificaciones.decidir', [$this->ticket, $rectificacion]),
            ['version' => 4, 'decision' => 'autorizada', 'motivo' => 'No debe decidir quien atendió el ticket.'])
            ->assertSessionHasErrors();
        $this->assertSame('pendiente', $rectificacion->fresh()->estado->value);
    }

    public function test_ids_ajenos_y_accion_directa_invalida_no_modifican_el_ticket(): void
    {
        $this->solicitar();
        $rectificacion = $this->ticket->rectificaciones()->firstOrFail();
        $otro = Ticket::query()->forceCreate([
            'codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Otro ticket', 'descripcion' => 'Otro expediente',
            'proceso_id' => $this->proceso->id, 'creado_por_id' => $this->operador->id,
            'estado' => EstadoTicket::EnAtencion, 'version' => 1,
        ]);
        $this->actingAs($this->decisor)->patch(route('tickets.rectificaciones.decidir', [$otro, $rectificacion]),
            ['version' => 1, 'decision' => 'autorizada', 'motivo' => 'Cruce de expedientes prohibido.'])->assertNotFound();
        $this->expectException(ValidationException::class);
        app(DecidirRectificacionTicket::class)->ejecutar(
            $this->decisor, $this->ticket, $rectificacion, 4, 'indefinida', 'Motivo arbitrario');
    }

    public function test_orden_vinculada_no_puede_usar_rectificacion_de_ticket_sin_orden(): void
    {
        $orden = Operacion::factory()->en($this->area, $this->solicitante)->create(['proceso_id' => $this->proceso->id]);
        OrdenCorrectiva::query()->forceCreate([
            'operacion_id' => $orden->id, 'origen' => 'ticket', 'ticket_id' => $this->ticket->id,
            'falla_reportada' => 'Falla documentada', 'fecha_reporte' => now(),
            'reportado_por_id' => $this->operador->id,
        ]);
        $this->actingAs($this->solicitante)->post(route('tickets.rectificaciones.store', $this->ticket),
            $this->datosSolicitud())->assertSessionHasErrors();
        $this->assertSame(0, $this->ticket->rectificaciones()->count());
        $this->assertSame(EstadoTicket::Cerrado, $this->ticket->fresh()->estado);
    }
}
