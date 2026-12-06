<?php

namespace Tests\Feature\Organizacion;

use App\Enums\EstadoPrestamo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\PrestamoOperador;
use App\Models\SustitucionSupervisor;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/** Etapa 1b: pantallas de organización y préstamos, con los permisos de cada rol. */
class PantallasOrganizacionTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $carlos;

    private User $pedro;

    private User $auditor;

    private InfraestructuraCritica $datos;

    private InfraestructuraCritica $energia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        [$this->laura, $this->carlos] = User::factory()->rol('supervisor')->count(2)->create()->all();
        $this->auditor = User::factory()->rol('auditor')->create();
        $area = Area::factory()->create();
        $this->pedro = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        foreach (['CD-01' => 'datos', 'ELE-01' => 'energia'] as $codigo => $prop) {
            $i = new InfraestructuraCritica;
            $i->forceFill(['codigo' => $codigo, 'nombre' => 'Infra '.$codigo, 'area_id' => $area->id, 'criticidad' => 'alta', 'estado' => 'operativa'])->save();
            $this->{$prop} = $i;
        }
    }

    public function test_el_administrador_organiza_y_el_auditor_solo_consulta(): void
    {
        foreach ([$this->laura, $this->pedro] as $otro) {
            $this->actingAs($otro)->get(route('organizacion.index'))->assertForbidden();
        }
        $this->actingAs($this->auditor)->get(route('organizacion.index'))->assertOk()->assertDontSee('Designar financiero');
        $this->actingAs($this->auditor)->patch(route('organizacion.responsable', $this->datos), ['supervisor_id' => $this->laura->id])->assertForbidden();

        $this->actingAs($this->admin)->patch(route('organizacion.responsable', $this->datos), ['supervisor_id' => $this->laura->id])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->patch(route('organizacion.responsable', $this->energia), ['supervisor_id' => $this->carlos->id])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->patch(route('organizacion.base', $this->pedro), ['infraestructura_base_id' => $this->datos->id])->assertSessionHasNoErrors();
        $this->assertSame($this->laura->id, $this->datos->fresh()->supervisor_id);
        $this->assertSame($this->datos->id, $this->pedro->fresh()->infraestructura_base_id);

        // El financiero no puede ser responsable: el error se muestra en la página.
        $this->actingAs($this->admin)->from(route('organizacion.index'))->patch(route('organizacion.financiero', $this->laura), ['designar' => 1])
            ->assertSessionHasErrors('user_id');
        $this->actingAs($this->admin)->post(route('organizacion.sustituciones.store'), ['infraestructura_id' => $this->datos->id, 'sustituto_id' => $this->carlos->id,
            'inicio' => '2027-03-01 08:00', 'fin' => '2027-03-10 18:00', 'motivo' => 'Vacaciones del titular'])->assertSessionHasNoErrors();
        $sustitucion = SustitucionSupervisor::query()->sole();
        $this->actingAs($this->admin)->get(route('organizacion.index'))->assertOk()->assertSee('data-sustitucion="'.$sustitucion->id.'"', false)->assertSee('Vigente');
        $this->actingAs($this->admin)->get(route('infraestructuras.show', $this->datos))->assertOk()
            ->assertSee('data-organizacion-infraestructura', false)->assertSee($this->carlos->name)->assertSee('Sustituto');
        $this->actingAs($this->admin)->patch(route('organizacion.sustituciones.terminar', $sustitucion), ['motivo_termino' => 'Regresó antes'])->assertSessionHasNoErrors();
        $this->assertNotNull($sustitucion->fresh()->terminada_at);
    }

    public function test_prestamo_de_operador_por_pantalla(): void
    {
        $this->actingAs($this->admin)->patch(route('organizacion.responsable', $this->datos), ['supervisor_id' => $this->laura->id]);
        $this->actingAs($this->admin)->patch(route('organizacion.responsable', $this->energia), ['supervisor_id' => $this->carlos->id]);
        $this->actingAs($this->admin)->patch(route('organizacion.base', $this->pedro), ['infraestructura_base_id' => $this->datos->id]);
        $proceso = $this->proceso(['area_id' => $this->energia->area_id]);
        $activo = $this->activo($proceso, $this->tipo([$proceso]), ['infraestructura_id' => $this->energia->id]);
        $m = new Mantenimiento;
        $m->forceFill(['codigo' => 'MNT-000001', 'activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'Reparar UPS', 'fecha_programada' => '2027-03-02',
            'supervisor_id' => $this->carlos->id, 'creado_por_id' => $this->carlos->id, 'estado' => 'programado'])->save();

        $this->actingAs($this->pedro)->get(route('prestamos-operador.index'))->assertForbidden();
        $this->actingAs($this->carlos)->get(route('prestamos-operador.index'))->assertOk()->assertSee('data-solicitar-prestamo', false)->assertSee($this->pedro->name);
        $this->actingAs($this->carlos)->post(route('prestamos-operador.store'), ['operador_id' => $this->pedro->id, 'destino_id' => $this->energia->id,
            'mantenimiento_id' => $m->id, 'inicio' => '2027-03-02', 'fin' => '2027-03-05', 'motivo' => 'Apoyo con el UPS'])->assertSessionHasNoErrors();
        $p = PrestamoOperador::query()->sole();
        $this->actingAs($this->carlos)->patch(route('prestamos-operador.decidir', $p), ['decision' => 'autorizar'])->assertForbidden();
        $this->actingAs($this->laura)->get(route('prestamos-operador.index'))->assertOk()->assertSee('data-prestamo="'.$p->id.'"', false)->assertSee('Autorizar');
        $this->actingAs($this->laura)->patch(route('prestamos-operador.decidir', $p), ['decision' => 'autorizar'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoPrestamo::Autorizado, $p->fresh()->estado);
        $this->actingAs($this->auditor)->get(route('prestamos-operador.index'))->assertOk()->assertSee('data-prestamo="'.$p->id.'"', false)->assertDontSee('data-solicitar-prestamo', false);
    }
}
