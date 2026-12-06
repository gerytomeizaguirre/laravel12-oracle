<?php

namespace Tests\Feature\Mantenimiento;

use App\Models\Activo;
use App\Models\Area;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\PoliticaSla;
use App\Models\User;
use App\Queries\Mantenimientos\SlaMantenimiento;
use App\Queries\Tickets\SlaTicket;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Tickets\AvisosSla;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Plazos de atención (SLA) en mantenimientos correctivos (docs/SLA_MANTENIMIENTOS.md): políticas por ámbito,
 * prioridad del correctivo, inicio y finalización frente a los plazos, avisos, lista, ficha e informe.
 */
class SlaMantenimientosTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $ajeno;

    private Activo $equipo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2027, 5, 3, 8, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $otra = Area::factory()->create();
        $proceso = $this->proceso(['codigo' => 'ELEC', 'area_id' => $area->id]);
        $hidro = $this->proceso(['codigo' => 'HIDRO', 'area_id' => $otra->id]);
        $this->equipo = $this->activo($proceso, $this->tipo([$proceso]), ['codigo' => 'TAB-01', 'nombre' => 'Tablero']);
        $this->supervisor = $this->lectorCon('supervisor', $proceso);
        $this->supervisor->forceFill(['area_id' => $area->id])->save();
        $area->supervisores()->attach($this->supervisor->id);
        $this->operador = $this->lectorCon('operador', $proceso);
        $this->operador->forceFill(['area_id' => $area->id])->save();
        $this->ajeno = $this->lectorCon('supervisor', $hidro);
        $otra->supervisores()->attach($this->ajeno->id);
    }

    private function politica(string $ambito, string $prioridad, int $respuesta, int $resolucion, ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->admin)->post(route('politicas-sla.store'), ['ambito' => $ambito, 'prioridad' => $prioridad,
            'horas_respuesta' => (string) $respuesta, 'horas_resolucion' => (string) $resolucion, 'motivo' => 'Plazos provisionales de prueba.',
            'token_envio' => (string) Str::uuid()]);
    }

    private function correctivo(?string $prioridad, string $tipo = 'correctivo'): Mantenimiento
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $this->equipo->id, 'tipo' => $tipo, 'nombre' => 'Reparar breaker',
            'periodicidad' => 'mensual', 'fecha_programada' => '2027-05-03', 'responsable_id' => $this->operador->id, 'prioridad' => $prioridad])->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
    }

    public function test_politicas_por_ambito_y_cumplimiento_del_correctivo(): void
    {
        $this->politica('mantenimiento', 'alta', 2, 8, $this->supervisor)->assertForbidden();
        $this->politica('otro', 'alta', 2, 8)->assertSessionHasErrors('ambito');
        $this->politica('mantenimiento', 'alta', 2, 8)->assertSessionHasNoErrors();
        $this->politica('ticket', 'alta', 10, 40)->assertSessionHasNoErrors();
        $this->assertSame(1, SlaMantenimiento::politicas()->count());
        $this->assertSame(1, SlaTicket::politicas()->count());
        $this->actingAs($this->supervisor)->get(route('politicas-sla.index'))->assertOk()->assertSee('Mantenimientos correctivos')->assertSee('data-politica-mantenimiento-alta', false);
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'sla.politica_registrada', 'valores' => json_encode(['ambito' => ['antes' => null, 'despues' => 'mantenimiento'],
            'prioridad' => ['antes' => null, 'despues' => 'alta'], 'horas_respuesta' => ['antes' => null, 'despues' => 2], 'horas_resolucion' => ['antes' => null, 'despues' => 8]])]);

        $m = $this->correctivo('alta');
        $this->assertSame('alta', $m->prioridad->value);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()->assertSee('data-sla-mantenimiento="en_plazo"', false);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.index'))->assertOk()->assertSee('data-sla-fila="en_plazo"', false);

        // Al 75 % del plazo de inicio: en riesgo y aviso (una vez) al responsable y al Supervisor.
        $this->travel(95)->minutes();
        $this->assertSame('en_riesgo', app(SlaMantenimiento::class)->evaluar($m->fresh())['respuesta']['estado']->value);
        $this->assertSame(1, app(AvisosSla::class)->sincronizar($this->operador->fresh()));
        $this->assertSame(0, app(AvisosSla::class)->sincronizar($this->operador->fresh()));
        $this->assertSame(1, app(AvisosSla::class)->sincronizar($this->supervisor->fresh()));
        $this->assertSame(0, app(AvisosSla::class)->sincronizar($this->ajeno->fresh()));
        $this->assertSame('sla.mantenimiento_riesgo', $this->operador->notifications()->first()->data['tipo']);

        // Inicio a tiempo; la finalización llega tarde.
        $this->actingAs($this->operador)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->travel(7)->hours();
        $this->actingAs($this->operador)->patch(route('mantenimientos.estado', $m), ['estado' => 'finalizado', 'comentario' => 'Breaker reemplazado.'])->assertSessionHasNoErrors();
        $e = app(SlaMantenimiento::class)->evaluar($m->fresh());
        $this->assertSame('cumplido', $e['respuesta']['estado']->value);
        $this->assertSame('incumplido', $e['resolucion']['estado']->value);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertSee('data-sla-mantenimiento="incumplido"', false);

        $reporte = app(CatalogoReportes::class)->obtener('slamantenimientos');
        $filtros = new FiltrosReporte('registro', '2027-05-01', '2027-05-31');
        $this->assertCount(1, $reporte->filas($this->supervisor, $filtros, 0, 10));
        $totales = collect($reporte->totales($this->supervisor, $filtros))->pluck('valor', 'etiqueta');
        $this->assertSame('100.00', $totales['Inicio cumplido']);
        $this->assertSame('0.00', $totales['Finalización cumplida']);
        $this->assertSame([], $reporte->filas($this->ajeno, $filtros, 0, 10));

        // Por la página real: abrir y exportar (la clave debe cumplir el formato de la ruta y de la validación).
        $consulta = ['fecha' => 'registro', 'desde' => '2027-05-01', 'hasta' => '2027-05-31'];
        $this->actingAs($this->supervisor)->get(route('reportes.index', ['reporte' => 'slamantenimientos'] + $consulta))->assertOk()
            ->assertSee('Cumplimiento de plazos de mantenimientos')->assertSee($m->codigo);
        $pdf = $this->actingAs($this->supervisor)->get(route('reportes.exportar', ['reporte' => 'slamantenimientos', 'formato' => 'pdf'] + $consulta))->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        $this->actingAs($this->supervisor)->get(route('reportes.exportar', ['reporte' => 'slamantenimientos', 'formato' => 'xlsx'] + $consulta))->assertOk();
        // Todo reporte disponible para la cuenta aparece en el catálogo de la página.
        $catalogo = $this->actingAs($this->supervisor)->get(route('reportes.index'))->assertOk();
        foreach (array_keys(app(CatalogoReportes::class)->disponiblesPara($this->supervisor)) as $clave) {
            $catalogo->assertSee('data-reporte="'.$clave.'"', false);
        }
        foreach (array_keys((new \ReflectionClassConstant(CatalogoReportes::class, 'REPORTES'))->getValue()) as $clave) {
            $this->assertMatchesRegularExpression('/^[a-z]{1,40}$/', $clave, "La clave {$clave} no cumple el formato de la ruta de informes.");
        }
    }

    public function test_el_reporte_de_mantenimiento_incluye_los_mantenimientos_registrados(): void
    {
        // Antes el reporte solo leía planes y órdenes correctivas: un mantenimiento MNT del módulo no aparecía.
        $correctivo = $this->correctivo('alta');
        $preventivo = $this->correctivo(null, 'preventivo');
        $reporte = app(CatalogoReportes::class)->obtener('mantenimiento');
        $filtros = new FiltrosReporte('programada', '2027-05-01', '2027-05-31');

        $filas = collect($reporte->filas($this->supervisor, $filtros, 0, 50))->keyBy(fn ($f) => Str::before((string) $f['referencia'], ' · '));
        $this->assertSame('Mantenimiento correctivo', $filas[$correctivo->codigo]['origen']);
        $this->assertSame('Mantenimiento preventivo', $filas[$preventivo->codigo]['origen']);
        $this->assertSame($this->operador->name, $filas[$correctivo->codigo]['responsable']);
        $this->assertSame('Sin tareas', $filas[$correctivo->codigo]['tareas']);
        $this->assertSame('2027-05-03', $filas[$correctivo->codigo]['fecha']);
        $totales = collect($reporte->totales($this->supervisor, $filtros))->pluck('valor', 'etiqueta');
        $this->assertSame(2, (int) $totales['Mantenimientos registrados']);
        $this->assertSame(1, (int) $totales['Mantenimiento · Correctivo']);
        // Filtro por tipo y alcance: el supervisor de otra área no los ve.
        $this->assertCount(2, $reporte->filas($this->supervisor, new FiltrosReporte('programada', '2027-05-01', '2027-05-31', tipo: 'registrado'), 0, 50));
        $this->assertSame([], $reporte->filas($this->ajeno, $filtros, 0, 50));

        $consulta = ['fecha' => 'programada', 'desde' => '2027-05-01', 'hasta' => '2027-05-31'];
        $this->actingAs($this->supervisor)->get(route('reportes.index', ['reporte' => 'mantenimiento'] + $consulta))->assertOk()->assertSee($correctivo->codigo);
        $xlsx = $this->actingAs($this->supervisor)->get(route('reportes.exportar', ['reporte' => 'mantenimiento', 'formato' => 'xlsx'] + $consulta))->assertOk();
        $this->assertStringStartsWith('PK', (string) $xlsx->getContent());
    }

    public function test_prioridad_solo_en_correctivos_y_version_vigente_al_fijarla(): void
    {
        $this->politica('mantenimiento', 'media', 4, 24)->assertSessionHasNoErrors();
        $preventivo = $this->correctivo('alta', 'preventivo');
        $this->assertNull($preventivo->prioridad);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $preventivo))->assertOk()->assertDontSee('data-sla-mantenimiento', false);

        $sin = $this->correctivo(null);
        $this->assertSame('sin_politica', app(SlaMantenimiento::class)->evaluar($sin)['estado']->value);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $sin))->assertSee('Sin prioridad');

        // Fijar la prioridad al editar: usa la versión vigente en ese momento; una versión posterior no la cambia.
        $this->travel(1)->hours();
        $this->actingAs($this->supervisor)->put(route('mantenimientos.update', $sin), ['nombre' => 'Reparar breaker', 'fecha_programada' => '2027-05-03',
            'prioridad' => 'media'])->assertSessionHasNoErrors();
        $sin = $sin->fresh();
        $this->assertNotNull($sin->prioridad_fijada_at);
        $this->travel(1)->hours();
        $this->politica('mantenimiento', 'media', 1, 2)->assertSessionHasNoErrors();
        $e = app(SlaMantenimiento::class)->evaluar($sin->fresh());
        $this->assertSame(4, $e['politica']->horas_respuesta);
        $this->assertSame(2, PoliticaSla::query()->where('ambito', 'mantenimiento')->count());
        $this->actingAs($this->supervisor)->put(route('mantenimientos.update', $sin), ['nombre' => 'Reparar breaker', 'fecha_programada' => '2027-05-03',
            'prioridad' => 'urgentisima'])->assertSessionHasErrors('prioridad');
    }
}
