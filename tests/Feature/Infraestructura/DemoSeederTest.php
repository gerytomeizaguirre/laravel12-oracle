<?php

namespace Tests\Feature\Infraestructura;

use App\Models\Activo;
use App\Models\Area;
use App\Models\Contrato;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\Operacion;
use App\Models\PresupuestoAnual;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\ReportePublico;
use App\Models\Subarea;
use App\Models\TareaTrabajo;
use App\Models\Ticket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoInfraestructuraSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_datos_demostrativos_idempotentes_y_coherentes(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 12, 2, 9, 0, 0, Operacion::ZONA));
        $this->seed(DemoInfraestructuraSeeder::class);
        $conteos = fn () => [InfraestructuraCritica::count(), Activo::count(), Mantenimiento::count(), TareaTrabajo::count(),
            MovimientoPresupuesto::count(), ReportePublico::count(), Proyecto::count(), User::count()];
        $primero = $conteos();
        $this->seed(DemoInfraestructuraSeeder::class);
        $this->assertSame($primero, $conteos());

        // Al menos cinco registros por pantalla.
        $this->assertGreaterThanOrEqual(5, InfraestructuraCritica::count());
        $this->assertGreaterThanOrEqual(10, Activo::count());
        foreach ([Area::class, Proceso::class, Subarea::class, Moneda::class, Ticket::class,
            Proyecto::class, Contrato::class, Proveedor::class, PresupuestoAnual::class, ReportePublico::class, User::class] as $modelo) {
            $this->assertGreaterThanOrEqual(5, $modelo::count(), $modelo);
        }
        $p = PresupuestoAnual::query()->with(['asignaciones', 'movimientos'])->where('anio', 2026)->firstOrFail();
        $this->assertTrue($p->demostrativo);
        $this->assertSame(100.0, $p->porcentajeAsignado());
        $areaA = Area::query()->where('codigo', 'DEMO-A')->firstOrFail();
        $areaC = Area::query()->where('codigo', 'DEMO-C')->firstOrFail();
        // A: 400,000 − 18,500 (gasto que liquida su compromiso: no se cuenta dos veces) − 42,000 − 8,500 − 65,000.
        $this->assertSame(26600000, $p->balanceArea($areaA->id)['disponible']);
        // B: 350,000 − 15,750 − 36,000 + 5,000 de ingreso.
        $this->assertSame(30325000, $p->balanceArea(Area::query()->where('codigo', 'DEMO-B')->value('id'))['disponible']);
        // C: 250,000 − 120,000 comprometido − 40,000 gastado (anticipo sin liquidar compromiso).
        $this->assertSame(9000000, $p->balanceArea($areaC->id)['disponible']);
        $this->assertSame(1, Mantenimiento::query()->where('tipo', 'correctivo')->whereNotNull('reporte_publico_id')->count());

        $operador = User::query()->where('email', 'operador@demo.sigo')->firstOrFail();
        $this->actingAs($operador)->get(route('trabajo-hoy'))->assertOk()->assertSee('Recepción de reporte de trabajos realizados');
        $supervisor = User::query()->where('email', 'supervisor@demo.sigo')->firstOrFail();
        $this->flushSession(); // cada cuenta demo tiene su propio hash de contraseña (auth.session)
        $this->actingAs($supervisor)->get(route('matriz-mantenimiento.index', ['anio' => 2026]))->assertOk()->assertSee('Preventivo de planta eléctrica de emergencia');
        $admin = User::query()->where('email', 'admin@demo.sigo')->firstOrFail();
        $this->flushSession();
        $this->actingAs($admin)->get(route('presupuestos-anuales.show', $p))->assertOk()->assertSee('Datos demostrativos');

        // Calendario: mantenimientos (preventivos y correctivos) y tareas de trabajo dentro del alcance.
        $this->flushSession();
        $this->actingAs($supervisor)->get(route('calendario', ['vista' => 'agenda', 'fecha' => '2026-12-01', 'hasta' => '2026-12-31']))->assertOk()
            ->assertSee('Preventivo de bomba centrífuga')->assertSee('Correctivo: switch de piso 3 sin enlace')->assertSee('Prueba de autonomía de baterías');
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
}
