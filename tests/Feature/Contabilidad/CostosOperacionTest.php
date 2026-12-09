<?php

namespace Tests\Feature\Contabilidad;

use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\SolicitudMaterial;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\FiltrosCosto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Plan v4, bloque 3: cálculo único del costo de operación, alcance por rol y agrupación por período. */
class CostosOperacionTest extends TestCase
{
    use EscenarioCostos, RefreshDatabase;

    private Mantenimiento $mant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenarioCostos();
    }

    /** Juan 3.5 h × Q 120 + Ana 2 h × Q 90 + Climatización Q 2,500 + 15 m de cable × Q 20 = Q 3,400. */
    private function casoBase(): void
    {
        $this->mant = $this->mantenimientoDe($this->activo, $this->supervisor);
        $tarea = function (array $datos): TareaTrabajo {
            $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), $datos + ['mantenimiento_id' => $this->mant->id,
                'fecha_prevista' => now()->toDateString()])->assertSessionHasNoErrors();

            return TareaTrabajo::query()->latest('id')->firstOrFail();
        };
        $deJuan = $tarea(['descripcion' => 'Limpiar serpentín', 'responsable_id' => $this->juan->id]);
        $deAna = $tarea(['descripcion' => 'Revisar drenaje', 'responsable_id' => $this->ana->id]);
        $tarea(['descripcion' => 'Carga de gas', 'ejecutor' => 'contratista', 'contratista_id' => $this->contratista()->id, 'costo_contratacion' => '2500']);

        $this->actingAs($this->juan)->patch(route('tareas-trabajo.avance', $deJuan), ['estado' => 'en_progreso', 'horas' => '3.5'])->assertSessionHasNoErrors();
        $this->actingAs($this->ana)->patch(route('tareas-trabajo.avance', $deAna), ['estado' => 'en_progreso', 'horas' => '2'])->assertSessionHasNoErrors();

        $this->actingAs($this->supervisor)->post(route('materiales.store'), ['codigo' => 'CAB-1', 'nombre' => 'Cable', 'unidad' => 'metros',
            'infraestructura_id' => $this->infra->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $cable = Material::query()->latest('id')->firstOrFail();
        $this->post(route('materiales.entrada', $cable), ['cantidad' => '100', 'costo_unitario' => '20', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->actingAs($this->juan)->post(route('solicitudes-material.store', $deJuan), ['lineas' => [['material_id' => $cable->id, 'cantidad' => '20']],
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $solicitud = SolicitudMaterial::query()->latest('id')->firstOrFail();
        $linea = $solicitud->lineas()->firstOrFail();
        $this->actingAs($this->supervisor)->patch(route('solicitudes-material.decidir', $solicitud), ['autorizadas' => [$linea->id => '20']])->assertSessionHasNoErrors();
        $this->post(route('solicitudes-material.entregar', $solicitud))->assertSessionHasNoErrors();
        // Se usaron 15 m: los 5 restantes vuelven al inventario (devolución que resta del costo).
        $this->actingAs($this->juan)->post(route('solicitudes-material.uso', $solicitud), ['consumidas' => [$linea->id => '15']])->assertSessionHasNoErrors();
    }

    public function test_costo_exacto_del_mantenimiento_y_su_ficha(): void
    {
        $this->casoBase();
        $lineas = app(CostosOperacion::class)->deMantenimiento($this->supervisor, $this->mant);
        $r = CostosOperacion::resumen($lineas);
        $this->assertSame([60000, 250000, 30000, 0, 340000, 5.5], [$r['mano_obra'], $r['contratacion'], $r['materiales'], $r['otros'], $r['operativo'], $r['horas']]);

        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $this->mant))->assertOk()
            ->assertSee('Costo de este mantenimiento')->assertSee('Total Q 3,400.00')->assertSee('Ejecución: Mixta')
            ->assertSee('Juan Pérez (Q 120.00/h)')->assertSee('Q 420.00')->assertSee('Ana López (Q 90.00/h)')->assertSee('Q 180.00')
            ->assertSee('Climatización S.A.')->assertSee('Q 2,500.00')->assertSee('Q 300.00');
        $this->actingAs($this->admin)->get(route('mantenimientos.show', $this->mant))->assertOk()->assertSee('Total Q 3,400.00');
    }

    public function test_el_operador_y_otra_infraestructura_no_ven_costos(): void
    {
        $this->casoBase();
        $costos = app(CostosOperacion::class);
        $this->assertCount(0, $costos->deMantenimiento($this->juan, $this->mant));
        $this->assertCount(0, $costos->deMantenimiento($this->supervisorAjeno, $this->mant));
        $this->assertGreaterThan(0, $costos->deMantenimiento($this->admin, $this->mant)->count());

        $this->actingAs($this->juan)->get(route('mantenimientos.show', $this->mant))->assertOk()
            ->assertDontSee('Costo de este mantenimiento')->assertDontSee('data-total-costo', false)->assertDontSee('3,400.00');
        $tarea = TareaTrabajo::query()->where('responsable_id', $this->juan->id)->firstOrFail();
        $this->actingAs($this->juan)->get(route('tareas-trabajo.show', $tarea))->assertOk()->assertDontSee('Costo de esta tarea');
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.show', $tarea))->assertOk()
            ->assertSee('Costo de esta tarea')->assertSee('Q 420.00');
    }

    public function test_agrupacion_por_dia_semana_mes_y_filtros(): void
    {
        $this->casoBase();
        // Una segunda jornada de Juan, el 10 de marzo, en otra semana.
        $this->travelTo(now()->addDays(8));
        $tarea = TareaTrabajo::query()->where('responsable_id', $this->juan->id)->firstOrFail();
        $this->actingAs($this->juan)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'en_progreso', 'horas' => '1'])->assertSessionHasNoErrors();

        $costos = app(CostosOperacion::class);
        $marzo = new FiltrosCosto('2026-03-01', '2026-03-31');
        $lineas = $costos->lineas($this->admin, $marzo);
        $this->assertSame(352000, CostosOperacion::resumen($lineas)['operativo']);

        $dias = collect(CostosOperacion::porPeriodo($lineas, 'dia', '2026-03-01', '2026-03-31'))->keyBy('clave');
        $this->assertCount(31, $dias);
        $this->assertSame([340000, 12000], [$dias['2026-03-02']['operativo'], $dias['2026-03-10']['operativo']]);
        $semanas = collect(CostosOperacion::porPeriodo($lineas, 'semana', '2026-03-01', '2026-03-31'))->keyBy('clave');
        $this->assertSame(340000, $semanas['2026-W10']['operativo']);
        $this->assertSame(12000, $semanas['2026-W11']['operativo']);
        $meses = CostosOperacion::porPeriodo($lineas, 'mes', '2026-01-01', '2026-03-31');
        $this->assertSame([0, 0, 352000], array_column($meses, 'operativo'));

        // Filtros: por persona, por empresa, por ejecución y por activo.
        $this->assertSame(54000, CostosOperacion::resumen($costos->lineas($this->admin, $marzo->con(['personaId' => $this->juan->id])))['operativo']);
        $this->assertSame(250000, CostosOperacion::resumen($costos->lineas($this->admin, $marzo->con(['ejecucion' => 'externa'])))['operativo']);
        $this->assertSame(0, CostosOperacion::resumen($costos->lineas($this->admin, $marzo->con(['activoId' => $this->activoAjeno->id])))['operativo']);
        $this->assertSame(0, CostosOperacion::resumen($costos->lineas($this->admin, new FiltrosCosto('2026-04-01', '2026-04-30')))['operativo']);
    }

    public function test_tarifa_faltante_se_marca_y_las_compras_no_suman_al_costo_operativo(): void
    {
        $m = $this->mantenimientoDe($this->activo, $this->supervisor);
        $sinTarifa = $this->crearOperador($this->infra, ['name' => 'Sin Tarifa']);
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['mantenimiento_id' => $m->id, 'descripcion' => 'Apoyo',
            'responsable_id' => $sinTarifa->id, 'fecha_prevista' => now()->toDateString()])->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->latest('id')->firstOrFail();
        $this->actingAs($sinTarifa)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'en_progreso', 'horas' => '2'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()
            ->assertSee('Sin tarifa por hora: el Administrador debe fijarla en Usuarios.')->assertSee('Total Q 0.00');

        $lineas = collect([
            ['concepto' => 'mano_obra', 'centavos' => 1000, 'horas' => 1.0],
            ['concepto' => 'compras', 'centavos' => 99999, 'horas' => null],
        ]);
        $r = CostosOperacion::resumen($lineas);
        $this->assertSame([1000, 99999], [$r['operativo'], $r['compras']]);
        $this->assertTrue(User::query()->whereKey($sinTarifa->id)->value('tarifa_hora') === null);
    }

    public function test_panel_por_periodo_en_la_infraestructura_con_desglose_por_activo(): void
    {
        $this->casoBase();
        $this->actingAs($this->supervisor)->get(route('infraestructuras.show', [$this->infra, 'agrupacion' => 'mes', 'desde' => '2026-01-01', 'hasta' => '2026-03-31']))
            ->assertOk()->assertSee('Costos de la infraestructura')->assertSee('data-periodo="2026-03"', false)->assertSee('Mar 2026')
            ->assertSee('Por activo')->assertSee('AA-01 · Aire acondicionado 01')->assertSee('Q 3,400.00');
        $this->actingAs($this->admin)->get(route('infraestructuras.show', [$this->infra, 'agrupacion' => 'dia']))->assertOk()
            ->assertSee('data-periodo="2026-03-02"', false);
        // Valores manipulados: agrupación desconocida y fechas inválidas vuelven a los valores por defecto.
        $this->actingAs($this->supervisor)->get(route('infraestructuras.show', [$this->infra, 'agrupacion' => 'anio', 'desde' => '2026-02-31']))->assertOk()
            ->assertSee('data-periodo="2026-W10"', false);
        $this->actingAs($this->juan)->get(route('infraestructuras.show', $this->infra))->assertOk()->assertDontSee('data-costos-periodo', false);
    }
}
