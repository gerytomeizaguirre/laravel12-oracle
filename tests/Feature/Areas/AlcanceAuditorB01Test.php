<?php

namespace Tests\Feature\Areas;

use App\Models\Area;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AlcanceAuditorB01Test extends TestCase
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

    private function asignar(User $auditor, int $procesoId): void
    {
        DB::table('proceso_usuario')->insert([
            'proceso_id' => $procesoId,
            'user_id' => $auditor->id,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_auditor_sin_asignaciones_no_ve_areas(): void
    {
        $area = Area::factory()->create([
            'codigo' => 'B01-A1',
            'nombre' => 'B01 Mantenimiento',
        ]);

        $auditor = User::factory()->rol('auditor')->create();

        $this->actingAs($auditor)
            ->get(route('areas.index'))
            ->assertOk()
            ->assertDontSee('B01 Mantenimiento');

        $this->get(route('areas.show', $area))
            ->assertForbidden();
    }

    public function test_auditor_solo_ve_area_de_proceso_asignado(): void
    {
        $areaA = Area::factory()->create([
            'codigo' => 'B01-A2',
            'nombre' => 'B01 Logistica',
        ]);

        $areaB = Area::factory()->create([
            'codigo' => 'B01-A3',
            'nombre' => 'B01 Tecnologia',
        ]);

        $auditor = User::factory()->rol('auditor')->create();

        $procesoA = $this->crearProceso($areaA, 'B01-P1');
        $this->crearProceso($areaB, 'B01-P2');

        $this->asignar($auditor, $procesoA);

        User::factory()->create([
            'name' => 'B01 Persona Privada',
            'area_id' => $areaA->id,
        ]);

        $this->actingAs($auditor)
            ->get(route('areas.index'))
            ->assertOk()
            ->assertSee('B01 Logistica')
            ->assertDontSee('B01 Tecnologia');

        $this->get(route('areas.show', $areaA))
            ->assertOk()
            ->assertDontSee('B01 Persona Privada');

        $this->get(route('areas.show', $areaB))
            ->assertForbidden();
    }

    public function test_revocacion_retira_acceso_de_auditor(): void
    {
        $area = Area::factory()->create([
            'codigo' => 'B01-A4',
            'nombre' => 'B01 Operaciones',
        ]);

        $auditor = User::factory()->rol('auditor')->create();

        $proceso = $this->crearProceso($area, 'B01-P3');
        $this->asignar($auditor, $proceso);

        $this->actingAs($auditor)
            ->get(route('areas.show', $area))
            ->assertOk();

        DB::table('proceso_usuario')
            ->where('proceso_id', $proceso)
            ->where('user_id', $auditor->id)
            ->update([
                'activo' => false,
                'updated_at' => now(),
            ]);

        $this->get(route('areas.show', $area))
            ->assertForbidden();
    }

    public function test_auditor_recibe_solo_estructura_minima_de_area(): void
    {
        $responsable = User::factory()->rol('supervisor')->create([
            'name' => 'B01 Responsable Secreto',
        ]);

        $area = Area::factory()->create([
            'codigo' => 'B01-MIN',
            'nombre' => 'B01 Area Visible',
            'descripcion' => 'B01 Descripcion Confidencial',
            'responsable_id' => $responsable->id,
        ]);

        User::factory()->create([
            'name' => 'B01 Persona Oculta',
            'area_id' => $area->id,
        ]);

        $auditor = User::factory()->rol('auditor')->create();
        $proceso = $this->crearProceso($area, 'B01-MIN-P');
        $this->asignar($auditor, $proceso);

        $this->actingAs($auditor)
            ->get(route('areas.index'))
            ->assertOk()
            ->assertSee('B01 Area Visible')
            ->assertDontSee('B01 Responsable Secreto')
            ->assertDontSee('B01 Persona Oculta')
            ->assertDontSee('B01 Descripcion Confidencial')
            ->assertViewHas('contadores', fn (array $c) => $c['total'] === 1
                && ! array_key_exists('integrantes', $c)
                && ! array_key_exists('sin_responsable', $c)
            )
            ->assertViewHas('areas', fn ($paginas) => $paginas->total() === 1
                && array_keys($paginas->items()[0]->getAttributes())
                    === ['id', 'codigo', 'nombre', 'activo']
                && ! $paginas->items()[0]->relationLoaded('responsable')
            );

        $this->get(route('areas.show', $area))
            ->assertOk()
            ->assertSee('B01 Area Visible')
            ->assertDontSee('B01 Responsable Secreto')
            ->assertDontSee('B01 Persona Oculta')
            ->assertDontSee('B01 Descripcion Confidencial')
            ->assertViewHas('area', fn (Area $a) => ! $a->relationLoaded('responsable')
                && ! $a->relationLoaded('creadoPor')
                && ! array_key_exists(
                    'integrantes_activos_count',
                    $a->getAttributes()
                )
            );
    }

    public function test_auditor_no_puede_consultar_responsables_por_filtros(): void
    {
        $responsable = User::factory()->rol('supervisor')->create([
            'name' => 'B01 Responsable Buscado',
        ]);

        $area = Area::factory()->create([
            'codigo' => 'B01-FIL',
            'nombre' => 'B01 Area Autorizada',
            'responsable_id' => $responsable->id,
        ]);

        $auditor = User::factory()->rol('auditor')->create();
        $proceso = $this->crearProceso($area, 'B01-FIL-P');
        $this->asignar($auditor, $proceso);

        $this->actingAs($auditor)
            ->get(route('areas.index', [
                'q' => 'B01 Responsable Buscado',
            ]))
            ->assertOk()
            ->assertViewHas('areas', fn ($paginas) => $paginas->total() === 0
            );

        $this->get(route('areas.index', [
            'responsable' => 'sin',
        ]))
            ->assertOk()
            ->assertViewHas('areas', fn ($paginas) => $paginas->total() === 1
            );
    }

    public function test_auditor_conserva_consulta_historica_de_proceso_inactivo(): void
    {
        $area = Area::factory()->create([
            'codigo' => 'B01-HIS',
            'nombre' => 'B01 Area Historica',
        ]);

        $auditor = User::factory()->rol('auditor')->create();
        $proceso = $this->crearProceso($area, 'B01-HIS-P');
        $this->asignar($auditor, $proceso);

        DB::table('procesos')
            ->where('id', $proceso)
            ->update([
                'activo' => false,
                'updated_at' => now(),
            ]);

        $this->actingAs($auditor)
            ->get(route('areas.show', $area))
            ->assertOk();

        DB::table('proceso_usuario')
            ->where('proceso_id', $proceso)
            ->where('user_id', $auditor->id)
            ->update([
                'activo' => false,
                'updated_at' => now(),
            ]);

        $this->get(route('areas.show', $area))
            ->assertForbidden();
    }
}
