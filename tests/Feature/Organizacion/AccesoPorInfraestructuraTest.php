<?php

namespace Tests\Feature\Organizacion;

use App\Actions\Organizacion\GestionOrganizacion;
use App\Actions\Organizacion\GestionSustituciones;
use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Etapa 1c: el acceso a infraestructuras, activos y mantenimientos lo da la infraestructura (titular, sustituto vigente,
 * base del operador), sin necesidad de procesos asignados.
 */
class AccesoPorInfraestructuraTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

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
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        // Supervisores y operador SIN procesos asignados ni áreas supervisadas: solo la infraestructura.
        [$this->laura, $this->carlos] = User::factory()->rol('supervisor')->count(2)->create()->all();
        $area = Area::factory()->create();
        $this->pedro = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        $proceso = $this->proceso(['area_id' => $area->id]);
        $tipo = $this->tipo([$proceso]);
        foreach (['CD-01' => 'datos', 'ELE-01' => 'energia'] as $codigo => $prop) {
            $i = new InfraestructuraCritica;
            $i->forceFill(['codigo' => $codigo, 'nombre' => 'Infra '.$codigo, 'area_id' => $area->id, 'criticidad' => 'alta', 'estado' => 'operativa'])->save();
            $this->{$prop} = $i;
        }
        $this->ups = $this->activo($proceso, $tipo, ['codigo' => 'UPS-01', 'nombre' => 'UPS principal', 'infraestructura_id' => $this->datos->id]);
        $this->generador = $this->activo($proceso, $tipo, ['codigo' => 'GEN-01', 'nombre' => 'Generador', 'infraestructura_id' => $this->energia->id]);
        $org = app(GestionOrganizacion::class);
        $org->designarSupervisor($this->admin, $this->datos, $this->laura->id);
        $org->designarSupervisor($this->admin, $this->energia, $this->carlos->id);
        $org->asignarBase($this->admin, $this->pedro, $this->datos->id);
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
            'fecha_programada' => '2027-03-02', 'responsable_id' => $this->pedro->id])->assertSessionHasNoErrors();
        $mnt = Mantenimiento::query()->sole();
        $this->actingAs($this->laura)->get(route('mantenimientos.show', $mnt))->assertOk();
        $this->actingAs($this->carlos)->get(route('mantenimientos.show', $mnt))->assertForbidden();
        $this->assertSame(0, Mantenimiento::query()->visiblePara($this->carlos)->count());
    }

    public function test_la_sustitucion_traslada_el_acceso_de_gestion(): void
    {
        app(GestionSustituciones::class)->designar($this->admin, $this->datos, $this->carlos->id, '2027-03-01 08:00', '2027-03-10 18:00', 'Vacaciones del titular');
        $this->assertTrue($this->carlos->can('gestionaActivo', [Mantenimiento::class, $this->ups]));
        $this->assertFalse($this->laura->can('gestionaActivo', [Mantenimiento::class, $this->ups]), 'El titular sustituido no gestiona.');
        $this->actingAs($this->laura)->get(route('infraestructuras.show', $this->datos))->assertOk();
        $this->actingAs($this->carlos)->get(route('activos.show', $this->ups))->assertOk();
    }
}
