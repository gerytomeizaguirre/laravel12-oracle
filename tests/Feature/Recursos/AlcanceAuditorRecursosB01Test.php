<?php

namespace Tests\Feature\Recursos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class AlcanceAuditorRecursosB01Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function proceso(Area $area, string $codigo): int
    {
        return DB::table('procesos')->insertGetId([
            'codigo' => $codigo, 'nombre' => $codigo, 'area_id' => $area->id,
            'activo' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function asignar(User $auditor, int $proceso): void
    {
        DB::table('proceso_usuario')->insert([
            'proceso_id' => $proceso, 'user_id' => $auditor->id,
            'activo' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_recurso_exige_asignacion_vigente_y_conserva_lectura_de_proceso_inactivo(): void
    {
        $area = Area::factory()->create();
        $a = $this->proceso($area, 'B01-RECA');
        $b = $this->proceso($area, 'B01-RECB');
        $auditor = User::factory()->rol('auditor')->create();
        $this->asignar($auditor, $a);
        $visible = Recurso::factory()->en($area)->create(['codigo' => 'B01-RECURSO-VISIBLE', 'proceso_id' => $a]);
        $ajeno = Recurso::factory()->en($area)->create(['codigo' => 'B01-RECURSO-AJENO', 'proceso_id' => $b]);
        $sinProceso = Recurso::factory()->en($area)->create(['codigo' => 'B01-RECURSO-SIN-PROCESO']);

        $this->actingAs($auditor)->get(route('recursos.index'))->assertOk()
            ->assertSee($visible->codigo)->assertDontSee($ajeno->codigo)->assertDontSee($sinProceso->codigo);
        $this->get(route('recursos.show', $visible))->assertOk();
        $this->get(route('recursos.show', $ajeno))->assertForbidden();
        $this->get(route('recursos.show', $sinProceso))->assertForbidden();
        $this->assertTrue(Gate::forUser($auditor)->allows('verHistorial', $visible));
        $this->assertFalse(Gate::forUser($auditor)->allows('verHistorial', $ajeno));
        $this->assertSame([$visible->id], Recurso::query()->visiblePara($auditor)->pluck('id')->all());

        DB::table('procesos')->where('id', $a)->update(['activo' => false]);
        $this->get(route('recursos.show', $visible))->assertOk();
        DB::table('proceso_usuario')->where('proceso_id', $a)->where('user_id', $auditor->id)->update(['activo' => false]);
        $this->get(route('recursos.show', $visible))->assertForbidden();
        $this->actingAs($auditor)->get(route('recursos.index'))->assertDontSee($visible->codigo);
    }

    public function test_reserva_requiere_acceso_simultaneo_al_recurso_y_a_la_orden(): void
    {
        $area = Area::factory()->create();
        $supervisor = User::factory()->rol('supervisor')->create();
        $auditor = User::factory()->rol('auditor')->create();
        $a = $this->proceso($area, 'B01-RESA');
        $b = $this->proceso($area, 'B01-RESB');
        $this->asignar($auditor, $a);
        $recursoA = Recurso::factory()->en($area)->create(['proceso_id' => $a]);
        $recursoB = Recurso::factory()->en($area)->create(['proceso_id' => $b]);
        $ordenA = Operacion::factory()->en($area, $supervisor)->create(['proceso_id' => $a]);
        $ordenB = Operacion::factory()->en($area, $supervisor)->create(['proceso_id' => $b]);
        $permitida = Reserva::factory()->para($recursoA, $ordenA)->create();
        $recursoAjeno = Reserva::factory()->para($recursoB, $ordenA)->create();
        $ordenAjena = Reserva::factory()->para($recursoA, $ordenB)->create();
        app(RegistrarAuditoria::class)->registrarRecurso('recurso.reserva_creada', $recursoA, $supervisor, ['reserva'], [
            'reserva_id' => ['antes' => null, 'despues' => $ordenAjena->id],
            'operacion_id' => ['antes' => null, 'despues' => $ordenB->id],
        ]);
        app(RegistrarAuditoria::class)->registrarRecurso('recurso.reserva_creada', $recursoA, $supervisor, ['reserva'], [
            'reserva_id' => ['antes' => null, 'despues' => $permitida->id],
            'operacion_id' => ['antes' => null, 'despues' => $ordenA->id],
        ]);

        $this->assertSame([$permitida->id], Reserva::query()->visiblePara($auditor)->pluck('id')->all());
        $html = $this->actingAs($auditor)->get(route('recursos.show', $recursoA))->assertOk()->getContent();
        $this->assertStringContainsString($permitida->codigo, $html);
        $this->assertStringNotContainsString($ordenAjena->codigo, $html);
        $this->assertStringNotContainsString($ordenB->codigo, $html);
        $this->assertStringContainsString('Reserva registrada', $html);
        $this->get(route('recursos.show', $recursoB))->assertForbidden();
        $this->assertFalse(Gate::forUser($auditor)->allows('gestiona', $recursoA));
        $this->assertSame(3, Reserva::query()->count());
        $this->assertNotSame($recursoAjeno->id, $permitida->id);
    }
}
