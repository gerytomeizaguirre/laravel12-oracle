<?php

namespace Tests\Feature\Infraestructura;

use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\PresupuestoAnual;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\ReportePublico;
use App\Models\Subarea;
use App\Models\TareaTrabajo;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Mantenimientos\PrediccionFallas;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoAgendaSeeder;
use Database\Seeders\DemoAmpliacionSeeder;
use Database\Seeders\DemoCoberturaSeeder;
use Database\Seeders\DemoInfraestructuraSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeders_demostrativos_requieren_autorizacion_explicita(): void
    {
        config(['demo.seed_autorizado' => false]);
        foreach ([DemoInfraestructuraSeeder::class,
            DemoAmpliacionSeeder::class,
            DemoCoberturaSeeder::class,
            DemoAgendaSeeder::class] as $seeder) {
            try {
                $this->seed($seeder);
                $this->fail('El seeder ejecutó sin autorización: '.$seeder);
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('autorización explícita', $e->getMessage());
            }
        }
        $this->assertSame(0, Activo::query()->count());
    }

    public function test_datos_demostrativos_idempotentes_y_coherentes(): void
    {
        $this->withoutVite();
        config(['demo.seed_autorizado' => true]);
        $this->travelTo(CarbonImmutable::create(2026, 12, 2, 9, 0, 0, Zona::ZONA));
        $this->seed(DemoInfraestructuraSeeder::class);
        $conteos = fn () => [InfraestructuraCritica::count(), Activo::count(), Mantenimiento::count(), TareaTrabajo::count(),
            MovimientoPresupuesto::count(), ReportePublico::count(), ProyectoInfraestructura::count(), User::count()];
        $primero = $conteos();
        $this->seed(DemoInfraestructuraSeeder::class);
        $this->assertSame($primero, $conteos());

        // Al menos cinco registros por pantalla.
        $this->assertGreaterThanOrEqual(7, InfraestructuraCritica::count());
        $this->assertGreaterThanOrEqual(12, Activo::count());
        foreach ([Area::class, Proceso::class, Subarea::class, Ticket::class,
            ProyectoInfraestructura::class, Proveedor::class, PresupuestoAnual::class, ReportePublico::class, User::class] as $modelo) {
            $this->assertGreaterThanOrEqual(5, $modelo::count(), $modelo);
        }
        $this->assertSame(1, Moneda::count());
        $this->assertGreaterThanOrEqual(7, ProyectoInfraestructura::count());
        $this->assertGreaterThanOrEqual(17, TareaTrabajo::query()->whereNotNull('proyecto_infraestructura_id')->count());
        $this->assertGreaterThanOrEqual(6, Ticket::count());
        $this->assertGreaterThanOrEqual(7, ReportePublico::count());
        foreach (Activo::query()->where('codigo', 'like', 'DEMO-%')->get() as $activo) {
            $this->assertGreaterThanOrEqual(7, Mantenimiento::query()->where('activo_id', $activo->id)
                ->where('tipo', 'correctivo')->where('estado', 'finalizado')->whereNotNull('finalizado_at')->count(), $activo->codigo);
            $this->assertNotNull($activo->token_publico);
        }
        foreach (['DEMO-UPS-01', 'DEMO-BMB-01'] as $codigo) {
            $resultado = app(PrediccionFallas::class)->predecir(Activo::query()->where('codigo', $codigo)->firstOrFail());
            $this->assertSame('suficiente', $resultado['estado'], $codigo.': '.($resultado['detalle'] ?? ''));
        }
        $p = PresupuestoAnual::query()->with(['asignaciones', 'movimientos'])->where('anio', 2026)->firstOrFail();
        $this->assertTrue($p->demostrativo);
        // El Supervisor financiero distribuyó todo el presupuesto entre las cinco infraestructuras de la demostración.
        $this->assertSame(100000000, (int) $p->asignaciones->sum(fn ($a) => PresupuestoAnual::centavos($a->monto)));
        $cuentas = app(EstadoCuentaInfraestructura::class);
        $disponible = fn (string $codigo) => $cuentas->calcular($p, (int) InfraestructuraCritica::query()->where('codigo', $codigo)->value('id'))['disponible'];
        // Eléctrica: 400,000 − 18,500 (gasto que liquida su compromiso: no se cuenta dos veces) − 42,000 − 8,500, con ingresos.
        $this->assertSame([32670000, 29035000, 10000000, 5000000, 10000000],
            array_map($disponible, ['DEMO-INF-ELEC', 'DEMO-INF-REFRI', 'DEMO-INF-HIDRO', 'DEMO-INF-SEG', 'DEMO-INF-RED']));
        foreach (['DEMO-INF-ELEC', 'DEMO-INF-REFRI'] as $codigo) {
            $this->assertGreaterThanOrEqual(6, MovimientoPresupuesto::query()->where('presupuesto_anual_id', $p->id)
                ->where('infraestructura_id', InfraestructuraCritica::query()->where('codigo', $codigo)->value('id'))->count(), $codigo);
        }
        // Presupuestos de otros años: distribuidos entre dos infraestructuras en su propio año; los pasados quedan históricos (solo consulta)
        // y el reloj de la siembra vuelve al instante de la prueba.
        $this->assertSame('2026-12-02 09:00', now(Zona::ZONA)->format('Y-m-d H:i'));
        foreach ([2023, 2024, 2025, 2027] as $anio) {
            $otro = PresupuestoAnual::query()->with('asignaciones')->where('anio', $anio)->firstOrFail();
            $this->assertTrue($otro->demostrativo, (string) $anio);
            $this->assertCount(2, $otro->asignaciones, (string) $anio);
            $this->assertSame($anio < 2026, $otro->esHistorico(), (string) $anio);
            if ($anio < 2026) {
                $this->assertSame($anio, (int) $otro->created_at->year, (string) $anio);
            }
        }
        $this->assertSame(1, Mantenimiento::query()->where('tipo', 'correctivo')->whereNotNull('reporte_publico_id')->count());

        $operador = User::query()->where('email', 'operador@demo.sigo')->firstOrFail();
        $this->actingAs($operador)->get(route('trabajo-hoy'))->assertOk()->assertSee('Recepción de reporte de trabajos realizados');
        $supervisor = User::query()->where('email', 'supervisor@demo.sigo')->firstOrFail();
        $this->flushSession(); // cada cuenta demo tiene su propio hash de contraseña (auth.session)
        $this->actingAs($supervisor)->get(route('matriz-mantenimiento.index', ['anio' => 2026]))->assertOk()->assertSee('Preventivo de planta eléctrica de emergencia');
        // El Administrador no ve importes; el Supervisor financiero consulta el presupuesto anual.
        $admin = User::query()->where('email', 'admin@demo.sigo')->firstOrFail();
        $this->flushSession();
        $this->actingAs($admin)->get(route('presupuestos-anuales.show', $p))->assertForbidden();
        $this->flushSession();
        $this->actingAs(User::query()->where('email', 'financiero@demo.sigo')->firstOrFail())->get(route('presupuestos-anuales.show', $p))
            ->assertOk()->assertSee('Datos demostrativos');

        // Campana: al menos cinco avisos para operadores y supervisores de la demo.
        foreach (['operador@demo.sigo', 'operador2@demo.sigo', 'operador3@demo.sigo', 'supervisor@demo.sigo', 'supervisor2@demo.sigo',
            'admin@demo.sigo', 'auditor@demo.sigo', 'auditor2@demo.sigo'] as $correo) {
            $this->assertGreaterThanOrEqual(5, User::query()->where('email', $correo)->firstOrFail()->notifications()->count(), $correo);
        }
        // El aviso de presupuesto abre el presupuesto anual para el Auditor (la entidad se reautoriza al abrir).
        $auditor = User::query()->where('email', 'auditor@demo.sigo')->firstOrFail();
        $aviso = $auditor->notifications()->where('type', 'presupuesto.movimiento')->firstOrFail();
        $this->flushSession();
        $this->actingAs($auditor)->post(route('notificaciones.abrir', $aviso->id))->assertRedirect(route('presupuestos-anuales.show', $p));
        // Idempotencia: repetir el seeder no duplica avisos.
        $avisos = DatabaseNotification::query()->count();
        $this->seed(DemoInfraestructuraSeeder::class);
        $this->assertSame($avisos, DatabaseNotification::query()->count());
    }

    public function test_agenda_movil_da_trabajo_hoy_a_todas_las_cuentas_y_solo_anade_semanas(): void
    {
        $this->withoutVite();
        config(['demo.seed_autorizado' => true]);
        $this->travelTo(CarbonImmutable::create(2026, 12, 2, 9, 0, 0, Zona::ZONA));
        $this->seed(DemoInfraestructuraSeeder::class);
        $hoy = '2026-12-02';

        // Quien ejecuta (Operadores y Supervisores) tiene tareas propias para hoy, en «Tareas por ejecutar» y en Tareas.
        foreach (['operador@demo.sigo', 'operador2@demo.sigo', 'operador3@demo.sigo', 'supervisor@demo.sigo', 'supervisor2@demo.sigo'] as $correo) {
            $u = User::query()->where('email', $correo)->firstOrFail();
            $this->assertGreaterThan(0, TareaTrabajo::query()->where('responsable_id', $u->id)->whereDate('fecha_prevista', $hoy)->count(), $correo);
            $this->flushSession();
            $html = $this->actingAs($u)->get(route('trabajo-hoy'))->assertOk()->assertDontSee('data-sin-trabajo', false)->getContent();
            $this->assertMatchesRegularExpression('/data-contador-hoy>[1-9]/', $html, $correo);
            $this->assertGreaterThan(0, substr_count($this->actingAs($u)->get(route('tareas-trabajo.index'))->assertOk()->getContent(), url('/mantenimientos').'/'), $correo);
        }
        // Administrador y Auditores consultan el trabajo de su alcance (sin acciones); el segundo Auditor también tiene alcance.
        foreach (['admin@demo.sigo', 'auditor@demo.sigo', 'auditor2@demo.sigo'] as $correo) {
            $u = User::query()->where('email', $correo)->firstOrFail();
            $this->flushSession();
            $html = $this->actingAs($u)->get(route('trabajo-hoy'))->assertOk()->assertSee('data-trabajo-alcance', false)
                ->assertDontSee('data-sin-trabajo', false)->getContent();
            $this->assertMatchesRegularExpression('/data-contador-hoy>[1-9]/', $html, $correo);
            $this->assertGreaterThan(0, substr_count($this->actingAs($u)->get(route('tareas-trabajo.index'))->assertOk()->getContent(), url('/mantenimientos').'/'), $correo);
        }

        // Tres semanas después, repetirlo solo añade las semanas que faltan: lo existente no cambia.
        $antes = TareaTrabajo::query()->orderBy('id')->get(['id', 'estado', 'fecha_prevista', 'responsable_id'])->toArray();
        $this->travelTo(CarbonImmutable::create(2026, 12, 23, 9, 0, 0, Zona::ZONA));
        $this->seed(DemoAgendaSeeder::class);
        $despues = TareaTrabajo::query()->orderBy('id')->get(['id', 'estado', 'fecha_prevista', 'responsable_id'])->toArray();
        $this->assertSame($antes, array_slice($despues, 0, count($antes)));
        $this->assertGreaterThan(count($antes), count($despues));
        $pedro = User::query()->where('email', 'operador@demo.sigo')->firstOrFail();
        $this->assertGreaterThan(0, TareaTrabajo::query()->where('responsable_id', $pedro->id)->whereDate('fecha_prevista', '2027-03-01')->count());
        $total = count($despues);
        $this->seed(DemoAgendaSeeder::class);
        $this->assertSame($total, TareaTrabajo::query()->count());
    }
}
