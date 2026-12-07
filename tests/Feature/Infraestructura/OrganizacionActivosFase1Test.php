<?php

namespace Tests\Feature\Infraestructura;

use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\TipoActivo;
use App\Models\User;
use App\Support\Reportes\DirectorioTemporal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Fase 1, bloques A y B: Organización → Área → Subárea → Infraestructura crítica → Activos.
 */
class OrganizacionActivosFase1Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private Area $areaA;

    private Area $areaB;

    private Proceso $elec;

    private Proceso $hidro;

    private Subarea $tableros;

    private TipoActivo $tipo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->administrador()->create();
        $this->areaA = Area::factory()->create(['nombre' => 'Área A']);
        $this->areaB = Area::factory()->create(['nombre' => 'Área B']);
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Eléctrico', 'area_id' => $this->areaA->id]);
        $this->hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulico', 'area_id' => $this->areaB->id]);
        $this->tableros = $this->subarea($this->elec, ['nombre' => 'Tableros']);
        $this->tipo = $this->tipo([$this->elec], ['nombre' => 'Planta eléctrica']);
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $this->areaA->id]);
        $this->areaA->supervisores()->attach($this->supervisor->id);
        $this->elec->usuarios()->attach($this->supervisor, ['activo' => true]);
    }

    private function crearInfra(array $datos = []): InfraestructuraCritica
    {
        $this->actingAs($this->admin)->post(route('infraestructuras.store'), $datos + [
            'codigo' => 'INF-01', 'nombre' => 'Subestación norte', 'area_id' => $this->areaA->id, 'criticidad' => 'alta', 'estado' => 'operativa',
        ])->assertSessionHasNoErrors();

        return InfraestructuraCritica::query()->latest('id')->firstOrFail();
    }

    public function test_a1_el_formulario_de_alta_ya_no_falla_y_registra_con_confirmacion(): void
    {
        // Causa del HTTP 500: create() asignaba «estado» masivamente a un modelo sin atributos asignables.
        $this->actingAs($this->admin)->get(route('infraestructuras.create'))->assertOk()->assertSee('Registrar infraestructura crítica');
        $this->actingAs($this->admin)->post(route('infraestructuras.store'), [
            'codigo' => 'inf-sur', 'nombre' => 'Subestación sur', 'area_id' => $this->areaA->id, 'subarea_id' => $this->tableros->id,
            'criticidad' => 'media', 'estado' => 'operativa', 'ubicacion' => 'Edificio B',
        ])->assertRedirect()->assertSessionHas('status', 'Infraestructura registrada. Ahora puedes registrar sus activos.');
        $infra = InfraestructuraCritica::query()->where('codigo', 'INF-SUR')->firstOrFail();
        $this->assertSame([$this->areaA->id, $this->tableros->id, $this->admin->id], [$infra->area_id, $infra->subarea_id, $infra->creado_por_id]);

        // Código único y validaciones legibles.
        $this->actingAs($this->admin)->post(route('infraestructuras.store'), ['codigo' => 'INF-SUR', 'nombre' => 'x', 'area_id' => $this->areaA->id,
            'criticidad' => 'alta', 'estado' => 'operativa'])->assertSessionHasErrors('codigo');
        $this->actingAs($this->admin)->post(route('infraestructuras.store'), ['codigo' => 'NUEVA', 'nombre' => '', 'area_id' => '',
            'criticidad' => 'x', 'estado' => 'x'])->assertSessionHasErrors(['nombre', 'area_id', 'criticidad', 'estado']);
    }

    public function test_a4_subarea_coherente_con_el_area_y_estable_con_activos(): void
    {
        $this->actingAs($this->admin)->post(route('infraestructuras.store'), ['codigo' => 'INF-X', 'nombre' => 'Incoherente', 'area_id' => $this->areaB->id,
            'subarea_id' => $this->tableros->id, 'criticidad' => 'alta', 'estado' => 'operativa'])->assertSessionHasErrors('subarea_id');
        $this->assertFalse(InfraestructuraCritica::query()->where('codigo', 'INF-X')->exists());

        $infra = $this->crearInfra();
        $datos = ['nombre' => 'Subestación norte', 'area_id' => $this->areaA->id, 'criticidad' => 'alta', 'estado' => 'operativa'];
        $this->actingAs($this->admin)->put(route('infraestructuras.update', $infra), $datos + ['subarea_id' => $this->tableros->id])
            ->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame($this->tableros->id, $infra->fresh()->subarea_id);

        $this->actingAs($this->admin)->post(route('activos.store'), $this->datosActivo($this->elec, $this->tipo, ['codigo' => 'PLT-1', 'infraestructura_id' => $infra->id]))
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('infraestructuras.update', $infra), $datos + ['subarea_id' => ''])->assertSessionHasErrors('subarea_id');
        $this->actingAs($this->admin)->put(route('infraestructuras.update', $infra), ['area_id' => $this->areaB->id] + $datos)->assertSessionHasErrors('area_id');
        $this->assertSame([$this->areaA->id, $this->tableros->id], [$infra->fresh()->area_id, $infra->fresh()->subarea_id]);
    }

    public function test_a_permisos_y_ubicacion_en_organizacion(): void
    {
        $infra = $this->crearInfra();
        // Versión reducida: el Supervisor consulta la infraestructura de la que es titular.
        $infra->forceFill(['supervisor_id' => $this->supervisor->id])->save();
        $this->actingAs($this->supervisor)->get(route('infraestructuras.create'))->assertForbidden();
        $this->actingAs($this->supervisor)->put(route('infraestructuras.update', $infra), ['nombre' => 'x', 'area_id' => $this->areaA->id,
            'criticidad' => 'alta', 'estado' => 'operativa'])->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('infraestructuras.show', $infra))->assertOk();
        $ajeno = User::factory()->rol('supervisor')->create(['area_id' => $this->areaB->id]);
        $this->actingAs($ajeno)->get(route('infraestructuras.show', $infra))->assertForbidden();

        // Menú: «Infraestructuras críticas» dentro de Gestión de activos (orden del asesor); ya no es una pestaña de Activos.
        $html = $this->actingAs($this->admin)->get(route('activos.index'))->assertOk()->getContent();
        preg_match('/<nav aria-label="Navegación principal".*?<\/nav>/s', $html, $nav);
        // Versión reducida: «Organización» agrupa infraestructuras y activos; áreas y subáreas salen del menú.
        $this->assertMatchesRegularExpression('/Organización.*Infraestructuras críticas.*Activos/su', html_entity_decode($nav[0]));
        $this->assertStringNotContainsString('Subáreas', html_entity_decode($nav[0]));
        $this->assertStringNotContainsString('Abrir ficha por código', $this->contenidoPrincipal($this->actingAs($this->admin)->get(route('activos.index'))));

        // Ficha del área: subáreas, infraestructuras y número de activos, sin historial de auditoría visible.
        $this->actingAs($this->admin)->get(route('areas.show', $this->areaA))->assertOk()
            ->assertSee('Tableros')->assertSee('Subestación norte')->assertDontSee('Historial de auditoría');
    }

    public function test_b1_el_activo_nuevo_requiere_infraestructura_y_hereda_area_y_subarea(): void
    {
        $infra = $this->crearInfra(['subarea_id' => $this->tableros->id]);
        $this->actingAs($this->admin)->post(route('activos.store'), $this->datosActivo($this->elec, $this->tipo, ['codigo' => 'SIN-INFRA']))
            ->assertSessionHasErrors(['infraestructura_id' => 'Selecciona la infraestructura crítica a la que pertenece el activo.']);
        $infraB = $this->crearInfra(['codigo' => 'INF-B', 'area_id' => $this->areaB->id]);
        $this->actingAs($this->admin)->post(route('activos.store'), $this->datosActivo($this->elec, $this->tipo, ['codigo' => 'OTRA-AREA', 'infraestructura_id' => $infraB->id]))
            ->assertSessionHasErrors('infraestructura_id');

        $this->actingAs($this->admin)->post(route('activos.store'), $this->datosActivo($this->elec, $this->tipo, ['codigo' => 'PLT-1', 'infraestructura_id' => $infra->id]))
            ->assertSessionHasNoErrors();
        $activo = Activo::query()->where('codigo', 'PLT-1')->firstOrFail();
        $this->assertSame([$infra->id, $this->tableros->id], [$activo->infraestructura_id, $activo->subarea_id]);
        $this->actingAs($this->admin)->get(route('activos.show', $activo))->assertOk()
            ->assertSee('Subestación norte')->assertSee('Área A')->assertSee('Tableros')->assertSee('Planta eléctrica')->assertSee('Historial de mantenimiento');

        // Una vez vinculado, no se retira la infraestructura.
        $sinFijos = collect($this->datosActivo($this->elec, $this->tipo))->except(['codigo', 'activo'])->all();
        $this->actingAs($this->admin)->put(route('activos.update', $activo), $sinFijos + ['infraestructura_id' => ''])->assertSessionHasErrors('infraestructura_id');
        $this->assertSame($infra->id, $activo->fresh()->infraestructura_id);
    }

    public function test_b1_activo_historico_sin_infraestructura_se_sigue_editando(): void
    {
        $historico = $this->activo($this->elec, $this->tipo, ['codigo' => 'HIST-1', 'infraestructura_id' => null]);
        $this->assertNull($historico->infraestructura_id);
        $sinFijos = collect($this->datosActivo($this->elec, $this->tipo))->except(['codigo', 'activo'])->all();
        $this->actingAs($this->admin)->put(route('activos.update', $historico), ['nombre' => 'Histórico renombrado'] + $sinFijos)->assertSessionHasNoErrors();
        $this->assertSame('Histórico renombrado', $historico->fresh()->nombre);
    }

    public function test_b2_responsable_externo_o_interno_sin_conceder_permisos(): void
    {
        $infra = $this->crearInfra();
        $datos = $this->datosActivo($this->elec, $this->tipo, ['codigo' => 'EXT-1', 'infraestructura_id' => $infra->id, 'responsable_nombre' => '  Contratista Eléctrica S. de R.L.  ']);
        $this->actingAs($this->admin)->post(route('activos.store'), $datos)->assertSessionHasNoErrors();
        $activo = Activo::query()->where('codigo', 'EXT-1')->firstOrFail();
        $this->assertSame(['Contratista Eléctrica S. de R.L.', null], [$activo->responsable_nombre, $activo->responsable_id]);

        $this->actingAs($this->admin)->post(route('activos.store'), ['codigo' => 'EXT-2', 'responsable_id' => $this->supervisor->id] + $datos)
            ->assertSessionHasErrors(['responsable_nombre' => 'Indica un nombre externo o vincula una cuenta interna, no ambos.']);

        // Un nombre escrito no da acceso: una cuenta sin asignación al proceso sigue sin ver el activo.
        $homonimo = User::factory()->rol('supervisor')->create(['name' => 'Contratista Eléctrica S. de R.L.']);
        $this->actingAs($homonimo)->get(route('activos.show', $activo))->assertForbidden();
    }

    public function test_b3_los_tipos_habilitados_llegan_al_formulario_con_aviso_y_permisos(): void
    {
        $infra = $this->crearInfra();
        $html = $this->actingAs($this->admin)->get(route('activos.create'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-procesos="'.$this->elec->id.'"[^>]*>[^<]*Planta eléctrica/u', $html);
        $this->assertStringContainsString('data-area="'.$this->areaA->id.'"', $html);
        $this->assertStringContainsString('id="tipo_activo_id-sin-opciones"', $html);
        $this->assertStringContainsString('value="'.$infra->id.'"', $html);
        $this->actingAs($this->supervisor)->get(route('activos.create'))->assertForbidden();
    }

    public function test_h_base_temporal_de_reportes_propia_de_la_instalacion(): void
    {
        // En un servidor con varios sitios, una base común «sigo-reportes» creada por otro usuario impedía exportar.
        $this->assertStringStartsWith(rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'sigo-reportes-', DirectorioTemporal::base());
        $this->assertSame('ok', DirectorioTemporal::usar(fn (string $dir) => is_dir($dir) && is_writable($dir) ? 'ok' : 'no'));
    }
}
