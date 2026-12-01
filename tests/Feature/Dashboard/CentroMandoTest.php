<?php

namespace Tests\Feature\Dashboard;

use App\Enums\EstadoOperacion;
use App\Enums\EstadoTecnico;
use App\Models\Operacion;
use App\Models\User;
use App\Queries\Dashboard\CentroMando;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Fase 5 (mejora 3, M11): centro de mando ejecutivo. Reutiliza PanelOperativo y aplica visiblePara en cada población;
 * solo conteos y la definición estable de «trabajo pendiente» de D-11 §2.2. SQLite :memory:.
 */
class CentroMandoTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00', Operacion::ZONA));
    }

    private function consultar(User $actor, ?int $area = null, ?int $proceso = null): array
    {
        return app(CentroMando::class)->consultar($actor, $area, $proceso,
            CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-10'));
    }

    public function test_requiere_sesion_y_el_operador_no_accede_ni_lo_ve_en_el_menu(): void
    {
        $this->get(route('centro-mando'))->assertRedirect(route('login'));
        $operador = User::factory()->rol('operador')->create();
        $this->actingAs($operador)->get(route('centro-mando'))->assertForbidden();
        $this->actingAs($operador)->get(route('dashboard'))->assertOk()->assertDontSee(route('centro-mando'));

        foreach (['administrador', 'supervisor', 'auditor'] as $rol) {
            $this->actingAs(User::factory()->rol($rol)->create())->get(route('centro-mando'))->assertOk()
                ->assertSee('Centro de mando')->assertSee(route('centro-mando'));
        }
    }

    public function test_estado_vacio_real_sin_metricas_no_definidas(): void
    {
        $admin = User::factory()->administrador()->create();
        DB::enableQueryLog();
        $respuesta = $this->actingAs($admin)->get(route('centro-mando'))->assertOk();
        $this->assertLessThan(60, count(DB::getQueryLog()));
        DB::disableQueryLog();

        $respuesta->assertSee('Ningún activo habilitado de tu alcance está averiado o fuera de servicio.')
            ->assertDontSee('No hay información económica en las órdenes de tu alcance.')
            ->assertDontSee('MTBF')->assertDontSee('OEE')->assertDontSee('Disponibilidad %');
        $this->assertSame(0, $this->consultar($admin)['trabajo']['pendientes']);
    }

    public function test_trabajo_pendiente_cuenta_cada_orden_una_vez_y_respeta_el_alcance_del_supervisor(): void
    {
        $vencida = Operacion::factory()->create(['fecha_inicio' => '2026-11-20', 'fecha_limite' => '2026-12-05']);
        $supervisor = $vencida->supervisor;
        $enPlazo = Operacion::factory()->create(['area_id' => $vencida->area_id, 'supervisor_id' => $supervisor->id,
            'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-20']);
        Operacion::factory()->estado(EstadoOperacion::Cancelada)->create(['area_id' => $vencida->area_id, 'supervisor_id' => $supervisor->id,
            'fecha_inicio' => '2026-11-01', 'fecha_limite' => '2026-11-10']);
        $ajena = Operacion::factory()->create(['fecha_inicio' => '2026-11-01', 'fecha_limite' => '2026-11-15']);

        $propio = $this->consultar($supervisor)['trabajo'];
        $this->assertSame(['pendientes' => 2, 'vencidas' => 1, 'en_plazo' => 1],
            ['pendientes' => $propio['pendientes'], 'vencidas' => $propio['vencidas'], 'en_plazo' => $propio['en_plazo']]);
        $global = $this->consultar(User::factory()->administrador()->create())['trabajo'];
        $this->assertSame([3, 2, 1], [$global['pendientes'], $global['vencidas'], $global['en_plazo']]);

        $this->actingAs($supervisor)->get(route('centro-mando'))->assertOk()
            ->assertSeeInOrder(['data-pendientes', '2', 'data-vencidas', '1', 'data-en-plazo', '1'], false);
        $this->actingAs($supervisor)->get(route('centro-mando', ['area' => $ajena->area_id]))->assertSessionHasErrors('filtros');
        $this->assertSame(1, $this->consultar(User::factory()->administrador()->create(), $enPlazo->area_id)['trabajo']['vencidas']);
    }

    public function test_activos_que_requieren_atencion_solo_del_alcance_y_sin_llamarlos_criticos(): void
    {
        $proceso = $this->proceso(['codigo' => 'ELEC']);
        $otro = $this->proceso(['codigo' => 'HID']);
        $tipo = $this->tipo([$proceso, $otro]);
        $this->activo($proceso, $tipo, ['codigo' => 'GEN-001', 'estado_tecnico' => EstadoTecnico::Averiado]);
        $this->activo($proceso, $tipo, ['codigo' => 'GEN-002', 'estado_tecnico' => EstadoTecnico::Operativo]);
        $this->activo($otro, $tipo, ['codigo' => 'BOM-009', 'estado_tecnico' => EstadoTecnico::FueraDeServicio]);
        $auditor = $this->lectorCon('auditor', $proceso);

        $datos = $this->consultar($auditor)['activos'];
        $this->assertSame(2, $datos['total']);
        $this->assertSame(1, $datos['por_estado']['averiado']['total']);
        $this->assertSame(0, $datos['por_estado']['fuera_de_servicio']['total']);
        $this->assertSame(['GEN-001'], $datos['atencion']->pluck('codigo')->all());

        $this->actingAs($auditor)->get(route('centro-mando'))->assertOk()->assertSee('GEN-001')
            ->assertDontSee('BOM-009')->assertDontSee('Activos críticos');
        $this->assertSame(['BOM-009', 'GEN-001'], $this->consultar(User::factory()->administrador()->create())['activos']['atencion']->pluck('codigo')->all());
        $this->actingAs($auditor)->get(route('centro-mando', ['proceso' => $otro->id]))->assertSessionHasErrors('filtros');
    }

    public function test_mantenimiento_realizado_se_cuenta_por_fin_real_dentro_del_periodo_civil(): void
    {
        $orden = Operacion::factory()->create();
        $ajena = Operacion::factory()->create();
        $base = ['resultado' => 'resuelta', 'ejecutor_id' => $orden->supervisor_id, 'diagnostico' => 'Revisión', 'trabajo_realizado' => 'Ajuste',
            'registrada_por_id' => $orden->supervisor_id, 'actualizada_por_id' => $orden->supervisor_id, 'created_at' => now(), 'updated_at' => now()];
        // 1 dic 00:30 en Tegucigalpa = 06:30 UTC: dentro. 30 nov 23:30 local = 1 dic 05:30 UTC: fuera del período civil.
        DB::table('intervenciones_mantenimiento')->insert([
            $base + ['operacion_id' => $orden->id, 'tipo' => 'correctiva', 'inicio_real' => '2026-12-01 06:00:00', 'fin_real' => '2026-12-01 06:30:00'],
            $base + ['operacion_id' => Operacion::factory()->create(['area_id' => $orden->area_id, 'supervisor_id' => $orden->supervisor_id])->id,
                'tipo' => 'preventiva', 'inicio_real' => '2026-12-01 05:00:00', 'fin_real' => '2026-12-01 05:30:00'],
            $base + ['operacion_id' => $ajena->id, 'tipo' => 'correctiva', 'inicio_real' => '2026-12-02 15:00:00', 'fin_real' => '2026-12-02 16:00:00'],
        ]);

        $propias = $this->consultar($orden->supervisor)['mantenimiento']['realizadas'];
        $this->assertSame([1, 0, 0], [$propias['correctiva']['total'], $propias['preventiva']['total'], $propias['inspeccion']['total']]);
        $this->assertSame(2, $this->consultar(User::factory()->administrador()->create())['mantenimiento']['realizadas']['correctiva']['total']);
    }

    public function test_filtros_invalidos_y_periodo_maximo(): void
    {
        $admin = User::factory()->administrador()->create();
        $this->actingAs($admin)->get(route('centro-mando', ['desde' => '2026-12-10', 'hasta' => '2026-12-01']))->assertSessionHasErrors('hasta');
        $this->actingAs($admin)->get(route('centro-mando', ['desde' => '2025-01-01', 'hasta' => '2026-12-10']))->assertSessionHasErrors('hasta');
        $this->actingAs($admin)->get(route('centro-mando', ['desde' => '10/12/2026']))->assertSessionHasErrors('desde');
        $this->actingAs($admin)->get(route('centro-mando', ['area' => 99999]))->assertSessionHasErrors('filtros');
        $this->actingAs($admin)->get(route('centro-mando', ['desde' => '2026-01-01', 'hasta' => '2026-12-31']))->assertOk();
        $this->actingAs($admin)->post(route('centro-mando'))->assertStatus(405);
    }

    /**
     * Fase 6, integración de B-01 (D-02): los indicadores del Auditor solo cuentan órdenes, activos y planes de procesos
     * con asignación vigente; nunca órdenes sin proceso. La inactivación conserva el alcance; la revocación lo retira.
     */
    public function test_b01_indicadores_del_auditor_limitados_a_procesos_asignados(): void
    {
        $proceso = $this->proceso(['codigo' => 'ELEC']);
        $otro = $this->proceso(['codigo' => 'HID']);
        $tipo = $this->tipo([$proceso, $otro]);
        $this->activo($proceso, $tipo, ['codigo' => 'GEN-001', 'estado_tecnico' => EstadoTecnico::Averiado]);
        $this->activo($otro, $tipo, ['codigo' => 'BOM-009', 'estado_tecnico' => EstadoTecnico::FueraDeServicio]);
        Operacion::factory()->create(['proceso_id' => $proceso->id, 'fecha_inicio' => '2026-11-20', 'fecha_limite' => '2026-12-05']);
        Operacion::factory()->create(['proceso_id' => $otro->id, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-20']);
        Operacion::factory()->create(['proceso_id' => null, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-20']);

        $sinAsignacion = User::factory()->rol('auditor')->create();
        $vacio = $this->consultar($sinAsignacion);
        $this->assertSame([0, 0], [$vacio['trabajo']['pendientes'], $vacio['activos']['total']]);
        $this->actingAs($sinAsignacion)->get(route('centro-mando'))->assertOk()
            ->assertSeeInOrder(['data-pendientes', '0'], false)->assertDontSee('GEN-001')->assertDontSee('BOM-009');
        $this->actingAs($sinAsignacion)->get(route('centro-mando', ['proceso' => $proceso->id]))->assertSessionHasErrors('filtros');

        $auditor = $this->lectorCon('auditor', $proceso);
        $propio = $this->consultar($auditor);
        $this->assertSame([1, 1, 1], [$propio['trabajo']['pendientes'], $propio['trabajo']['vencidas'], $propio['activos']['total']]);
        $this->actingAs($auditor)->get(route('centro-mando'))->assertOk()->assertSee('GEN-001')->assertDontSee('BOM-009');
        $this->actingAs($auditor)->get(route('centro-mando', ['proceso' => $otro->id]))->assertSessionHasErrors('filtros');
        $this->assertSame(3, $this->consultar(User::factory()->administrador()->create())['trabajo']['pendientes']);

        $proceso->forceFill(['activo' => false])->save();
        $this->assertSame(1, $this->consultar($auditor)['trabajo']['pendientes']);
        DB::table('proceso_usuario')->where('proceso_id', $proceso->id)->where('user_id', $auditor->id)->update(['activo' => false]);
        $revocado = $this->consultar($auditor->fresh());
        $this->assertSame([0, 0], [$revocado['trabajo']['pendientes'], $revocado['activos']['total']]);
        $this->actingAs($auditor)->get(route('centro-mando'))->assertOk()->assertDontSee('GEN-001');
    }
}
