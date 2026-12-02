<?php

namespace Tests\Feature\Planificacion;

use App\Enums\EstadoActividad;
use App\Models\Actividad;
use App\Models\EntregableProyecto;
use App\Models\HitoProyecto;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\User;
use App\Support\Planificacion\EscalaGantt;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Fase 5 (mejora 4): Gantt de solo lectura sobre la planificación de M5 y M8. El alcance es el de los listados y
 * fichas (visiblePara y Policies); no se escribe nada ni se crean cronogramas propios. Fecha fija: 2026-12-10.
 */
class GanttTest extends TestCase
{
    use ContextoActividades, ContextoActivos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2026, 12, 10, 9, 0, 0, Operacion::ZONA));
        $this->prepararContexto();
    }

    /** Fase 1 (I): el Gantt existente es la segunda vista del calendario, con enlace de ida y vuelta. */
    public function test_fase1_gantt_integrado_como_segunda_vista_del_calendario(): void
    {
        $this->actingAs($this->laura)->get(route('calendario'))->assertOk()
            ->assertSee('data-vista-gantt', false)->assertSee(route('gantt.cartera'), false);
        $this->actingAs($this->laura)->get(route('gantt.cartera'))->assertOk()
            ->assertSee('data-volver-calendario', false)->assertSee(route('calendario'), false);
    }

    public function test_supervisor_ve_en_la_cartera_las_ordenes_de_su_alcance_que_se_cruzan_con_el_rango(): void
    {
        Operacion::factory()->en($this->area, $this->laura)->create(['codigo' => 'OP-T-FUERA', 'fecha_inicio' => '2027-06-01', 'fecha_limite' => '2027-06-30']);
        $ajena = Operacion::factory()->en($this->otraArea, $this->otroSupervisor)->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-20']);

        $respuesta = $this->actingAs($this->laura)->get(route('gantt.cartera', ['desde' => '2026-12-01', 'hasta' => '2027-01-31']))
            ->assertOk()->assertSee('data-gantt-orden="'.$this->operacion->codigo.'"', false)
            ->assertDontSee('OP-T-FUERA')->assertDontSee($ajena->codigo);
        $respuesta->assertViewHas('ordenes', fn ($p) => $p->total() === 1);

        $this->actingAs($this->otroSupervisor)->get(route('gantt.cartera', ['desde' => '2026-12-01', 'hasta' => '2027-01-31']))
            ->assertOk()->assertSee($ajena->codigo)->assertDontSee($this->operacion->codigo);
    }

    public function test_el_avance_de_la_cartera_coincide_con_la_regla_de_la_orden(): void
    {
        $this->actividad(EstadoActividad::EnEjecucion, ['avance_manual' => 50]);
        $this->actividad(EstadoActividad::Pendiente, ['avance_manual' => 25]);
        $this->actividad(EstadoActividad::Cancelada, ['avance_manual' => 100]);

        $this->actingAs($this->laura)->get(route('gantt.cartera', ['desde' => '2026-12-01', 'hasta' => '2026-12-31']))
            ->assertOk()->assertViewHas('avances', fn (array $a) => $a[$this->operacion->id] === $this->operacion->avance()
                && $a[$this->operacion->id] === 37);
    }

    public function test_operador_solo_ve_sus_ordenes_y_en_la_orden_solo_sus_actividades(): void
    {
        $propia = $this->actividad(EstadoActividad::EnEjecucion);
        $otroOperador = User::factory()->create(['area_id' => $this->area->id]);
        $ajena = Actividad::factory()->en($this->operacion, $otroOperador)->create(['nombre' => 'Actividad de otra persona']);
        $sinActividades = Operacion::factory()->en($this->area, $this->laura)->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-20']);

        $this->actingAs($this->pedro)->get(route('gantt.cartera', ['desde' => '2026-12-01', 'hasta' => '2026-12-31']))
            ->assertOk()->assertSee($this->operacion->codigo)->assertDontSee($sinActividades->codigo);
        $this->actingAs($this->pedro)->get(route('gantt.orden', $this->operacion))
            ->assertOk()->assertSee('data-gantt-actividad="'.$propia->codigo.'"', false)->assertDontSee($ajena->codigo);
        $this->actingAs($this->pedro)->get(route('gantt.orden', $sinActividades))->assertForbidden();
    }

    public function test_orden_ajena_responde_prohibido_por_url_directa(): void
    {
        $this->actingAs($this->otroSupervisor)->get(route('gantt.orden', $this->operacion))->assertForbidden();
        $this->actingAs($this->otroOperador)->get(route('gantt.orden', $this->operacion))->assertForbidden();
        $this->get(route('gantt.orden', $this->operacion))->assertForbidden();
    }

    public function test_sin_sesion_redirige_al_inicio_de_sesion(): void
    {
        auth()->logout();
        $this->get(route('gantt.cartera'))->assertRedirect(route('login'));
    }

    public function test_supervisor_ve_el_gantt_de_su_orden_con_actividades_y_estado_atrasado(): void
    {
        $atrasada = $this->actividad(EstadoActividad::EnEjecucion, ['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-05']);
        $completa = $this->actividad(EstadoActividad::Completada, ['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-04']);

        $this->actingAs($this->laura)->get(route('gantt.orden', $this->operacion))->assertOk()
            ->assertSee('data-gantt-actividad="'.$atrasada->codigo.'"', false)
            ->assertSee('data-gantt-actividad="'.$completa->codigo.'"', false)
            ->assertSee('En ejecución · atrasada')->assertSee('Pedro Ruiz')
            ->assertSee('No se dibujan dependencias');
    }

    public function test_filtros_invalidos_y_proceso_ajeno_se_rechazan(): void
    {
        $this->actingAs($this->laura)->get(route('gantt.cartera', ['desde' => '2026-12-31', 'hasta' => '2026-12-01']))
            ->assertSessionHasErrors('hasta');
        $this->actingAs($this->laura)->get(route('gantt.cartera', ['desde' => '2026-01-01', 'hasta' => '2027-06-30']))
            ->assertSessionHasErrors('hasta');
        $this->actingAs($this->laura)->get(route('gantt.cartera', ['desde' => '31/12/2026']))->assertSessionHasErrors('desde');
        $proceso = $this->proceso(['codigo' => 'AJENO', 'nombre' => 'Proceso ajeno', 'area_id' => $this->otraArea->id]);
        $this->actingAs($this->laura)->get(route('gantt.cartera', ['proceso' => $proceso->id]))->assertSessionHasErrors('proceso');
    }

    public function test_filtro_por_proceso_asignado_limita_la_cartera(): void
    {
        $proceso = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Eléctrico', 'area_id' => $this->area->id]);
        $proceso->usuarios()->attach($this->laura, ['activo' => true]);
        $conProceso = Operacion::factory()->en($this->area, $this->laura)->create(['proceso_id' => $proceso->id,
            'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-20']);

        $this->actingAs($this->laura)->get(route('gantt.cartera', ['desde' => '2026-12-01', 'hasta' => '2026-12-31', 'proceso' => $proceso->id]))
            ->assertOk()->assertSee($conProceso->codigo)->assertDontSee('data-gantt-orden="'.$this->operacion->codigo.'"', false);
    }

    public function test_consultar_el_gantt_no_escribe_datos_y_solo_admite_lectura(): void
    {
        $this->actividad();
        $antes = $this->huellaDatos();

        $this->actingAs($this->laura)->get(route('gantt.cartera'))->assertOk();
        $this->actingAs($this->laura)->get(route('gantt.orden', $this->operacion))->assertOk();
        $this->actingAs($this->laura)->post('/operaciones/'.$this->operacion->id.'/gantt')->assertStatus(405);

        $this->assertSame($antes, $this->huellaDatos());
    }

    public function test_cartera_vacia_muestra_estado_vacio(): void
    {
        $this->actingAs($this->laura)->get(route('gantt.cartera', ['desde' => '2030-01-01', 'hasta' => '2030-01-31']))
            ->assertOk()->assertSee('data-gantt-vacio', false);
    }

    public function test_gantt_del_proyecto_muestra_hitos_entregables_y_cumplimiento_de_m8(): void
    {
        [$proyecto, $hito, $entregable] = $this->proyectoConCronograma();

        $this->actingAs($this->laura)->get(route('gantt.proyecto', $proyecto))->assertOk()
            ->assertSee('data-gantt-hito="'.$hito->codigo.'"', false)
            ->assertSee('data-gantt-entregable="'.$entregable->codigo.'"', false)
            ->assertSee('Comprometido 15/12/2026')->assertSee('0 conformes de 1');

        $this->actingAs($this->otroSupervisor)->get(route('gantt.proyecto', $proyecto))->assertForbidden();
    }

    public function test_escala_recorta_barras_y_marca_fechas_fuera_de_rango(): void
    {
        $escala = new EscalaGantt(CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-10'));
        $this->assertSame(10, $escala->dias);
        $this->assertNull($escala->barra(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30')));
        $barra = $escala->barra(CarbonImmutable::parse('2026-11-25'), CarbonImmutable::parse('2026-12-05'));
        $this->assertSame(0.0, $barra['izquierda']);
        $this->assertSame(50.0, $barra['ancho']);
        $this->assertTrue($barra['recortada_inicio']);
        $this->assertFalse($barra['recortada_fin']);
        $this->assertNull($escala->marca(CarbonImmutable::parse('2026-12-11')));
        $this->assertSame(95.0, $escala->marca(CarbonImmutable::parse('2026-12-10')));
    }

    /**
     * Fase 6, integración de B-01 (D-02): el Auditor ve en el Gantt solo órdenes y proyectos de procesos con asignación
     * vigente; nunca órdenes sin proceso. La inactivación del proceso conserva el acceso; la revocación lo retira.
     */
    public function test_b01_auditor_ve_el_gantt_solo_de_procesos_asignados(): void
    {
        [$proyecto] = $this->proyectoConCronograma();
        $ordenProyecto = $proyecto->operacion;
        $proceso = $ordenProyecto->proceso;
        $cartera = route('gantt.cartera', ['desde' => '2026-12-01', 'hasta' => '2027-01-31']);

        // Sin asignación: cartera vacía para él y rutas directas denegadas, también la orden sin proceso.
        $this->actingAs($this->auditor)->get($cartera)->assertOk()
            ->assertDontSee('data-gantt-orden="'.$ordenProyecto->codigo.'"', false)
            ->assertDontSee('data-gantt-orden="'.$this->operacion->codigo.'"', false);
        $this->actingAs($this->auditor)->get(route('gantt.orden', $ordenProyecto))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('gantt.orden', $this->operacion))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('gantt.proyecto', $proyecto))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('gantt.cartera', ['desde' => '2026-12-01', 'hasta' => '2027-01-31', 'proceso' => $proceso->id]))
            ->assertDontSee('data-gantt-orden="'.$ordenProyecto->codigo.'"', false);

        // Con asignación vigente: consulta la orden y el proyecto del proceso; la orden sin proceso sigue fuera.
        $proceso->usuarios()->attach($this->auditor, ['activo' => true]);
        $this->actingAs($this->auditor)->get($cartera)->assertOk()
            ->assertSee('data-gantt-orden="'.$ordenProyecto->codigo.'"', false)
            ->assertDontSee('data-gantt-orden="'.$this->operacion->codigo.'"', false);
        $this->actingAs($this->auditor)->get(route('gantt.orden', $ordenProyecto))->assertOk();
        $this->actingAs($this->auditor)->get(route('gantt.proyecto', $proyecto))->assertOk()->assertSee('Ingeniería de detalle');
        $this->actingAs($this->auditor)->get(route('gantt.orden', $this->operacion))->assertForbidden();

        // Proceso inactivo con asignación activa: se conserva; revocación: se retira de inmediato.
        $proceso->forceFill(['activo' => false])->save();
        $this->actingAs($this->auditor)->get(route('gantt.proyecto', $proyecto))->assertOk();
        DB::table('proceso_usuario')->where('proceso_id', $proceso->id)->where('user_id', $this->auditor->id)->update(['activo' => false]);
        $this->actingAs($this->auditor)->get(route('gantt.proyecto', $proyecto))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('gantt.orden', $ordenProyecto))->assertForbidden();
        $this->actingAs($this->auditor)->get($cartera)->assertDontSee('data-gantt-orden="'.$ordenProyecto->codigo.'"', false);
    }

    /** @return array{0: Proyecto, 1: HitoProyecto, 2: EntregableProyecto} */
    private function proyectoConCronograma(): array
    {
        $proceso = $this->proceso(['codigo' => 'PRY', 'nombre' => 'Proyectos', 'area_id' => $this->area->id]);
        $proceso->usuarios()->attach($this->laura, ['activo' => true]);
        $this->actingAs($this->laura)->post(route('proyectos.store'), [
            'nombre' => 'Modernización del tablero', 'objetivo' => 'Sustituir protecciones obsoletas.',
            'alcance' => 'Ingeniería y pruebas.', 'modalidad' => 'interna', 'proceso_id' => $proceso->id, 'subarea_id' => '',
            'activo_id' => '', 'supervisor_id' => $this->laura->id, 'coordinador_id' => '', 'prioridad' => 'media',
            'fecha_inicio' => '2026-12-11', 'fecha_limite' => '2027-01-31', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $proyecto = Proyecto::query()->latest('id')->firstOrFail();
        $this->actingAs($this->laura)->post(route('proyectos.hitos.store', $proyecto), [
            'nombre' => 'Ingeniería de detalle', 'resultado_esperado' => 'Planos aprobables.', 'descripcion' => '',
            'fecha_inicio' => '2026-12-11', 'fecha_fin' => '2026-12-31', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $hito = HitoProyecto::query()->latest('id')->firstOrFail();
        $this->actingAs($this->laura)->post(route('proyectos.entregables.store', [$proyecto, $hito]), [
            'nombre' => 'Planos eléctricos', 'descripcion' => 'Planos unifilares firmados.',
            'criterio_aceptacion' => 'Revisados sin observaciones abiertas.', 'fecha_comprometida' => '2026-12-15',
            'tipo_ejecucion' => 'interna', 'actividad_id' => '', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        return [$proyecto, $hito, EntregableProyecto::query()->latest('id')->firstOrFail()];
    }

    /** @return array<string, string> */
    private function huellaDatos(): array
    {
        return collect(['operaciones', 'actividades', 'eventos_auditoria', 'operacion_reprogramaciones', 'actividad_reprogramaciones'])
            ->mapWithKeys(fn (string $t) => [$t => DB::table($t)->count().':'.DB::table($t)->max('id')])->all();
    }
}
