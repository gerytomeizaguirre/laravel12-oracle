<?php

namespace Tests\Feature\Infraestructura;

use App\Enums\EstadoInfraestructura;
use App\Enums\EstadoTicket;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Ticket;
use App\Models\TipoActivo;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Fase 2 (CRUD de Organización): baja y reactivación de infraestructuras y «Reportar falla» (ticket con
 * infraestructura y activo), por rol e infraestructura. SQLite :memory:.
 */
class CrudOrganizacionFase2Test extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $ajeno;

    private TipoActivo $tipo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->tipo = $this->crearTipoActivo(['nombre' => 'Planta eléctrica']);
        $this->supervisor = $this->crearSupervisor();
        $this->operador = User::factory()->rol('operador')->create(['name' => 'Pedro Operador']);
        $this->ajeno = $this->crearSupervisor();
        $this->crearInfraestructura($this->ajeno);
    }

    private function infraestructura(array $datos = []): InfraestructuraCritica
    {
        $this->actingAs($this->admin)->post(route('infraestructuras.store'), $datos + [
            'codigo' => 'INF-'.Str::upper(Str::random(5)), 'nombre' => 'Subestación norte',
            'criticidad' => 'alta', 'estado' => 'operativa',
        ])->assertSessionHasNoErrors();
        // El Supervisor de prueba gestiona la infraestructura.
        $infra = InfraestructuraCritica::query()->latest('id')->firstOrFail();
        $infra->supervisores()->attach($this->supervisor->id);
        // El operador trabaja en la primera infraestructura creada (su base).
        $this->operador->infraestructuras()->exists() || $this->operador->infraestructuras()->sync([$infra->id]);

        return InfraestructuraCritica::query()->latest('id')->firstOrFail();
    }

    private function activoEn(InfraestructuraCritica $infra, string $codigo = 'PLT-01'): Activo
    {
        $this->actingAs($this->admin)->post(route('activos.store'), [
            'codigo' => $codigo, 'nombre' => 'Transformador '.$codigo, 'infraestructura_id' => $infra->id,
            'tipo_activo_id' => $this->tipo->id, 'estado_tecnico' => 'operativo', 'activo' => '1',
        ])->assertSessionHasNoErrors();

        return Activo::query()->where('codigo', $codigo)->firstOrFail();
    }

    private function falla(User $actor, InfraestructuraCritica $infra, array $datos = [])
    {
        return $this->actingAs($actor)->post(route('infraestructuras.falla.store', $infra), $datos + [
            'titulo' => 'Breaker se dispara', 'descripcion' => 'El breaker principal se dispara cada pocos minutos.',
            'activo_id' => '', 'token_envio' => (string) Str::uuid(),
        ]);
    }

    // ------------------------------------------------------------------ Baja y reactivación

    public function test_ubicacion_sin_grupo_repetido_y_mantenimientos_apilables_en_celular(): void
    {
        $infra = $this->infraestructura();
        $this->actingAs($this->admin)->get(route('infraestructuras.show', $infra))->assertOk()
            ->assertSee('aria-current="page">Infraestructuras críticas</li>', false)
            ->assertDontSee('aria-current="page">Organización</li>', false)
            ->assertSee('data-tabla-mantenimientos', false)->assertSee('tabla-apilable', false);
    }

    // ------------------------------------------------------------------ Infraestructuras: baja y reactivación

    public function test_baja_exige_motivo_y_sin_activos_habilitados_y_se_puede_reactivar(): void
    {
        $infra = $this->infraestructura();
        $activo = $this->activoEn($infra);
        $baja = fn (array $datos = []) => $this->actingAs($this->admin)->from(route('infraestructuras.show', $infra))
            ->patch(route('infraestructuras.baja', $infra), $datos + ['motivo' => 'Infraestructura retirada del servicio.', 'confirmacion' => '1']);

        $baja(['confirmacion' => ''])->assertSessionHasErrorsIn('baja', ['confirmacion']);
        $baja(['motivo' => 'corto'])->assertSessionHasErrorsIn('baja', ['motivo']);
        $baja()->assertSessionHasErrorsIn('baja', ['motivo' => 'No puedes dar de baja la infraestructura porque todavía tiene 1 activo(s) habilitado(s). Desactívalos o trasládalos primero.']);
        $this->assertSame(EstadoInfraestructura::Operativa, $infra->fresh()->estado);

        DB::table('activos')->where('id', $activo->id)->update(['activo' => false]);
        $baja()->assertSessionHasNoErrors()->assertRedirect(route('infraestructuras.show', $infra));
        $this->assertSame(EstadoInfraestructura::DadaDeBaja, $infra->fresh()->estado);
        $evento = DB::table('eventos_auditoria')->where('accion', 'infraestructura.dada_de_baja')->sole();
        $this->assertSame([$this->admin->id, $infra->id], [(int) $evento->actor_id, (int) $evento->entidad_id]);
        $this->assertSame('dada_de_baja', json_decode($evento->valores, true)['estado']['despues']);

        // Dada de baja: se consulta, no se edita ni recibe activos nuevos, y no se elige en el formulario.
        $this->actingAs($this->admin)->get(route('infraestructuras.show', $infra))->assertOk()
            ->assertSee('data-estado-infraestructura="dada_de_baja"', false)->assertSee('Reactivar')->assertDontSee('modal-baja-infraestructura');
        $this->actingAs($this->admin)->get(route('infraestructuras.edit', $infra))->assertForbidden();
        $this->actingAs($this->admin)->post(route('activos.store'), ['codigo' => 'PLT-09', 'nombre' => 'Transformador', 'infraestructura_id' => $infra->id, 'tipo_activo_id' => $this->tipo->id, 'estado_tecnico' => 'operativo', 'activo' => '1'])
            ->assertSessionHasErrors(['infraestructura_id' => 'La infraestructura está dada de baja y no admite activos nuevos.']);
        $this->actingAs($this->admin)->get(route('activos.create'))->assertOk()->assertDontSee('Subestación norte');
        // El formulario no ofrece «Dada de baja» como estado editable.
        $this->actingAs($this->admin)->post(route('infraestructuras.store'), ['codigo' => 'INF-X', 'nombre' => 'X',
            'criticidad' => 'alta', 'estado' => 'dada_de_baja'])->assertSessionHasErrors('estado');

        $this->actingAs($this->admin)->patch(route('infraestructuras.reactivar', $infra), ['motivo' => 'Se reincorpora tras la rehabilitación.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoInfraestructura::Operativa, $infra->fresh()->estado);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'infraestructura.reactivada')->count());
    }

    public function test_solo_el_administrador_da_de_baja_o_reactiva(): void
    {
        $infra = $this->infraestructura();
        foreach ([$this->supervisor, $this->operador, $this->ajeno] as $actor) {
            $this->actingAs($actor)->patch(route('infraestructuras.baja', $infra), ['motivo' => 'Infraestructura retirada del servicio.', 'confirmacion' => '1'])
                ->assertForbidden();
        }
        $this->assertSame(EstadoInfraestructura::Operativa, $infra->fresh()->estado);
        $this->actingAs($this->supervisor)->get(route('infraestructuras.show', $infra))->assertOk()->assertDontSee('modal-baja-infraestructura');
    }

    // ------------------------------------------------------------------ Reportar falla

    public function test_reportar_falla_sin_activo_genera_ticket_de_la_infraestructura_pendiente_de_revision(): void
    {
        $infra = $this->infraestructura();
        // El Operador consulta las infraestructuras en las que trabaja.
        $this->activoEn($infra);
        $this->actingAs($this->operador)->get(route('infraestructuras.show', $infra))->assertOk()->assertSee('data-reportar-falla', false);
        $activo = DB::table('activos')->where('infraestructura_id', $infra->id)->value('id');
        $this->actingAs($this->operador)->get(route('infraestructuras.falla.create', $infra))->assertOk()
            ->assertSee('Reportar falla')->assertSee('Selecciona el activo');

        // Versión reducida: el ticket exige el activo con la falla.
        $this->falla($this->operador, $infra, ['descripcion' => 'corta'])->assertSessionHasErrors('descripcion');
        $this->falla($this->operador, $infra)->assertSessionHasErrors('activo_id');
        $respuesta = $this->falla($this->operador, $infra, ['activo_id' => $activo]);
        $ticket = Ticket::query()->sole();
        $respuesta->assertRedirect(route('tickets.show', $ticket));
        $this->assertSame([$infra->id, (int) $activo, EstadoTicket::Registrado, 'falla', $this->operador->id],
            [(int) $ticket->infraestructura_id, (int) $ticket->activo_id, $ticket->estado, $ticket->tipo->value, (int) $ticket->creado_por_id]);
        // No se crea ningún mantenimiento ni orden al reportar.
        $this->assertSame(0, DB::table('mantenimientos')->count());
        $evento = DB::table('eventos_auditoria')->where('accion', 'ticket.creado')->sole();
        $this->assertContains('infraestructura_id', json_decode($evento->campos, true));

        $this->actingAs($this->supervisor)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSee('data-ticket-infraestructura', false)->assertSee('Subestación norte');
        $this->actingAs($this->supervisor)->get(route('infraestructuras.show', $infra))->assertOk()
            ->assertSee('data-fallas-infraestructura', false)->assertSee($ticket->codigo);
        // El mismo envío no duplica el ticket.
        $this->assertSame(1, Ticket::query()->count());
    }

    public function test_reportar_falla_con_activo_valida_que_pertenezca_a_la_infraestructura(): void
    {
        $infra = $this->infraestructura();
        $otra = $this->infraestructura(['nombre' => 'Subestación sur']);
        $propio = $this->activoEn($infra, 'PLT-01');
        $ajeno = $this->activoEn($otra, 'PLT-02');

        $this->falla($this->operador, $infra, ['activo_id' => $ajeno->id])
            ->assertSessionHasErrors(['activo_id' => 'Selecciona el activo de esta infraestructura que presenta la falla.']);
        $this->falla($this->operador, $infra, ['activo_id' => $propio->id])->assertSessionHasNoErrors();
        $ticket = Ticket::query()->sole();
        $this->assertSame([$propio->id, $infra->id], [(int) $ticket->activo_id, (int) $ticket->infraestructura_id]);
    }

    public function test_reportar_falla_respeta_rol_area_y_estado_de_la_infraestructura(): void
    {
        $infra = $this->infraestructura();
        $activo = $this->activoEn($infra);
        // Otra infraestructura: sin acceso a ella ni al formulario.
        $this->actingAs($this->ajeno)->get(route('infraestructuras.falla.create', $infra))->assertForbidden();
        $this->falla($this->ajeno, $infra)->assertForbidden();

        // Infraestructura dada de baja: no admite reportes nuevos.
        DB::table('activos')->where('id', $activo->id)->update(['activo' => false]);
        $this->actingAs($this->admin)->patch(route('infraestructuras.baja', $infra), ['motivo' => 'Infraestructura retirada del servicio.', 'confirmacion' => '1'])
            ->assertSessionHasNoErrors();
        $this->falla($this->operador, $infra)->assertForbidden();
        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_la_infraestructura_de_un_ticket_es_permanente(): void
    {
        $infra = $this->infraestructura();
        $activo = $this->activoEn($infra);
        $this->falla($this->operador, $infra, ['activo_id' => $activo->id])->assertSessionHasNoErrors();
        $ticket = Ticket::query()->sole();
        $this->expectException(\LogicException::class);
        $ticket->forceFill(['infraestructura_id' => null])->save();
    }
}
