<?php

namespace Tests\Feature\Areas;

use App\Models\Area;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AlcanceAreasTest extends TestCase
{
    use RefreshDatabase;

    private Area $mantenimiento;

    private Area $logistica;

    private Area $tecnologia;

    private User $supervisor;

    private User $operador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->mantenimiento = Area::factory()->create(['codigo' => 'AREA-MNT', 'nombre' => 'Mantenimiento']);
        $this->logistica = Area::factory()->create(['codigo' => 'AREA-LOG', 'nombre' => 'Logística']);
        $this->tecnologia = Area::factory()->create(['codigo' => 'AREA-TEC', 'nombre' => 'Tecnología']);

        $this->supervisor = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $this->logistica->id]);
        $this->mantenimiento->supervisores()->attach($this->supervisor->id);
        $this->mantenimiento->forceFill(['responsable_id' => $this->supervisor->id])->save();

        $this->operador = User::factory()->create([
            'name' => 'Ana Torres', 'email' => 'ana.torres@example.test', 'area_id' => $this->mantenimiento->id,
        ]);
        User::factory()->create(['name' => 'Javier Ruiz', 'area_id' => $this->tecnologia->id]);
    }

    public function test_los_cuatro_roles_ven_el_menu_y_el_listado(): void
    {
        foreach ([User::factory()->administrador()->create(), User::factory()->rol('auditor')->create(), $this->supervisor, $this->operador] as $usuario) {
            // Versión reducida: las áreas salen del menú (se retiran al final); el listado sigue disponible en transición.
            $this->actingAs($usuario)->get(route('perfil.edit'))->assertOk()->assertDontSee(route('areas.index'), false);
            $this->get(route('areas.index'))->assertOk();
        }
    }

    public function test_invitado_y_cuenta_inactiva_no_acceden(): void
    {
        $this->get(route('areas.index'))->assertRedirect(route('login'));
        $this->get(route('areas.show', $this->mantenimiento))->assertRedirect(route('login'));

        $this->operador->forceFill(['activo' => false])->save();
        $this->actingAs($this->operador)->get(route('areas.show', $this->mantenimiento))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_administrador_ve_todas_las_areas(): void
    {
        $this->actingAs(User::factory()->administrador()->create())
            ->get(route('areas.index'))
            ->assertOk()
            ->assertSee($this->mantenimiento->nombre)
            ->assertSee($this->logistica->nombre)
            ->assertSee($this->tecnologia->nombre)
            ->assertViewHas('contadores', fn (array $c) => $c['total'] === 3 && $c['integrantes'] === 3
            );

        $this->get(route('areas.show', $this->tecnologia))
            ->assertOk()
            ->assertSee('Javier Ruiz');
    }

    public function test_supervisor_ve_sus_areas_a_cargo_y_su_area_principal_y_nada_mas(): void
    {
        $this->actingAs($this->supervisor)->get(route('areas.index'))
            ->assertSee('Mantenimiento')->assertSee('Logística')->assertDontSee('Tecnología')
            ->assertViewHas('contadores', fn (array $c) => $c['total'] === 2 && $c['integrantes'] === 2);

        // Integrantes mínimos del área que supervisa, sin datos de contacto.
        $this->get(route('areas.show', $this->mantenimiento))->assertOk()
            ->assertSee('Integrantes del área')->assertSee('Ana Torres')->assertDontSee('ana.torres@example.test')
            ->assertDontSee('Historial de auditoría')->assertDontSee('Editar datos del área')->assertDontSee('Desactivar área');

        // Su área principal sin supervisarla: datos generales, sin listado de integrantes.
        $this->get(route('areas.show', $this->logistica))->assertOk()->assertDontSee('Integrantes del área');

        // Un ID ajeno nunca da acceso.
        $this->get(route('areas.show', $this->tecnologia))->assertForbidden();
        $this->get(route('areas.index', ['q' => 'Tecnología']))->assertSee('No se encontraron áreas');
    }

    public function test_operador_solo_consulta_su_area_con_datos_minimos(): void
    {
        $this->actingAs($this->operador)->get(route('areas.index'))
            ->assertSee('Mantenimiento')->assertDontSee('Logística')->assertDontSee('Tecnología')
            ->assertDontSee(route('areas.create'), false);

        $this->get(route('areas.show', $this->mantenimiento))->assertOk()
            ->assertSee('Laura Gómez')->assertDontSee('Integrantes del área')->assertDontSee('Historial de auditoría');
        $this->get(route('areas.show', $this->logistica))->assertForbidden();
        $this->get(route('areas.show', $this->tecnologia))->assertForbidden();
    }

    public function test_operador_sin_area_ve_estado_vacio_y_ningun_detalle(): void
    {
        $sinArea = User::factory()->create(['area_id' => null]);
        $this->actingAs($sinArea)->get(route('areas.index'))->assertOk()
            ->assertSee('No hay áreas en tu alcance')->assertSee('Todavía no tienes un área asignada');
        $this->get(route('areas.show', $this->mantenimiento))->assertForbidden();
    }

    public function test_auditor_sin_proceso_asignado_no_consulta_areas_ajenas(): void
    {
        $this->actingAs(User::factory()->rol('auditor')->create());

        $respuesta = $this->get(route('areas.index'))->assertOk();
        // Se examina el contenido principal: el menú lateral incluye «Mantenimientos», que contiene el nombre del área.
        foreach ([$this->mantenimiento, $this->logistica, $this->tecnologia] as $area) {
            $this->assertStringNotContainsString(e($area->nombre), $this->contenidoPrincipal($respuesta));
        }
        $respuesta->assertViewHas('contadores', fn (array $c) => $c['total'] === 0
            && ! array_key_exists('integrantes', $c)
        );

        $this->get(route('areas.show', $this->mantenimiento))
            ->assertForbidden();
    }

    public function test_administrador_ve_contacto_de_integrantes(): void
    {
        $this->actingAs(User::factory()->administrador()->create())->get(route('areas.show', $this->mantenimiento))
            ->assertOk()->assertSee('ana.torres@example.test')->assertSee('Editar datos del área');
    }

    public function test_solo_administrador_crea_edita_o_cambia_estado(): void
    {
        $datos = ['codigo' => 'AREA-NUE', 'nombre' => 'Nueva', 'activo' => '1'];
        foreach ([User::factory()->rol('auditor')->create(), $this->supervisor, $this->operador] as $usuario) {
            $this->actingAs($usuario);
            $this->get(route('areas.create'))->assertForbidden();
            $this->post(route('areas.store'), $datos)->assertForbidden();
            $this->get(route('areas.edit', $this->mantenimiento))->assertForbidden();
            $this->put(route('areas.update', $this->mantenimiento), ['nombre' => 'Hackeada'])->assertForbidden();
            $this->patch(route('areas.desactivar', $this->tecnologia))->assertForbidden();
            $this->patch(route('areas.activar', $this->tecnologia))->assertForbidden();
        }
        $this->assertDatabaseMissing('areas', ['codigo' => 'AREA-NUE']);
        $this->assertSame('Mantenimiento', $this->mantenimiento->fresh()->nombre);
        $this->assertTrue($this->tecnologia->fresh()->activo);
    }

    public function test_cambiar_el_rol_a_auditor_no_concede_acceso_global(): void
    {
        $this->actingAs($this->operador)
            ->get(route('areas.show', $this->tecnologia))
            ->assertForbidden();

        $this->operador->forceFill(['rol' => 'auditor'])->save();

        $this->actingAs($this->operador->fresh())
            ->get(route('areas.show', $this->tecnologia))
            ->assertForbidden();
    }

    public function test_identificadores_invalidos_devuelven_404(): void
    {
        $this->actingAs(User::factory()->administrador()->create());
        $this->get('/areas/999999')->assertNotFound();
        $this->get('/areas/abc')->assertNotFound();
        $this->patch('/areas/999999/desactivar')->assertNotFound();
    }
}
