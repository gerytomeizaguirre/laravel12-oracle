<?php

namespace Tests\Feature\Reportes;

use App\Actions\Mantenimiento\ProgramarMantenimiento;
use App\Enums\NivelAplicacion;
use App\Models\Activo;
use App\Models\Area;
use App\Models\CatalogoActividad;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\User;
use App\Queries\Calendario\CalendarioInstitucional;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\ResolverFiltrosReporte;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\TestCase;

/**
 * M11.3: reporte de mantenimiento. Ocurrencias registradas, órdenes correctivas y fechas previstas (las mismas del
 * calendario M11.2, calculadas con CalendarioPreventivo) se distinguen; ninguna prevista se presenta como trabajo.
 */
class ReporteMantenimientoTest extends TestCase
{
    use ContextoCatalogo, LecturaDocumentos, RefreshDatabase;

    private User $laura;

    private User $pedro;

    private User $admin;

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
        $this->admin = User::factory()->administrador()->create();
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
            'responsable_id' => $this->laura->id, 'periodicidad' => 'tiempo', 'tiempo_intervalo' => '1', 'tiempo_unidad' => 'meses',
            'fecha_inicio' => '2027-03-04', 'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta', 'plazo_dias' => '2',
        ];
        $this->actingAs($this->laura)->post(route('planes.store'), $datos)->assertSessionHasNoErrors();

        return PlanMantenimiento::query()->where('codigo', $datos['codigo'])->sole();
    }

    private function filas(User $actor, array $q): array
    {
        $reporte = app(CatalogoReportes::class)->obtener('mantenimiento');
        $filtros = app(ResolverFiltrosReporte::class)->resolver($reporte, $actor, $q);

        return ['filas' => $reporte->filas($actor, $filtros, 0, 1000), 'unidades' => $reporte->contar($actor, $filtros),
            'totales' => collect($reporte->totales($actor, $filtros))->pluck('valor', 'etiqueta')->all()];
    }

    public function test_distingue_registradas_correctivas_y_previstas_sin_duplicar_ni_escribir(): void
    {
        $plan = $this->plan();
        app(ProgramarMantenimiento::class)->ejecutar($this->hoy);
        $orden = Operacion::query()->sole();
        DB::table('ocurrencias_mantenimiento')->insert(['plan_mantenimiento_id' => $plan->id, 'fecha_programada' => '2027-04-04', 'clave_hito' => 'tiempo:2027-04-04', 'estado' => 'bloqueada',
            'origen' => 'programador', 'motivos' => json_encode(['ejecutor_id']), 'created_at' => now(), 'updated_at' => now()]);
        $correctiva = Operacion::factory()->create(['area_id' => $this->elec->area_id, 'supervisor_id' => $this->laura->id, 'proceso_id' => $this->elec->id,
            'activo_id' => $this->tablero->id, 'codigo' => 'OP-CORR-001']);
        (new OrdenCorrectiva)->forceFill(['operacion_id' => $correctiva->id, 'origen' => 'manual', 'falla_reportada' => 'Disparo del interruptor general.',
            'fecha_reporte' => CarbonImmutable::parse('2027-03-10 23:30', Operacion::ZONA)->utc(), 'reportado_por_id' => $this->laura->id])->save();
        $conteos = fn () => [OcurrenciaMantenimiento::query()->count(), Operacion::query()->count(), DB::table('intervenciones_mantenimiento')->count(), DB::table('notifications')->count()];
        $antes = $conteos();

        $q = ['desde' => '2027-03-01', 'hasta' => '2027-06-30'];
        $d = $this->filas($this->laura, $q);
        $origenes = array_column($d['filas'], 'origen');
        $this->assertSame(['Preventivo registrado', 'Preventivo registrado', 'Correctivo', 'Previsto (calculado)', 'Previsto (calculado)'], $origenes,
            'Secciones en orden fijo: registradas, correctivas y previstas.');
        [$generada, $bloqueada, $corr, $mayo, $junio] = $d['filas'];
        $this->assertSame(['2027-03-04', $orden->codigo, 'Ocurrencia: Orden generada', 'Sin intervención registrada', 'TAB-01 · Tablero principal'],
            [$generada['fecha'], $generada['orden'], $generada['estado'], $generada['resultado'], $generada['activo']]);
        $this->assertSame(['2027-04-04', 'Sin orden generada', null], [$bloqueada['fecha'], $bloqueada['orden'], $bloqueada['resultado']]);
        $this->assertSame(['2027-03-10', 'OP-CORR-001', 'Correctivo'], [$corr['fecha'], $corr['orden'], $corr['origen']], 'Fecha de reporte en hora local (sin desplazar al día siguiente en UTC).');
        $this->assertSame(['2027-05-04', '2027-06-04'], [$mayo['fecha'], $junio['fecha']]);
        $this->assertSame([null, null, 'Previsto: no generado'], [$mayo['orden'], $mayo['resultado'], $mayo['estado']]);

        // Las previstas son exactamente las del calendario M11.2 (misma regla compartida).
        $planes = PlanMantenimiento::query()->visiblePara($this->laura);
        $calendario = array_column(app(CalendarioInstitucional::class)->fechasPrevistas($planes, '2027-03-01', '2027-06-30'), 'dia');
        $this->assertSame($calendario, array_column(array_slice($d['filas'], 3), 'fecha'));
        $this->assertSame([5, 2, 1, 1, 1, 2], [$d['unidades'], $d['totales']['Ocurrencias preventivas registradas'], $d['totales']['Preventivo · Orden generada'],
            $d['totales']['Órdenes correctivas'], $d['totales']['Correctivas no terminales'], $d['totales']['Fechas previstas calculadas (no generadas)']]);

        // Filtro por tipo y paginación entre secciones con el mismo resultado.
        $this->assertSame(['Previsto (calculado)', 'Previsto (calculado)'], array_column($this->filas($this->laura, $q + ['tipo' => 'previsto'])['filas'], 'origen'));
        $reporte = app(CatalogoReportes::class)->obtener('mantenimiento');
        $filtros = app(ResolverFiltrosReporte::class)->resolver($reporte, $this->laura, $q);
        $porPartes = [...$reporte->filas($this->laura, $filtros, 0, 2), ...$reporte->filas($this->laura, $filtros, 2, 2), ...$reporte->filas($this->laura, $filtros, 4, 2)];
        $this->assertSame($d['filas'], $porPartes);

        // XLSX y PDF con las mismas filas; las previstas, marcadas.
        $xlsx = $this->leerXlsx($this->actingAs($this->laura)->get(route('reportes.exportar', ['reporte' => 'mantenimiento', 'formato' => 'xlsx'] + $q))->assertOk()->getContent());
        $this->assertSame($origenes, array_column($this->datosXlsx($xlsx), 0));
        $this->assertSame('2027-03-10', $this->datosXlsx($xlsx)[2][3]->format('Y-m-d'));
        $pdf = $this->textoPdf($this->actingAs($this->laura)->get(route('reportes.exportar', ['reporte' => 'mantenimiento', 'formato' => 'pdf'] + $q))->assertOk()->getContent());
        $this->assertStringContainsString('Previsto: no generado', $pdf);
        $this->assertStringContainsString('no son órdenes generadas ni trabajo realizado', $pdf);
        $this->assertSame($antes, $conteos(), 'Generar el reporte no crea ocurrencias, órdenes, intervenciones ni avisos.');

        // Fuera de alcance: nada; operador: solo las órdenes vinculadas a su trabajo (aquí, la generada con su actividad).
        $ajeno = User::factory()->rol('supervisor')->create();
        $this->assertSame(0, $this->filas($ajeno, $q)['unidades']);
        $this->actingAs($ajeno)->get(route('reportes.index', ['reporte' => 'mantenimiento'] + $q))->assertOk()->assertDontSee('PM-TAB-01')->assertDontSee('OP-CORR-001');
        $operador = $this->filas($this->pedro, $q);
        $this->assertNotContains('OP-CORR-001', array_column($operador['filas'], 'orden'));
    }
}
