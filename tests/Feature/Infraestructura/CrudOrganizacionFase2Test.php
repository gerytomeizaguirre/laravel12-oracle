<?php

namespace Tests\Feature\Infraestructura;

use App\Enums\EstadoInfraestructura;
use App\Enums\EstadoTicket;
use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\Ticket;
use App\Models\TipoActivo;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Fase 2 (CRUD de Organización): estructura del área, infraestructuras de la subárea, baja y reactivación de
 * infraestructuras y «Reportar falla» (ticket M7 con infraestructura, con o sin activo), por rol y área. SQLite :memory:.
 */
class CrudOrganizacionFase2Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $auditor;

    private User $ajeno;

    private Area $areaA;

    private Area $areaB;

    private Proceso $elec;

    private Proceso $hidro;

    private TipoActivo $tipo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->areaA = Area::factory()->create(['nombre' => 'Área A']);
        $this->areaB = Area::factory()->create(['nombre' => 'Área B']);
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->areaA->id]);
        $this->hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $this->areaB->id]);
        $this->tipo = $this->tipo([$this->elec, $this->hidro], ['nombre' => 'Planta eléctrica']);
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $this->areaA->id]);
        $this->areaA->supervisores()->attach($this->supervisor->id);
        $this->operador = User::factory()->rol('operador')->create(['name' => 'Pedro Operador', 'area_id' => $this->areaA->id]);
        $this->auditor = User::factory()->rol('auditor')->create();
        foreach ([$this->supervisor, $this->operador, $this->auditor] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }
        $this->ajeno = User::factory()->rol('supervisor')->create(['area_id' => $this->areaB->id]);
        $this->areaB->supervisores()->attach($this->ajeno->id);
        $this->hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
    }

    private function infraestructura(array $datos = []): InfraestructuraCritica
    {
        $this->actingAs($this->admin)->post(route('infraestructuras.store'), $datos + [
            'codigo' => 'INF-'.Str::upper(Str::random(5)), 'nombre' => 'Subestación norte', 'area_id' => $this->areaA->id,
            'criticidad' => 'alta', 'estado' => 'operativa',
        ])->assertSessionHasNoErrors();

        return InfraestructuraCritica::query()->latest('id')->firstOrFail();
    }

    private function activoEn(InfraestructuraCritica $infra, string $codigo = 'PLT-01'): Activo
    {
        $this->actingAs($this->admin)->post(route('activos.store'), $this->datosActivo($this->elec, $this->tipo, [
            'codigo' => $codigo, 'nombre' => 'Transformador '.$codigo, 'infraestructura_id' => $infra->id,
            'subarea_id' => $infra->subarea_id ?? '',
        ]))->assertSessionHasNoErrors();

        return Activo::query()->where('codigo', $codigo)->firstOrFail();
    }

    private function falla(User $actor, InfraestructuraCritica $infra, array $datos = [])
    {
        return $this->actingAs($actor)->post(route('infraestructuras.falla.store', $infra), $datos + [
            'titulo' => 'Breaker se dispara', 'descripcion' => 'El breaker principal se dispara cada pocos minutos.',
            'activo_id' => '', 'proceso_id' => '', 'token_envio' => (string) Str::uuid(),
        ]);
    }

    // ------------------------------------------------------------------ Áreas y subáreas

    public function test_ubicacion_sin_grupo_repetido_y_mantenimientos_apilables_en_celular(): void
    {
        $infra = $this->infraestructura();
        $this->actingAs($this->admin)->get(route('infraestructuras.show', $infra))->assertOk()
            ->assertSee('aria-current="page">Infraestructuras críticas</li>', false)
            ->assertDontSee('aria-current="page">Organización</li>', false)
            ->assertSee('data-tabla-mantenimientos', false)->assertSee('tabla-apilable', false);
        $this->actingAs($this->admin)->get(route('areas.index'))->assertOk()->assertSee('aria-current="page">Áreas</li>', false);
    }

    public function test_ficha_del_area_presenta_subareas_infraestructuras_y_activos_por_secciones(): void
    {
        $subarea = $this->subarea($this->elec, ['codigo' => 'SUB-N', 'nombre' => 'Zona norte']);
        $infra = $this->infraestructura(['subarea_id' => $subarea->id]);
        $activo = $this->activoEn($infra);

        $this->actingAs($this->supervisor)->get(route('areas.show', $this->areaA))->assertOk()
            ->assertSee('data-estructura-area', false)
            ->assertSeeInOrder(['data-relacion="subareas"', 'Zona norte', 'data-relacion="infraestructuras"', 'Subestación norte',
                'data-relacion="activos"', $activo->codigo], false);
        // Otra área no muestra activos ajenos.
        $this->actingAs($this->admin)->get(route('areas.show', $this->areaB))->assertOk()->assertDontSee($activo->codigo);
        // La subárea lista su infraestructura.
        $this->actingAs($this->supervisor)->get(route('procesos.subareas.show', [$this->elec, $subarea]))->assertOk()
            ->assertSee('data-infraestructuras-subarea', false)->assertSee('Subestación norte');
    }

    public function test_no_se_desactiva_una_subarea_con_infraestructuras_vigentes(): void
    {
        $subarea = $this->subarea($this->elec, ['codigo' => 'SUB-N', 'nombre' => 'Zona norte']);
        $infra = $this->infraestructura(['subarea_id' => $subarea->id]);
        $desactivar = fn () => $this->actingAs($this->admin)->from(route('procesos.subareas.show', [$this->elec, $subarea]))
            ->patch(route('procesos.subareas.desactivar', [$this->elec, $subarea]), ['motivo' => 'Reorganización de la subárea norte.']);

        $desactivar()->assertSessionHasErrors(['estado' => 'La subárea tiene 1 infraestructura(s) crítica(s) vigente(s). Cámbialas de subárea o dalas de baja antes de desactivarla.']);
        $this->assertTrue($subarea->fresh()->activo);
        // Dada de baja la infraestructura, la subárea sí se desactiva.
        $this->actingAs($this->admin)->patch(route('infraestructuras.baja', $infra), ['motivo' => 'Infraestructura retirada del servicio.', 'confirmacion' => '1'])
            ->assertSessionHasNoErrors();
        $desactivar()->assertSessionHasNoErrors();
        $this->assertFalse($subarea->fresh()->activo);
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
        $this->actingAs($this->admin)->post(route('activos.store'), $this->datosActivo($this->elec, $this->tipo, ['codigo' => 'PLT-09', 'infraestructura_id' => $infra->id]))
            ->assertSessionHasErrors(['infraestructura_id' => 'La infraestructura está dada de baja y no admite activos nuevos.']);
        $this->actingAs($this->admin)->get(route('activos.create'))->assertOk()->assertDontSee('Subestación norte');
        // El formulario no ofrece «Dada de baja» como estado editable.
        $this->actingAs($this->admin)->post(route('infraestructuras.store'), ['codigo' => 'INF-X', 'nombre' => 'X', 'area_id' => $this->areaA->id,
            'criticidad' => 'alta', 'estado' => 'dada_de_baja'])->assertSessionHasErrors('estado');

        $this->actingAs($this->admin)->patch(route('infraestructuras.reactivar', $infra), ['motivo' => 'Se reincorpora tras la rehabilitación.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoInfraestructura::Operativa, $infra->fresh()->estado);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'infraestructura.reactivada')->count());
    }

    public function test_solo_el_administrador_da_de_baja_o_reactiva(): void
    {
        $infra = $this->infraestructura();
        foreach ([$this->supervisor, $this->operador, $this->auditor, $this->ajeno] as $actor) {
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
        // El Operador consulta las infraestructuras que contienen activos de sus procesos (regla vigente).
        $this->activoEn($infra);
        $this->actingAs($this->operador)->get(route('infraestructuras.show', $infra))->assertOk()->assertSee('data-reportar-falla', false);
        $this->actingAs($this->operador)->get(route('infraestructuras.falla.create', $infra))->assertOk()
            ->assertSee('Reportar falla')->assertSee('No lo sé o afecta a toda la infraestructura');

        $this->falla($this->operador, $infra, ['descripcion' => 'corta'])->assertSessionHasErrors('descripcion');
        $respuesta = $this->falla($this->operador, $infra);
        $ticket = Ticket::query()->sole();
        $respuesta->assertRedirect(route('tickets.show', $ticket));
        $this->assertSame([$infra->id, null, $this->elec->id, EstadoTicket::PendienteClasificacion, 'falla', $this->operador->id],
            [(int) $ticket->infraestructura_id, $ticket->activo_id, (int) $ticket->proceso_id, $ticket->estado, $ticket->tipo->value, (int) $ticket->creado_por_id]);
        // No se crea ningún mantenimiento ni orden al reportar.
        $this->assertSame(0, DB::table('mantenimientos')->count());
        $this->assertSame(0, DB::table('operaciones')->count());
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
            ->assertSessionHasErrors(['activo_id' => 'Selecciona un activo habilitado de esta infraestructura o deja el campo vacío.']);
        $this->falla($this->operador, $infra, ['activo_id' => $propio->id])->assertSessionHasNoErrors();
        $ticket = Ticket::query()->sole();
        $this->assertSame([$propio->id, $infra->id], [(int) $ticket->activo_id, (int) $ticket->infraestructura_id]);
    }

    public function test_reportar_falla_respeta_rol_area_y_estado_de_la_infraestructura(): void
    {
        $infra = $this->infraestructura();
        $activo = $this->activoEn($infra);
        // Otra área: sin acceso a la infraestructura ni al formulario.
        $this->actingAs($this->ajeno)->get(route('infraestructuras.falla.create', $infra))->assertForbidden();
        $this->falla($this->ajeno, $infra)->assertForbidden();
        // El Auditor consulta, pero no registra tickets.
        $this->actingAs($this->auditor)->get(route('infraestructuras.show', $infra))->assertOk()->assertDontSee('data-reportar-falla', false);
        $this->falla($this->auditor, $infra)->assertForbidden();
        // Infraestructura dada de baja: no admite reportes nuevos.
        DB::table('activos')->where('id', $activo->id)->update(['activo' => false]);
        $this->actingAs($this->admin)->patch(route('infraestructuras.baja', $infra), ['motivo' => 'Infraestructura retirada del servicio.', 'confirmacion' => '1'])
            ->assertSessionHasNoErrors();
        $this->falla($this->operador, $infra)->assertForbidden();
        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_infraestructura_sin_subarea_con_varios_procesos_pide_el_proceso(): void
    {
        $agua = $this->proceso(['codigo' => 'AGUA', 'nombre' => 'Agua potable', 'area_id' => $this->areaA->id]);
        $agua->usuarios()->attach($this->operador, ['activo' => true]);
        $infra = $this->infraestructura();
        $this->activoEn($infra);
        $this->actingAs($this->operador)->get(route('infraestructuras.falla.create', $infra))->assertOk()->assertSee('Proceso responsable (si no eliges activo)');
        $this->falla($this->operador, $infra)->assertSessionHasErrors(['proceso_id' => 'Indica el proceso responsable de esta infraestructura.']);
        $this->falla($this->operador, $infra, ['proceso_id' => $this->hidro->id])->assertSessionHasErrors('proceso_id');
        $this->falla($this->operador, $infra, ['proceso_id' => $agua->id])->assertSessionHasNoErrors();
        $this->assertSame($agua->id, (int) Ticket::query()->sole()->proceso_id);
    }

    public function test_la_infraestructura_de_un_ticket_es_permanente(): void
    {
        $infra = $this->infraestructura();
        $this->activoEn($infra);
        $this->falla($this->operador, $infra)->assertSessionHasNoErrors();
        $ticket = Ticket::query()->sole();
        $this->expectException(\LogicException::class);
        $ticket->forceFill(['infraestructura_id' => null])->save();
    }

    public function test_subarea_helper_disponible(): void
    {
        $this->assertInstanceOf(Subarea::class, $this->subarea($this->elec, ['codigo' => 'SUB-T', 'nombre' => 'Temporal']));
    }
}
