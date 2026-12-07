<?php

namespace Tests\Feature\Organizacion;

use App\Models\InfraestructuraCritica;
use App\Models\SustitucionSupervisor;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Pantalla de organización con los permisos de cada rol; el operador puede estar en varias infraestructuras. */
class PantallasOrganizacionTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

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
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        [$this->laura, $this->carlos] = User::factory()->rol('supervisor')->count(2)->create()->all();
        $this->auditor = User::factory()->rol('auditor')->create();
        $this->pedro = User::factory()->rol('operador')->create();
        foreach (['CD-01' => 'datos', 'ELE-01' => 'energia'] as $codigo => $prop) {
            $i = new InfraestructuraCritica;
            $i->forceFill(['codigo' => $codigo, 'nombre' => 'Infra '.$codigo, 'criticidad' => 'alta', 'estado' => 'operativa'])->save();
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
        $this->actingAs($this->auditor)->patch(route('organizacion.infraestructuras-operador', $this->pedro), ['infraestructuras' => [$this->datos->id]])->assertForbidden();
        $this->actingAs($this->laura)->patch(route('organizacion.infraestructuras-operador', $this->pedro), ['infraestructuras' => [$this->datos->id]])->assertForbidden();
        $this->actingAs($this->admin)->patch(route('organizacion.infraestructuras-operador', $this->pedro), ['infraestructuras' => [$this->datos->id, $this->energia->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->laura->id, $this->datos->fresh()->supervisor_id);
        $this->assertEqualsCanonicalizing([$this->datos->id, $this->energia->id], $this->pedro->fresh()->infraestructuras->pluck('id')->all());
        $this->actingAs($this->admin)->get(route('organizacion.index'))->assertOk()->assertSee('data-operador="'.$this->pedro->id.'"', false)
            ->assertDontSee('Préstamos de operadores');
        $this->actingAs($this->admin)->get(route('usuarios.show', $this->pedro))->assertOk()->assertSee('CD-01')->assertSee('ELE-01');
        $this->actingAs($this->admin)->patch(route('organizacion.infraestructuras-operador', $this->pedro), [])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->pedro->fresh()->infraestructuras()->count());
        $this->actingAs($this->admin)->patch(route('organizacion.infraestructuras-operador', $this->pedro), ['infraestructuras' => [$this->datos->id]]);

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
}
