<?php

namespace Tests\Feature\Calendario;

use App\Actions\Mantenimiento\ProgramarMantenimiento;
use App\Enums\NivelAplicacion;
use App\Models\Activo;
use App\Models\Area;
use App\Models\CatalogoActividad;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\User;
use App\Queries\Calendario\CalendarioInstitucional;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\TestCase;

/**
 * M11.2: mantenimiento preventivo en el calendario. Fechas previstas calculadas con CalendarioPreventivo (marcadas
 * «Previsto», sin crear nada), ocurrencias reales con su estado y órdenes generadas mostradas una sola vez.
 */
class CalendarioPreventivoTest extends TestCase
{
    use ContextoCatalogo, RefreshDatabase;

    private User $laura;

    private User $pedro;

    private Proceso $elec;

    private Activo $tablero;

    private CatalogoActividad $inspeccion;

    private CarbonImmutable $hoy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hoy = CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA);
        $this->travelTo($this->hoy);
        $area = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $area->id]);
        $this->tablero = $this->activo($this->elec, $this->tipo([$this->elec]), ['codigo' => 'TAB-01', 'nombre' => 'Tablero principal']);
        $this->laura = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $area->supervisores()->attach($this->laura->id);
        $this->pedro = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        foreach ([$this->laura, $this->pedro] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }
        $this->inspeccion = $this->plantilla('INSP', ['periodicidad' => 'tiempo', 'tiempo_intervalo' => 1, 'tiempo_unidad' => 'meses']);
        $this->regla($this->inspeccion, NivelAplicacion::Proceso, $this->elec);
    }

    private function plan(array $cambios = []): PlanMantenimiento
    {
        $datos = $cambios + [
            'codigo' => 'PM-TAB-01', 'nombre' => 'Inspección del tablero', 'activo' => '1',
            'proceso_id' => $this->elec->id, 'activo_id' => $this->tablero->id, 'catalogo_actividad_id' => $this->inspeccion->id,
            'responsable_id' => $this->laura->id, 'periodicidad' => 'tiempo', 'tiempo_intervalo' => '1', 'tiempo_unidad' => 'semanas',
            'fecha_inicio' => '2027-03-04', 'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta', 'plazo_dias' => '2',
        ];
        $this->actingAs($this->laura)->post(route('planes.store'), $datos)->assertSessionHasNoErrors();

        return PlanMantenimiento::query()->where('codigo', $datos['codigo'])->sole();
    }

    private function eventos(User $actor, string $desde = '2027-03-01', string $hasta = '2027-04-04'): array
    {
        return app(CalendarioInstitucional::class)->consultar($actor, CarbonImmutable::parse($desde), CarbonImmutable::parse($hasta), ['preventivo']);
    }

    public function test_fechas_previstas_marcadas_y_sin_escrituras_al_consultar(): void
    {
        $plan = $this->plan();
        $conteos = fn () => [OcurrenciaMantenimiento::query()->count(), Operacion::query()->count(), DB::table('notifications')->count()];
        $antes = $conteos();

        $eventos = $this->eventos($this->laura);
        $this->assertSame(["previsto-{$plan->id}-prevista-2027-03-04", "previsto-{$plan->id}-prevista-2027-03-11", "previsto-{$plan->id}-prevista-2027-03-18",
            "previsto-{$plan->id}-prevista-2027-03-25", "previsto-{$plan->id}-prevista-2027-04-01"], array_column($eventos, 'id'));
        $this->assertSame([true], array_values(array_unique(array_column($eventos, 'previsto'))));
        $this->assertSame(['Previsto'], array_values(array_unique(array_column($eventos, 'estado'))));

        $this->actingAs($this->laura)->get(route('calendario', ['fecha' => '2027-03-10']))->assertOk()->assertSee('Previsto:')->assertSee('PM-TAB-01');
        $this->actingAs($this->pedro)->get(route('calendario', ['vista' => 'agenda', 'fecha' => '2027-03-01', 'hasta' => '2027-04-30']))->assertOk()->assertSee('PM-TAB-01');
        $this->assertSame($antes, $conteos(), 'Ver el calendario no genera ocurrencias, órdenes ni avisos.');
    }

    public function test_orden_generada_no_se_duplica_y_ocurrencia_real_conserva_su_estado(): void
    {
        $plan = $this->plan(['tiempo_unidad' => 'meses']);
        app(ProgramarMantenimiento::class)->ejecutar($this->hoy);
        $orden = Operacion::query()->sole();
        $this->assertSame('2027-03-04', $orden->fecha_inicio->toDateString());
        DB::table('ocurrencias_mantenimiento')->insert(['plan_mantenimiento_id' => $plan->id, 'fecha_programada' => '2027-04-04', 'clave_hito' => 'tiempo:2027-04-04', 'estado' => 'bloqueada',
            'origen' => 'programador', 'motivos' => json_encode(['ejecutor_id']), 'created_at' => now(), 'updated_at' => now()]);

        $ids = array_column($this->eventos($this->laura, '2027-03-04', '2027-05-04'), 'id');
        $this->assertContains("operacion-{$orden->id}-inicio-2027-03-04", $ids, 'La orden generada aparece como orden preventiva.');
        $this->assertNotContains("previsto-{$plan->id}-prevista-2027-03-04", $ids);
        $this->assertEmpty(array_filter($ids, fn ($id) => str_starts_with($id, 'ocurrencia-') && str_ends_with($id, '2027-03-04')));
        $bloqueada = OcurrenciaMantenimiento::query()->where('estado', 'bloqueada')->sole();
        $this->assertContains("ocurrencia-{$bloqueada->id}-programada-2027-04-04", $ids);
        $this->assertNotContains("previsto-{$plan->id}-prevista-2027-04-04", $ids);
        $this->assertContains("previsto-{$plan->id}-prevista-2027-05-04", $ids);
        $porCategoria = collect($this->eventos($this->laura, '2027-03-04', '2027-05-04'))->keyBy('id');
        $this->assertSame(['preventivo', 'Bloqueada: configuración faltante'], [$porCategoria["operacion-{$orden->id}-inicio-2027-03-04"]['categoria'],
            $porCategoria["ocurrencia-{$bloqueada->id}-programada-2027-04-04"]['estado']]);
    }

    public function test_previstas_limitadas_por_rango_por_plan_y_por_acceso(): void
    {
        $diario = $this->plan(['codigo' => 'PM-DIARIO', 'tiempo_unidad' => 'dias']);
        $this->plan(['codigo' => 'PM-INACTIVO', 'activo' => '0']);
        $eventos = $this->eventos($this->laura, '2027-03-01', '2027-05-01');
        $diarias = array_filter($eventos, fn ($e) => $e['origen_id'] === $diario->id);
        $this->assertCount(59, $diarias, 'Del 4 de marzo al 1 de mayo, ambos incluidos.');
        $this->assertLessThanOrEqual(CalendarioInstitucional::MAX_PREVISTAS_POR_PLAN, count($diarias));
        $this->assertEmpty(array_filter($eventos, fn ($e) => str_contains($e['titulo'], 'PM-INACTIVO')));
        // Fechas pasadas no se prevén.
        $this->assertEmpty($this->eventos($this->laura, '2027-01-01', '2027-02-28'));

        $ajeno = User::factory()->rol('supervisor')->create();
        $this->assertSame([], $this->eventos($ajeno));
        $this->actingAs($ajeno)->get(route('calendario', ['fecha' => '2027-03-10']))->assertOk()->assertDontSee('PM-TAB-01')->assertDontSee('PM-DIARIO');
    }
}
