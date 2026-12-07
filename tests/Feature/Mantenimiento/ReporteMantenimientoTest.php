<?php

namespace Tests\Feature\Mantenimiento;

use App\Models\Activo;
use App\Models\Mantenimiento;
use App\Models\User;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Mantenimientos registrados en el reporte de mantenimiento y prioridad del correctivo (los plazos SLA se
 * retiraron en la versión reducida).
 */
class ReporteMantenimientoTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $ajeno;

    private Activo $equipo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2027, 5, 3, 8, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->supervisor = $this->crearSupervisor();
        $infra = $this->crearInfraestructura($this->supervisor);
        $this->operador = $this->crearOperador($infra);
        $this->ajeno = $this->crearSupervisor();
        $this->crearInfraestructura($this->ajeno);
        $this->equipo = $this->crearActivo($infra, null, ['codigo' => 'TAB-01', 'nombre' => 'Tablero']);
    }

    private function correctivo(?string $prioridad, string $tipo = 'correctivo'): Mantenimiento
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $this->equipo->id, 'tipo' => $tipo, 'nombre' => 'Reparar breaker',
            'periodicidad' => 'mensual', 'fecha_programada' => '2027-05-03', 'prioridad' => $prioridad])->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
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
        $this->assertSame($this->supervisor->name, $filas[$correctivo->codigo]['responsable']);
        $this->assertSame('Sin tareas', $filas[$correctivo->codigo]['tareas']);
        $this->assertSame('2027-05-03', $filas[$correctivo->codigo]['fecha']);
        $totales = collect($reporte->totales($this->supervisor, $filtros))->pluck('valor', 'etiqueta');
        $this->assertSame(2, (int) $totales['Total de registros']);
        $this->assertSame(1, (int) $totales['Mantenimiento · Correctivo']);
        // Filtro por tipo y alcance: el supervisor de otra infraestructura no los ve.
        $this->assertCount(1, $reporte->filas($this->supervisor, new FiltrosReporte('programada', '2027-05-01', '2027-05-31', tipo: 'correctivo'), 0, 50));
        $this->assertSame([], $reporte->filas($this->ajeno, $filtros, 0, 50));

        $consulta = ['fecha' => 'programada', 'desde' => '2027-05-01', 'hasta' => '2027-05-31'];
        $this->actingAs($this->supervisor)->get(route('reportes.index', ['reporte' => 'mantenimiento'] + $consulta))->assertOk()->assertSee($correctivo->codigo);
        $xlsx = $this->actingAs($this->supervisor)->get(route('reportes.exportar', ['reporte' => 'mantenimiento', 'formato' => 'xlsx'] + $consulta))->assertOk();
        $this->assertStringStartsWith('PK', (string) $xlsx->getContent());
    }

    public function test_prioridad_solo_en_correctivos(): void
    {
        $preventivo = $this->correctivo('alta', 'preventivo');
        $this->assertNull($preventivo->prioridad);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $preventivo))->assertOk()->assertDontSee('data-prioridad-mantenimiento', false);

        $sin = $this->correctivo(null);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $sin))->assertSee('Sin prioridad');
        $this->actingAs($this->supervisor)->put(route('mantenimientos.update', $sin), ['nombre' => 'Reparar breaker', 'fecha_programada' => '2027-05-03',
            'prioridad' => 'media'])->assertSessionHasNoErrors();
        $this->assertSame('media', $sin->fresh()->prioridad->value);
        $this->actingAs($this->supervisor)->put(route('mantenimientos.update', $sin), ['nombre' => 'Reparar breaker', 'fecha_programada' => '2027-05-03',
            'prioridad' => 'urgentisima'])->assertSessionHasErrors('prioridad');
    }
}
