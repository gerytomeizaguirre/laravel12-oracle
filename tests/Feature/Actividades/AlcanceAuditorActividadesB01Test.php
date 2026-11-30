<?php

namespace Tests\Feature\Actividades;

use App\Enums\EstadoActividad;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\Operacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class AlcanceAuditorActividadesB01Test extends TestCase
{
    use ContextoActividades, RefreshDatabase;

    private Actividad $propiaB01;

    private Actividad $ajenaB01;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->prepararContexto();

        $this->propiaB01 = $this->actividad(
            EstadoActividad::EnEjecucion,
            ['nombre' => 'B01 Actividad Permitida']
        );

        $otraOrden = Operacion::factory()
            ->en($this->otraArea, $this->otroSupervisor)
            ->create();

        $this->ajenaB01 = Actividad::factory()
            ->en($otraOrden, $this->otroOperador)
            ->create(['nombre' => 'B01 Actividad Ajena']);
    }

    private function vincularProceso(
        Operacion $orden,
        Area $area,
        string $codigo
    ): int {
        $proceso = DB::table('procesos')->insertGetId([
            'codigo' => $codigo,
            'nombre' => 'Proceso '.$codigo,
            'area_id' => $area->id,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $orden->forceFill(['proceso_id' => $proceso])->save();

        return $proceso;
    }

    private function asignarProceso(int $proceso): void
    {
        DB::table('proceso_usuario')->insert([
            'proceso_id' => $proceso,
            'user_id' => $this->auditor->id,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_sin_asignacion_no_hay_acceso_a_actividades(): void
    {
        $this->actingAs($this->auditor)
            ->get(route('actividades.index'))
            ->assertOk()
            ->assertDontSee('B01 Actividad Permitida')
            ->assertDontSee('B01 Actividad Ajena');

        $this->get(route('actividades.show', $this->propiaB01))
            ->assertForbidden();

        $this->get(route('actividades.show', $this->ajenaB01))
            ->assertForbidden();

        $this->assertSame(
            0,
            Actividad::query()->visiblePara($this->auditor)->count()
        );

        $this->assertFalse(
            Gate::forUser($this->auditor)
                ->allows('verHistorial', $this->propiaB01)
        );
    }

    public function test_solo_consulta_actividades_de_procesos_asignados(): void
    {
        $procesoA = $this->vincularProceso(
            $this->operacion,
            $this->area,
            'B01-ACT-P1'
        );

        $this->vincularProceso(
            $this->ajenaB01->operacion,
            $this->otraArea,
            'B01-ACT-P2'
        );

        $this->asignarProceso($procesoA);

        $ordenSinProceso = Operacion::factory()
            ->en($this->area, $this->laura)
            ->create();

        $sinProceso = Actividad::factory()
            ->en($ordenSinProceso, $this->pedro)
            ->create(['nombre' => 'B01 Actividad Sin Proceso']);

        $this->actingAs($this->auditor)
            ->get(route('actividades.index'))
            ->assertOk()
            ->assertSee('B01 Actividad Permitida')
            ->assertDontSee('B01 Actividad Ajena')
            ->assertDontSee('B01 Actividad Sin Proceso');

        $this->get(route('actividades.show', $this->propiaB01))
            ->assertOk()
            ->assertDontSee('Editar actividad')
            ->assertDontSee('Agregar tarea')
            ->assertDontSee('Subir evidencia');

        $this->get(route('actividades.show', $this->ajenaB01))
            ->assertForbidden();

        $this->get(route('actividades.show', $sinProceso))
            ->assertForbidden();

        $this->assertSame(
            1,
            Actividad::query()->visiblePara($this->auditor)->count()
        );

        $this->assertTrue(
            Gate::forUser($this->auditor)
                ->allows('verHistorial', $this->propiaB01)
        );

        $this->assertFalse(
            Gate::forUser($this->auditor)
                ->allows('verHistorial', $this->ajenaB01)
        );
    }

    public function test_revocacion_retira_acceso_y_proceso_inactivo_no(): void
    {
        $proceso = $this->vincularProceso(
            $this->operacion,
            $this->area,
            'B01-ACT-REV'
        );

        $this->asignarProceso($proceso);

        DB::table('procesos')
            ->where('id', $proceso)
            ->update([
                'activo' => false,
                'updated_at' => now(),
            ]);

        $this->actingAs($this->auditor)
            ->get(route('actividades.show', $this->propiaB01))
            ->assertOk();

        DB::table('proceso_usuario')
            ->where('proceso_id', $proceso)
            ->where('user_id', $this->auditor->id)
            ->update([
                'activo' => false,
                'updated_at' => now(),
            ]);

        $this->get(route('actividades.show', $this->propiaB01))
            ->assertForbidden();

        $this->assertSame(
            0,
            Actividad::query()->visiblePara($this->auditor)->count()
        );

        $this->assertFalse(
            Gate::forUser($this->auditor)
                ->allows('verHistorial', $this->propiaB01)
        );
    }
}
