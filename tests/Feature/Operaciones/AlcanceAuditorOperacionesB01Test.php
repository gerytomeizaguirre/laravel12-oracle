<?php

namespace Tests\Feature\Operaciones;

use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class AlcanceAuditorOperacionesB01Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function crearProceso(Area $area, string $codigo): int
    {
        return DB::table('procesos')->insertGetId([
            'codigo' => $codigo,
            'nombre' => 'Proceso '.$codigo,
            'area_id' => $area->id,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function asignar(User $auditor, int $proceso): void
    {
        DB::table('proceso_usuario')->insert([
            'proceso_id' => $proceso,
            'user_id' => $auditor->id,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function crearOrden(
        Area $area,
        User $supervisor,
        string $nombre,
        ?int $proceso = null
    ): Operacion {
        $orden = Operacion::factory()->en($area, $supervisor)
            ->create(['nombre' => $nombre]);

        if ($proceso !== null) {
            $orden->forceFill(['proceso_id' => $proceso])->save();
        }

        return $orden->fresh();
    }

    public function test_auditor_solo_consulta_ordenes_de_procesos_asignados(): void
    {
        $areaA = Area::factory()->create(['codigo' => 'B01-OPA']);
        $areaB = Area::factory()->create(['codigo' => 'B01-OPB']);
        $supervisor = User::factory()->rol('supervisor')->create();

        $procesoA = $this->crearProceso($areaA, 'B01-OPA-P');
        $procesoB = $this->crearProceso($areaB, 'B01-OPB-P');

        $permitida = $this->crearOrden($areaA, $supervisor, 'B01 Orden Permitida', $procesoA);
        $ajena = $this->crearOrden($areaB, $supervisor, 'B01 Orden Ajena', $procesoB);
        $sinProceso = $this->crearOrden($areaA, $supervisor, 'B01 Orden Sin Proceso');

        $auditor = User::factory()->rol('auditor')->create();
        $this->asignar($auditor, $procesoA);

        $this->actingAs($auditor)->get(route('operaciones.index'))
            ->assertOk()
            ->assertSee('B01 Orden Permitida')
            ->assertDontSee('B01 Orden Ajena')
            ->assertDontSee('B01 Orden Sin Proceso');

        $this->get(route('operaciones.show', $permitida))->assertOk();
        $this->get(route('operaciones.show', $ajena))->assertForbidden();
        $this->get(route('operaciones.show', $sinProceso))->assertForbidden();

        $this->assertTrue(Gate::forUser($auditor)->allows('verHistorial', $permitida));
        $this->assertFalse(Gate::forUser($auditor)->allows('verHistorial', $ajena));
        $this->assertFalse(Gate::forUser($auditor)->allows('verHistorial', $sinProceso));

        $this->assertSame(1, Operacion::query()->visiblePara($auditor)->count());
        $this->assertSame(1, Operacion::query()->conProcesoAlAlcance($auditor)->count());
    }

    public function test_revocar_proceso_retira_acceso_a_orden_e_historial(): void
    {
        $area = Area::factory()->create(['codigo' => 'B01-REV']);
        $supervisor = User::factory()->rol('supervisor')->create();
        $proceso = $this->crearProceso($area, 'B01-REV-P');
        $orden = $this->crearOrden($area, $supervisor, 'B01 Orden Revocada', $proceso);

        $auditor = User::factory()->rol('auditor')->create();
        $this->asignar($auditor, $proceso);

        $this->actingAs($auditor)
            ->get(route('operaciones.show', $orden))
            ->assertOk();

        DB::table('proceso_usuario')
            ->where('proceso_id', $proceso)
            ->where('user_id', $auditor->id)
            ->update(['activo' => false, 'updated_at' => now()]);

        $this->get(route('operaciones.show', $orden))->assertForbidden();

        $this->assertFalse(Gate::forUser($auditor)->allows('verHistorial', $orden));
        $this->assertSame(0, Operacion::query()->visiblePara($auditor)->count());
    }

    public function test_proceso_inactivo_conserva_lectura_historica(): void
    {
        $area = Area::factory()->create(['codigo' => 'B01-HOP']);
        $supervisor = User::factory()->rol('supervisor')->create();
        $proceso = $this->crearProceso($area, 'B01-HOP-P');
        $orden = $this->crearOrden($area, $supervisor, 'B01 Orden Historica', $proceso);

        $auditor = User::factory()->rol('auditor')->create();
        $this->asignar($auditor, $proceso);

        DB::table('procesos')->where('id', $proceso)
            ->update(['activo' => false, 'updated_at' => now()]);

        $this->actingAs($auditor)
            ->get(route('operaciones.show', $orden))
            ->assertOk();

        $this->assertTrue(Gate::forUser($auditor)->allows('verHistorial', $orden));
        $this->assertSame(1, Operacion::query()->visiblePara($auditor)->count());
    }
}
