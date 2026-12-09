<?php

namespace Tests\Feature\Contabilidad;

use App\Actions\Proyectos\GestionProyectosInfraestructura;
use App\Models\Material;
use App\Models\MovimientoMaterial;
use App\Models\ProyectoInfraestructura;
use App\Models\SolicitudMaterial;
use App\Models\TareaTrabajo;
use App\Support\Inventario\Cantidades;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Plan v4, bloque 2: materiales pedidos, entregados y usados en las tareas de proyectos de infraestructura. */
class MaterialesProyectoTest extends TestCase
{
    use EscenarioCostos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenarioCostos();
    }

    private function material(string $codigo, int $infraestructuraId): Material
    {
        $this->actingAs($this->supervisor)->post(route('materiales.store'), ['codigo' => $codigo, 'nombre' => 'Cable '.$codigo, 'unidad' => 'metros',
            'infraestructura_id' => $infraestructuraId, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $material = Material::query()->latest('id')->firstOrFail();
        $this->post(route('materiales.entrada', $material), ['cantidad' => '50', 'costo_unitario' => '20', 'token_envio' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();

        return $material;
    }

    private function proyecto(?int $infraestructuraId, string $estado = 'en_ejecucion'): ProyectoInfraestructura
    {
        $p = (new ProyectoInfraestructura)->forceFill(['nombre' => 'Ampliación eléctrica', 'modalidad' => 'interna',
            'alcance' => $infraestructuraId === null ? ProyectoInfraestructura::NUEVA : ProyectoInfraestructura::EXISTENTE,
            'infraestructura_id' => $infraestructuraId, 'supervisor_id' => $this->supervisor->id, 'estado' => $estado, 'creado_por_id' => $this->supervisor->id]);
        $p->save();
        $p->forceFill(['codigo' => sprintf('PRY-%05d', $p->id)])->save();

        return $p;
    }

    private function tareaDe(ProyectoInfraestructura $p): TareaTrabajo
    {
        return app(GestionProyectosInfraestructura::class)->crearTarea($this->supervisor, $p, [
            'descripcion' => 'Tender cable', 'responsable_id' => $this->juan->id, 'fecha_prevista' => now()->addDay()->toDateString(), 'ejecutor' => 'propio']);
    }

    public function test_proyecto_en_infraestructura_existente_pide_entrega_y_devuelve_del_inventario(): void
    {
        $cable = $this->material('CAB-01', $this->infra->id);
        $proyecto = $this->proyecto($this->infra->id);
        $tarea = $this->tareaDe($proyecto);

        $this->actingAs($this->juan)->get(route('tareas-trabajo.show', $tarea))->assertOk()->assertSee('Pedir materiales')->assertSee('CAB-01');
        $this->post(route('solicitudes-material.store', $tarea), ['lineas' => [['material_id' => $cable->id, 'cantidad' => '10']],
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $solicitud = SolicitudMaterial::query()->latest('id')->firstOrFail();
        $this->assertSame([null, $proyecto->id, null], [$solicitud->mantenimiento_id, $solicitud->proyecto_infraestructura_id, $solicitud->infraestructura_origen_id]);
        $linea = $solicitud->lineas()->firstOrFail();

        // Decide y entrega el Supervisor del proyecto; otro Supervisor ni siquiera ve la solicitud.
        $this->actingAs($this->supervisorAjeno)->patch(route('solicitudes-material.decidir', $solicitud), ['autorizadas' => [$linea->id => '10']])->assertForbidden();
        $this->actingAs($this->supervisor)->patch(route('solicitudes-material.decidir', $solicitud), ['autorizadas' => [$linea->id => '10']])->assertSessionHasNoErrors();
        $this->post(route('solicitudes-material.entregar', $solicitud))->assertSessionHasNoErrors();
        $this->assertSame('40.000', (string) Cantidades::de($cable->fresh()->existencia));

        $this->actingAs($this->juan)->post(route('solicitudes-material.uso', $solicitud), ['consumidas' => [$linea->id => '7']])->assertSessionHasNoErrors();
        $this->assertSame('43.000', (string) Cantidades::de($cable->fresh()->existencia));
        $movimientos = MovimientoMaterial::query()->where('proyecto_infraestructura_id', $proyecto->id)->get();
        $this->assertSame(['consumo', 'devolucion'], $movimientos->map(fn ($m) => $m->tipo->value)->all());
        $this->assertTrue($movimientos->every(fn ($m) => $m->mantenimiento_id === null));

        // La ficha del proyecto muestra el neto usado (7 m) y su importe solo a quien ve costos.
        $this->actingAs($this->supervisor)->get(route('proyectos-infraestructura.show', $proyecto))->assertOk()
            ->assertSee('Materiales usados')->assertSee('CAB-01')->assertSee('140.00');
        $this->actingAs($this->juan)->get(route('proyectos-infraestructura.show', $proyecto))->assertOk()
            ->assertSee('CAB-01')->assertDontSee('140.00');
    }

    public function test_proyecto_de_infraestructura_nueva_toma_de_un_inventario_de_su_supervisor(): void
    {
        $propio = $this->material('CAB-A', $this->infra->id);
        $segunda = $this->crearInfraestructura($this->supervisor, ['codigo' => 'INF-C', 'nombre' => 'Planta C']);
        $otro = $this->material('CAB-C', $segunda->id);
        $ajeno = Material::query()->whereKey($this->material('CAB-X', $this->infra->id)->id)->firstOrFail();
        $ajeno->forceFill(['infraestructura_id' => $this->infraAjena->id])->save();
        $proyecto = $this->proyecto(null);
        $tarea = $this->tareaDe($proyecto);
        $pedir = fn (array $lineas) => $this->actingAs($this->juan)->post(route('solicitudes-material.store', $tarea),
            ['lineas' => $lineas, 'token_envio' => (string) Str::uuid()]);

        $this->actingAs($this->juan)->get(route('tareas-trabajo.show', $tarea))->assertOk()->assertSee('INF-A · CAB-A')->assertSee('INF-C · CAB-C')
            ->assertDontSee('CAB-X')->assertSee('Pide de un solo inventario por solicitud');
        $pedir([['material_id' => $ajeno->id, 'cantidad' => '1']])->assertSessionHasErrors('lineas.0.material_id');
        $pedir([['material_id' => $propio->id, 'cantidad' => '1'], ['material_id' => $otro->id, 'cantidad' => '1']])->assertSessionHasErrors('lineas.1.material_id');
        $pedir([['material_id' => $otro->id, 'cantidad' => '5']])->assertSessionHasNoErrors();
        $solicitud = SolicitudMaterial::query()->latest('id')->firstOrFail();
        $this->assertSame($segunda->id, $solicitud->infraestructura_origen_id);

        $linea = $solicitud->lineas()->firstOrFail();
        $this->actingAs($this->supervisor)->patch(route('solicitudes-material.decidir', $solicitud), ['autorizadas' => [$linea->id => '5']])->assertSessionHasNoErrors();
        $this->post(route('solicitudes-material.entregar', $solicitud))->assertSessionHasNoErrors();
        $this->assertSame('45.000', (string) Cantidades::de($otro->fresh()->existencia));
        $this->assertSame('consumo', MovimientoMaterial::query()->where('proyecto_infraestructura_id', $proyecto->id)->sole()->tipo->value);
    }

    public function test_sin_proyecto_en_ejecucion_no_se_piden_materiales(): void
    {
        $cable = $this->material('CAB-02', $this->infra->id);
        $proyecto = $this->proyecto($this->infra->id, 'en_planificacion');
        $tarea = $this->tareaDe($proyecto);

        $this->actingAs($this->juan)->get(route('tareas-trabajo.show', $tarea))->assertOk()->assertDontSee('Pedir materiales');
        $this->post(route('solicitudes-material.store', $tarea), ['lineas' => [['material_id' => $cable->id, 'cantidad' => '1']],
            'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('solicitud');
        $this->assertSame(0, SolicitudMaterial::query()->count());
    }
}
