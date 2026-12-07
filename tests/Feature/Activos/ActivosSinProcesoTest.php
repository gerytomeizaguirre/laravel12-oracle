<?php

namespace Tests\Feature\Activos;

use App\Enums\Rol;
use App\Models\Activo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

class ActivosSinProcesoTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    public function test_el_esquema_reducido_no_conserva_proceso_subarea_ni_aplicabilidad(): void
    {
        $this->assertFalse(Schema::hasColumn('activos', 'proceso_id'));
        $this->assertFalse(Schema::hasColumn('activos', 'subarea_id'));
        $this->assertFalse(Schema::hasColumn('infraestructuras_criticas', 'area_id'));
        $this->assertFalse(Schema::hasColumn('infraestructuras_criticas', 'subarea_id'));
        $this->assertFalse(Schema::hasTable('proceso_tipo_activo'));
    }

    public function test_admin_registra_activo_con_tipo_global_e_infraestructura(): void
    {
        $admin = User::factory()->rol(Rol::Administrador->value)->create();
        $infra = $this->crearInfraestructura();
        $tipo = $this->crearTipoActivo();

        $this->actingAs($admin)->post(route('activos.store'), [
            'codigo' => 'UPS-NUEVA-01', 'nombre' => 'UPS principal', 'tipo_activo_id' => $tipo->id,
            'infraestructura_id' => $infra->id, 'estado_tecnico' => 'operativo', 'activo' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('activos', [
            'codigo' => 'UPS-NUEVA-01', 'tipo_activo_id' => $tipo->id, 'infraestructura_id' => $infra->id,
        ]);
        $this->actingAs($admin)->get(route('activos.show', Activo::firstOrFail()))->assertOk()
            ->assertSee('UPS principal')->assertSee($infra->nombre);
    }

    public function test_alta_rechaza_referencias_anteriores_y_tipo_inactivo(): void
    {
        $admin = User::factory()->rol(Rol::Administrador->value)->create();
        $infra = $this->crearInfraestructura();
        $tipo = $this->crearTipoActivo(['activo' => false]);
        $datos = ['codigo' => 'UPS-NUEVA-02', 'nombre' => 'UPS secundaria', 'tipo_activo_id' => $tipo->id,
            'infraestructura_id' => $infra->id, 'estado_tecnico' => 'operativo', 'activo' => '1'];

        $this->actingAs($admin)->post(route('activos.store'), $datos)->assertSessionHasErrors('tipo_activo_id');
        $this->actingAs($admin)->post(route('activos.store'), $datos + ['proceso_id' => 1])->assertSessionHasErrors('proceso_id');
        $this->assertSame(0, DB::table('activos')->count());
    }
}
