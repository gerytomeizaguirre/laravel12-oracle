<?php

namespace Tests\Feature\Infraestructura;

use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\TipoActivo;
use App\Models\User;
use App\Support\Reportes\DirectorioTemporal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Fase 1, bloques A y B, en la versión reducida: Organización → Infraestructura crítica → Activos (sin áreas ni subáreas).
 */
class OrganizacionActivosFase1Test extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private TipoActivo $tipo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->administrador()->create();
        $this->tipo = $this->crearTipoActivo(['nombre' => 'Planta eléctrica']);
        $this->supervisor = $this->crearSupervisor();
    }

    private function crearInfra(array $datos = []): InfraestructuraCritica
    {
        $this->actingAs($this->admin)->post(route('infraestructuras.store'), $datos + [
            'codigo' => 'INF-01', 'nombre' => 'Subestación norte', 'criticidad' => 'alta', 'estado' => 'operativa',
        ])->assertSessionHasNoErrors();

        return InfraestructuraCritica::query()->latest('id')->firstOrFail();
    }

    private function datosActivo(array $cambios = []): array
    {
        return $cambios + ['codigo' => 'GEN-001', 'nombre' => 'Generador principal', 'tipo_activo_id' => $this->tipo->id,
            'estado_tecnico' => 'operativo', 'activo' => '1'];
    }

    public function test_a1_el_formulario_de_alta_ya_no_falla_y_registra_con_confirmacion(): void
    {
        // Causa del HTTP 500: create() asignaba «estado» masivamente a un modelo sin atributos asignables.
        $this->actingAs($this->admin)->get(route('infraestructuras.create'))->assertOk()->assertSee('Registrar infraestructura crítica');
        $this->actingAs($this->admin)->post(route('infraestructuras.store'), [
            'codigo' => 'inf-sur', 'nombre' => 'Subestación sur',
            'criticidad' => 'media', 'estado' => 'operativa', 'ubicacion' => 'Edificio B',
        ])->assertRedirect()->assertSessionHas('status', 'Infraestructura registrada. Ahora puedes registrar sus activos.');
        $infra = InfraestructuraCritica::query()->where('codigo', 'INF-SUR')->firstOrFail();
        $this->assertSame($this->admin->id, $infra->creado_por_id);

        // Código único y validaciones legibles; áreas y subáreas ya no se aceptan.
        $this->actingAs($this->admin)->post(route('infraestructuras.store'), ['codigo' => 'INF-SUR', 'nombre' => 'x',
            'criticidad' => 'alta', 'estado' => 'operativa'])->assertSessionHasErrors('codigo');
        $this->actingAs($this->admin)->post(route('infraestructuras.store'), ['codigo' => 'NUEVA', 'nombre' => '',
            'criticidad' => 'x', 'estado' => 'x', 'area_id' => 1, 'subarea_id' => 1])->assertSessionHasErrors(['nombre', 'criticidad', 'estado', 'area_id', 'subarea_id']);
    }

    public function test_a_permisos_y_ubicacion_en_organizacion(): void
    {
        $infra = $this->crearInfra();
        // El Supervisor consulta la infraestructura que gestiona.
        $infra->supervisores()->attach($this->supervisor->id);
        $this->actingAs($this->supervisor)->get(route('infraestructuras.create'))->assertForbidden();
        $this->actingAs($this->supervisor)->put(route('infraestructuras.update', $infra), ['nombre' => 'x',
            'criticidad' => 'alta', 'estado' => 'operativa'])->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('infraestructuras.show', $infra))->assertOk();
        $ajeno = $this->crearSupervisor();
        $this->actingAs($ajeno)->get(route('infraestructuras.show', $infra))->assertForbidden();

        // Menú: «Infraestructuras críticas» dentro de Gestión de activos (orden del asesor); ya no es una pestaña de Activos.
        $html = $this->actingAs($this->admin)->get(route('activos.index'))->assertOk()->getContent();
        preg_match('/<nav aria-label="Navegación principal".*?<\/nav>/s', $html, $nav);
        // Versión reducida: «Organización» agrupa infraestructuras y activos; áreas y subáreas salen del menú.
        $this->assertMatchesRegularExpression('/Organización.*Infraestructuras críticas.*Activos/su', html_entity_decode($nav[0]));
        $this->assertStringNotContainsString('Subáreas', html_entity_decode($nav[0]));
        $this->assertStringNotContainsString('Abrir ficha por código', $this->contenidoPrincipal($this->actingAs($this->admin)->get(route('activos.index'))));

        // Versión reducida: sin pantallas de áreas, procesos ni subáreas.
        foreach (['areas.show', 'procesos.index', 'procesos.subareas.show'] as $ruta) {
            $this->assertFalse(Route::has($ruta), $ruta);
        }
    }

    public function test_b1_el_activo_nuevo_requiere_infraestructura(): void
    {
        $infra = $this->crearInfra();
        $this->actingAs($this->admin)->post(route('activos.store'), $this->datosActivo(['codigo' => 'SIN-INFRA']))
            ->assertSessionHasErrors('infraestructura_id');

        $this->actingAs($this->admin)->post(route('activos.store'), $this->datosActivo(['codigo' => 'PLT-1', 'infraestructura_id' => $infra->id]))
            ->assertSessionHasNoErrors();
        $activo = Activo::query()->where('codigo', 'PLT-1')->firstOrFail();
        $this->assertSame($infra->id, (int) $activo->infraestructura_id);
        $this->actingAs($this->admin)->get(route('activos.show', $activo))->assertOk()
            ->assertSee('Subestación norte')->assertSee('Planta eléctrica')->assertSee('Historial de mantenimiento');

        // Una vez vinculado, no se retira la infraestructura.
        $sinFijos = collect($this->datosActivo())->except(['codigo', 'activo'])->all();
        $this->actingAs($this->admin)->put(route('activos.update', $activo), $sinFijos + ['infraestructura_id' => ''])->assertSessionHasErrors('infraestructura_id');
        $this->assertSame($infra->id, (int) $activo->fresh()->infraestructura_id);
    }

    public function test_b2_responsable_externo_o_interno_sin_conceder_permisos(): void
    {
        $infra = $this->crearInfra();
        $datos = $this->datosActivo(['codigo' => 'EXT-1', 'infraestructura_id' => $infra->id, 'responsable_nombre' => '  Contratista Eléctrica S. de R.L.  ']);
        $this->actingAs($this->admin)->post(route('activos.store'), $datos)->assertSessionHasNoErrors();
        $activo = Activo::query()->where('codigo', 'EXT-1')->firstOrFail();
        $this->assertSame(['Contratista Eléctrica S. de R.L.', null], [$activo->responsable_nombre, $activo->responsable_id]);

        $infra->supervisores()->attach($this->supervisor->id);
        $this->actingAs($this->admin)->post(route('activos.store'), ['codigo' => 'EXT-2', 'responsable_id' => $this->supervisor->id] + $datos)
            ->assertSessionHasErrors(['responsable_nombre' => 'Indica un nombre externo o vincula una cuenta interna, no ambos.']);

        // Un nombre escrito no da acceso: una cuenta que no supervisa la infraestructura sigue sin ver el activo.
        $homonimo = User::factory()->rol('supervisor')->create(['name' => 'Contratista Eléctrica S. de R.L.']);
        $this->actingAs($homonimo)->get(route('activos.show', $activo))->assertForbidden();
    }

    public function test_b3_los_tipos_y_las_infraestructuras_llegan_al_formulario_con_permisos(): void
    {
        $infra = $this->crearInfra();
        $this->crearTipoActivo(['nombre' => 'Tipo retirado', 'activo' => false]);
        $this->actingAs($this->admin)->get(route('activos.create'))->assertOk()
            ->assertSee('value="'.$this->tipo->id.'"', false)->assertSee('Planta eléctrica')->assertDontSee('Tipo retirado')
            ->assertSee('value="'.$infra->id.'"', false);
        $this->actingAs($this->supervisor)->get(route('activos.create'))->assertForbidden();
    }

    public function test_h_base_temporal_de_reportes_propia_de_la_instalacion(): void
    {
        // En un servidor con varios sitios, una base común «sigo-reportes» creada por otro usuario impedía exportar.
        $this->assertStringStartsWith(rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'sigo-reportes-', DirectorioTemporal::base());
        $this->assertSame('ok', DirectorioTemporal::usar(fn (string $dir) => is_dir($dir) && is_writable($dir) ? 'ok' : 'no'));
    }
}
