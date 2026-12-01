<?php

namespace Tests\Feature\Tendencias;

use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\User;
use App\Queries\Tendencias\TendenciasEconomicas;
use App\Queries\Tendencias\TendenciasOperaciones;
use App\Queries\Tendencias\TendenciasReservas;
use App\Support\Tendencias\FiltrosTendencia;
use App\Support\Tendencias\Periodo;
use App\Support\Tendencias\Variacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Presupuestos\ContextoPagos;
use Tests\TestCase;

class TendenciasM114Test extends TestCase
{
    use ContextoPagos, RefreshDatabase;

    private function filtro(): FiltrosTendencia
    {
        return new FiltrosTendencia(new Periodo('mes', '2026-01-01', '2026-03-31'));
    }

    public function test_catalogo_es_privado_y_consulta_los_siete_grupos_sin_escrituras(): void
    {
        $this->get('/tendencias')->assertRedirect(route('login'));
        $admin = User::factory()->administrador()->create();
        foreach (['operaciones', 'actividades', 'tickets', 'mantenimiento', 'proyectos', 'reservas'] as $grupo) {
            $this->actingAs($admin)->get(route('tendencias.index', ['grupo' => $grupo]))
                ->assertOk()->assertSee('Tendencias e indicadores históricos');
        }
        $this->actingAs($admin)->get(route('tendencias.index', ['grupo' => 'economico']))->assertForbidden();
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_registro_por_mes_y_estado_actual_no_reconstruyen_estados_pasados(): void
    {
        $admin = User::factory()->administrador()->create();
        $orden = Operacion::factory()->create();
        $orden->created_at = '2026-02-15 15:00:00';
        $orden->save();
        $series = collect(app(TendenciasOperaciones::class)->series($admin, $this->filtro()))->keyBy('clave');
        $this->assertSame(1, $series['creadas']->valores['2026-02']);
        $this->assertSame(0, $series['creadas']->valores['2026-01']);
        $this->assertSame(1, $series['estado_actual']->desglose[$orden->estado->etiqueta()]['2026-02']);
    }

    public function test_filtros_y_permiso_financiero_no_exponen_datos_ajenos(): void
    {
        $admin = User::factory()->administrador()->create();
        $operador = User::factory()->rol('operador')->create();
        $this->actingAs($admin)->get(route('tendencias.index', ['grupo' => 'operaciones', 'area' => 999999]))
            ->assertSessionHasErrors('filtros');
        $this->actingAs($admin)->get(route('tendencias.index', ['grupo' => 'operaciones', 'desde' => '2026-12-31', 'hasta' => '2026-01-01']))
            ->assertSessionHasErrors('filtros');
        $this->actingAs($admin)->get(route('tendencias.index', ['grupo' => 'operaciones', 'desde' => '2000-01-01', 'hasta' => '2026-01-01']))
            ->assertSessionHasErrors('filtros');
        $this->actingAs($operador)->get(route('tendencias.index', ['grupo' => 'economico']))->assertForbidden();
        $this->actingAs($operador)->get(route('tendencias.index', ['grupo' => 'operaciones']))
            ->assertOk()->assertDontSee('Movimientos económicos');
    }

    public function test_semanas_en_cambio_de_ano_y_variacion_sin_base(): void
    {
        $periodo = new Periodo('semana', '2026-12-28', '2027-01-10');
        $this->assertSame(['2026-12-28', '2027-01-04'], array_column($periodo->intervalos, 'inicio'));
        $this->assertSame(['2026-S53', '2027-S01'], $periodo->clavesActuales());
        $this->assertSame('Sin base comparable', Variacion::de(2, 0)['texto']);
        $this->assertSame('Sin variación', Variacion::de(0, 0)['texto']);
        $this->assertSame('-25,0 %', Variacion::de(3, 4)['texto']);
    }

    public function test_solapamiento_usa_intervalos_semiabiertos_y_no_multiplica_reservas(): void
    {
        $admin = User::factory()->administrador()->create();
        $orden = Operacion::factory()->create();
        $recurso = Recurso::factory()->en($orden->area)->create();
        Reserva::factory()->para($recurso, $orden)->periodo('2026-01-31 12:00:00', '2026-02-01 07:00:00')->create();
        Reserva::factory()->para($recurso, $orden)->periodo('2026-02-01 07:00:00', '2026-03-01 06:00:00')->create();
        $serie = collect(app(TendenciasReservas::class)->series($admin, $this->filtro()))->keyBy('clave')['solapadas'];
        $this->assertSame(1, $serie->valores['2026-01']);
        $this->assertSame(2, $serie->valores['2026-02']);
        $this->assertSame(0, $serie->valores['2026-03']);
        $this->assertSame(3, $serie->total); // Una reserva puede contar en más de un mes.
    }

    public function test_movimientos_economicos_separan_compromiso_gasto_y_pago_en_moneda_exacta(): void
    {
        $this->prepararPresupuestos();
        $this->autorizado('1000');
        $compromiso = $this->compromisoActivo('800');
        $gasto = $this->gastoConfirmado('300', $compromiso->id);
        $this->pagoRegistrado($gasto, '100');
        $hoy = Operacion::hoy();
        $filtros = new FiltrosTendencia(new Periodo('mes', substr($hoy, 0, 7).'-01', $hoy));
        $series = collect(app(TendenciasEconomicas::class)->series($this->laura, $filtros))->keyBy('clave');
        $mes = substr($hoy, 0, 7);
        $this->assertSame('800.00', $series['compromisos']->importes['XTS'][$mes]);
        $this->assertSame('300.00', $series['gastos_confirmados']->importes['XTS'][$mes]);
        $this->assertSame('100.00', $series['pagos']->importes['XTS'][$mes]);
        $this->assertSame(1, $series['gastos_confirmados']->valores[$mes]);
        $this->assertSame(1, $series['pagos']->valores[$mes]);
        $this->actingAs($this->pedro)->get(route('tendencias.index', ['grupo' => 'economico']))->assertForbidden();
        $this->actingAs($this->pedro)->get(route('tendencias.index', ['grupo' => 'operaciones']))
            ->assertOk()->assertDontSee('XTS')->assertDontSee('800.00')->assertDontSee('300.00');
    }

    public function test_consulta_de_tendencias_no_escribe_y_su_numero_de_consultas_no_crece_por_orden(): void
    {
        $admin = User::factory()->administrador()->create();
        Operacion::factory()->count(24)->create();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($admin)->get(route('tendencias.index', ['grupo' => 'operaciones']))->assertOk();
        $consultas = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertLessThan(35, count($consultas));
        foreach ($consultas as $consulta) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace|alter|create|drop)\b/i', $consulta['query']);
        }
    }

    public function test_cuenta_inactiva_y_parametros_invalidos_se_rechazan_sin_consultar_otro_grupo(): void
    {
        $inactivo = User::factory()->administrador()->create(['activo' => false]);
        $this->actingAs($inactivo)->get(route('tendencias.index'))->assertRedirect();
        $admin = User::factory()->administrador()->create();
        foreach ([
            ['grupo' => 'inexistente'],
            ['grupo' => 'operaciones', 'granularidad' => 'dia'],
            ['grupo' => 'operaciones', 'desde' => '2026-02-30'],
        ] as $filtro) {
            $this->actingAs($admin)->get(route('tendencias.index', $filtro))->assertSessionHasErrors();
        }
        $this->actingAs($admin)->get(route('tendencias.index', ['grupo' => 'economico', 'proceso' => 999999]))->assertForbidden();
    }

    public function test_periodos_bisiestos_y_trimestres_tienen_limites_civiles_correctos(): void
    {
        $mes = new Periodo('mes', '2024-02-29', '2024-03-01');
        $this->assertSame('2024-02-29', $mes->intervalos[0]['fin']);
        $this->assertSame('2024-03-31', $mes->intervalos[1]['fin']);
        $trimestre = new Periodo('trimestre', '2026-11-27', '2027-01-01');
        $this->assertSame(['2026-T4', '2027-T1'], $trimestre->clavesActuales());
        $this->assertSame('2026-12-31', $trimestre->intervalos[0]['fin']);
    }
}
