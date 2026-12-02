<?php

namespace Tests\Feature\Dashboard;

use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\User;
use App\Queries\Dashboard\PanelOperativo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PanelOperativoTest extends TestCase
{
    use RefreshDatabase;

    public function test_panel_requiere_sesion_y_muestra_estado_vacio_real(): void
    {
        $this->get(route('panel.indicadores'))->assertRedirect(route('login'));

        $admin = User::factory()->create(['rol' => 'administrador', 'activo' => true]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($admin)->get(route('panel.indicadores'))
            ->assertOk()->assertSee('Panel de control')->assertSee('Total accesible')->assertSee('Sin actividades asignadas pendientes.');
        $this->assertLessThan(40, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    public function test_operador_no_recibe_seccion_financiera_y_filtro_ajeno_se_rechaza(): void
    {
        $operador = User::factory()->create(['rol' => 'operador', 'activo' => true]);
        $this->actingAs($operador)->get(route('panel.indicadores'))
            ->assertOk()->assertDontSee('Situación financiera')->assertDontSee('cierre financiero definitivo');
        $this->actingAs($operador)->get(route('panel.indicadores', ['area' => 999]))->assertSessionHasErrors('filtros');
    }

    public function test_revision_no_equivale_a_finalizada_y_cancelada_no_cuenta_como_atrasada(): void
    {
        $admin = User::factory()->administrador()->create();
        $vencida = now(Operacion::ZONA)->subDays(2)->toDateString();
        $inicio = now(Operacion::ZONA)->subDays(4)->toDateString();
        $revision = Operacion::factory()->estado(EstadoOperacion::EnRevision)->create(['fecha_inicio' => $inicio, 'fecha_limite' => $vencida]);
        Operacion::factory()->estado(EstadoOperacion::Cancelada)->create(['fecha_inicio' => $inicio, 'fecha_limite' => $vencida]);
        Actividad::factory()->en($revision)->estado(EstadoActividad::Pendiente)->create();
        Actividad::factory()->en($revision)->estado(EstadoActividad::Pendiente)->create();

        $this->actingAs($admin)->get(route('panel.indicadores'))->assertOk()
            ->assertSee('En revisión')->assertSee('Atrasadas según fecha límite');
        $datos = app(PanelOperativo::class)->consultar($admin, null, null);
        $this->assertSame(2, $datos['operaciones']['total']);
        $this->assertSame(1, $datos['operaciones']['estados']['en_revision']['total']);
        $this->assertSame(0, $datos['operaciones']['estados']['finalizada']['total']);
        $this->assertSame(1, $datos['operaciones']['atrasadas']);
        $this->assertSame(2, $datos['actividades']['estados']['pendiente']['total']);
    }

    public function test_operador_cuenta_solo_actividades_asignadas_a_su_cuenta(): void
    {
        $orden = Operacion::factory()->create();
        $operador = User::factory()->rol('operador')->create(['area_id' => $orden->area_id]);
        $otro = User::factory()->rol('operador')->create(['area_id' => $orden->area_id]);
        $propia = Actividad::factory()->en($orden, $operador)->create();
        Actividad::factory()->en($orden, $otro)->create();

        $datos = app(PanelOperativo::class)->consultar($operador, null, null);
        $this->assertSame(1, $datos['operaciones']['total']);
        $this->assertSame(1, $datos['actividades']['estados']['pendiente']['total']);
        $this->assertSame([$propia->id], $datos['actividades']['propias']->modelKeys());
        $this->actingAs($operador)->get(route('panel.indicadores'))->assertOk()->assertSee($propia->codigo);
    }

    public function test_filtro_de_area_no_amplia_al_supervisor(): void
    {
        $propia = Operacion::factory()->create();
        $ajena = Operacion::factory()->create();
        $supervisor = $propia->supervisor;
        $admin = User::factory()->administrador()->create();

        $this->assertSame(1, app(PanelOperativo::class)
            ->consultar($admin, $propia->area_id, null)['operaciones']['total']);
        $this->actingAs($supervisor)->get(route('panel.indicadores', ['area' => $ajena->area_id]))
            ->assertSessionHasErrors('filtros');
        $this->actingAs($supervisor)->get(route('panel.indicadores', ['area' => $propia->area_id]))
            ->assertOk()->assertSee($propia->codigo)->assertDontSee($ajena->codigo);
    }
}
