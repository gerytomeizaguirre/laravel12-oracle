<?php

namespace Tests\Feature\Organizacion;

use App\Actions\Organizacion\GestionOrganizacion;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El acceso a infraestructuras, activos y mantenimientos lo da la infraestructura: sus Supervisores (todos iguales,
 * sin sustituciones) y los operadores que trabajan en ella.
 */
class AccesoPorInfraestructuraTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $carlos;

    private User $pedro;

    private InfraestructuraCritica $datos;

    private InfraestructuraCritica $energia;

    private Activo $ups;

    private Activo $generador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        [$this->laura, $this->carlos] = User::factory()->rol('supervisor')->count(2)->create()->all();
        $this->pedro = User::factory()->rol('operador')->create();
        $tipo = $this->crearTipoActivo();
        foreach (['CD-01' => 'datos', 'ELE-01' => 'energia'] as $codigo => $prop) {
            $i = new InfraestructuraCritica;
            $i->forceFill(['codigo' => $codigo, 'nombre' => 'Infra '.$codigo, 'criticidad' => 'alta', 'estado' => 'operativa'])->save();
            $this->{$prop} = $i;
        }
        $this->ups = $this->crearActivo($this->datos, $tipo, ['codigo' => 'UPS-01', 'nombre' => 'UPS principal']);
        $this->generador = $this->crearActivo($this->energia, $tipo, ['codigo' => 'GEN-01', 'nombre' => 'Generador']);
        $org = app(GestionOrganizacion::class);
        $org->asignarSupervisores($this->admin, $this->datos, [$this->laura->id]);
        $org->asignarSupervisores($this->admin, $this->energia, [$this->carlos->id]);
        $org->asignarInfraestructuras($this->admin, $this->pedro, [$this->datos->id]);
    }

    public function test_el_supervisor_ve_y_gestiona_solo_su_infraestructura(): void
    {
        $this->actingAs($this->laura)->get(route('infraestructuras.show', $this->datos))->assertOk()->assertSee('UPS principal');
        $this->actingAs($this->laura)->get(route('infraestructuras.show', $this->energia))->assertForbidden();
        $this->actingAs($this->laura)->get(route('activos.show', $this->ups))->assertOk();
        $this->actingAs($this->laura)->get(route('activos.show', $this->generador))->assertForbidden();
        $this->actingAs($this->laura)->get(route('infraestructuras.index'))->assertOk()->assertSee('CD-01')->assertDontSee('ELE-01');

        $this->assertTrue($this->laura->can('gestionaActivo', [Mantenimiento::class, $this->ups]));
        $this->assertFalse($this->laura->can('gestionaActivo', [Mantenimiento::class, $this->generador]));
        $this->actingAs($this->laura)->post(route('mantenimientos.store'), ['activo_id' => $this->ups->id, 'tipo' => 'correctivo', 'nombre' => 'Cambiar baterías',
            'fecha_programada' => '2027-03-02'])->assertSessionHasNoErrors();
        $mnt = Mantenimiento::query()->sole();
        $this->actingAs($this->laura)->get(route('mantenimientos.show', $mnt))->assertOk();
        $this->actingAs($this->carlos)->get(route('mantenimientos.show', $mnt))->assertForbidden();
        $this->assertSame(0, Mantenimiento::query()->visiblePara($this->carlos)->count());
    }

    public function test_varios_supervisores_de_una_infraestructura_tienen_las_mismas_facultades(): void
    {
        app(GestionOrganizacion::class)->asignarSupervisores($this->admin, $this->datos, [$this->laura->id, $this->carlos->id]);
        foreach ([$this->laura, $this->carlos] as $supervisor) {
            $this->assertTrue($supervisor->fresh()->can('gestionaActivo', [Mantenimiento::class, $this->ups]));
            $this->actingAs($supervisor)->get(route('activos.show', $this->ups))->assertOk();
        }
        // Quitarlo de la infraestructura retira la gestión.
        app(GestionOrganizacion::class)->asignarSupervisores($this->admin, $this->datos, [$this->carlos->id]);
        $this->assertFalse($this->laura->fresh()->can('gestionaActivo', [Mantenimiento::class, $this->ups]));
        $this->actingAs($this->laura->fresh())->get(route('activos.show', $this->ups))->assertForbidden();
    }
}
