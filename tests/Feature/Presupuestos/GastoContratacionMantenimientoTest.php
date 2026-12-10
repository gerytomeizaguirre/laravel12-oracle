<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\GastoContratacionMantenimiento;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\TareaTrabajo;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * El monto de una tarea de mantenimiento hecha por una empresa externa descuenta del presupuesto de la infraestructura
 * al completarse: un solo gasto, ligado a la tarea; las correcciones registran la diferencia; si deja de ser de empresa
 * externa se revierte; sin presupuesto asignado no se registra nada; Contabilidad no lo cuenta dos veces.
 */
class GastoContratacionMantenimientoTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private const LISTA = ['tareas', 'evidencias', 'materiales', 'equipo'];

    private User $admin;

    private User $sara;

    private User $ajeno;

    private User $ana;

    private InfraestructuraCritica $dc;

    private InfraestructuraCritica $otra;

    private Activo $ups;

    private Activo $ajenoActivo;

    private Proveedor $norte;

    private Proveedor $sur;

    private PresupuestoAnual $presupuesto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->sara = $this->crearSupervisor(['name' => 'Sara Supervisora']);
        $this->ajeno = $this->crearSupervisor(['name' => 'Supervisor Ajeno']);
        $this->dc = $this->crearInfraestructura($this->sara, ['codigo' => 'DC-1', 'nombre' => 'Centro de datos']);
        $this->otra = $this->crearInfraestructura($this->ajeno, ['codigo' => 'OT-1', 'nombre' => 'Sin presupuesto']);
        $this->ana = $this->crearOperador($this->dc, ['name' => 'Ana Operadora']);
        $this->ups = $this->crearActivo($this->dc, null, ['codigo' => 'UPS-1', 'nombre' => 'UPS principal']);
        $this->ajenoActivo = $this->crearActivo($this->otra, null, ['codigo' => 'OT-ACT', 'nombre' => 'Activo sin presupuesto']);
        $this->norte = $this->contratista('CTR-1', 'Servicios Norte S. A.');
        $this->sur = $this->contratista('CTR-2', 'Técnica del Sur S. de R. L.');
        $moneda = (new Moneda)->forceFill(['codigo' => 'GTQ', 'nombre' => 'Quetzal', 'activo' => true, 'creado_por_id' => $this->admin->id]);
        $moneda->save();
        $this->como($this->admin)->post(route('presupuestos-anuales.store'), ['anio' => 2026, 'moneda_id' => $moneda->id, 'monto_total' => '500000'])->assertSessionHasNoErrors();
        $this->presupuesto = PresupuestoAnual::query()->sole();
        $this->como($this->admin)->post(route('finanzas.distribuir', $this->presupuesto), ['infraestructura_id' => $this->dc->id, 'monto' => '100000'])->assertSessionHasNoErrors();
    }

    public function test_el_monto_de_la_empresa_externa_descuenta_del_presupuesto_una_sola_vez(): void
    {
        $m = $this->correctivo($this->ups, $this->ana, $this->sara);
        $t = $this->tarea($this->sara, $m, ['descripcion' => 'Tarjeta de control', 'ejecutor' => 'contratista', 'contratista_id' => $this->norte->id, 'costo_contratacion' => '1000']);
        $this->assertSame([0, 0], [$this->ejecutado(), $this->gastos($t)->count()], 'Pendiente: aún no sale dinero.');

        // Se completa con la factura (Q 1,200): un gasto ligado a la tarea con la fecha en que se completó.
        $this->travelTo(CarbonImmutable::create(2026, 3, 3, 10, 0, 0, Zona::ZONA));
        $this->avance($this->sara, $t, ['estado' => 'completada', 'comentario' => 'Factura 10', 'costo_contratacion' => '1,200']);
        $g = $this->gastos($t);
        $this->assertSame([1, '1200.00', '2026-03-03', (int) $m->id, (int) $this->dc->id], [$g->count(), (string) $g[0]->monto, $g[0]->fecha->toDateString(),
            (int) $g[0]->mantenimiento_id, (int) $g[0]->infraestructura_id]);
        $this->assertStringContainsString('Servicios Norte S. A.', $g[0]->descripcion);
        $this->assertSame(120000, $this->ejecutado());
        // Contabilidad: la empresa es «Contratación externa»; no aparece también en «Otros costos».
        $this->assertSame([120000, 0], [$this->concepto($m, 'contratacion'), $this->concepto($m, 'otros')]);

        // Otro avance sin cambio de monto no registra nada más (idempotente).
        $this->avance($this->sara, $t, ['estado' => 'completada', 'comentario' => 'Fotos de la instalación']);
        $this->assertSame(1, $this->gastos($t)->count());
        app(GastoContratacionMantenimiento::class)->sincronizar($this->admin, $t->fresh());
        $this->assertSame(1, $this->gastos($t)->count());

        // Se corrige el monto a Q 1,000: se registra la diferencia (los movimientos no se modifican).
        $this->avance($this->sara, $t, ['estado' => 'completada', 'comentario' => 'Nota de crédito', 'costo_contratacion' => '1000']);
        $this->assertSame(['1200.00', '-200.00'], $this->gastos($t)->map(fn ($x) => (string) $x->monto)->all());
        $this->assertSame([100000, 100000], [$this->ejecutado(), $this->concepto($m, 'contratacion')]);

        // La revisión no conforme la reabre y pasa a personal interno: el gasto se revierte.
        $this->como($this->sara)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_revision'])->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('mantenimientos.revision', $m), ['resultado' => 'no_conforme', 'observaciones' => 'Falla otra vez', 'reabrir' => [$t->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame('reabierta', $t->fresh()->estado->value);
        $this->como($this->sara)->patch(route('tareas-trabajo.responsable', $t), ['ejecutor' => 'propio', 'responsable_id' => $this->ana->id])->assertSessionHasNoErrors();
        $this->assertSame([0, 0], [$this->ejecutado(), $this->concepto($m, 'contratacion')]);

        // Vuelve a empresa externa (Sur, Q 600) y se completa: queda el monto de Sur.
        $this->como($this->sara)->patch(route('tareas-trabajo.responsable', $t), ['ejecutor' => 'contratista', 'contratista_id' => $this->sur->id, 'costo_contratacion' => '600'])
            ->assertSessionHasNoErrors();
        $this->avance($this->sara, $t, ['estado' => 'completada', 'comentario' => 'Factura 20']);
        $this->assertSame([60000, 60000, 0], [$this->ejecutado(), $this->concepto($m, 'contratacion'), $this->concepto($m, 'otros')]);
        $this->assertSame(60000, (int) $this->gastos($t)->sum(fn ($x) => PresupuestoAnual::centavos($x->monto)));

        // La pantalla de Finanzas refleja el gasto.
        $this->assertSame(100000 * 100 - 60000, $this->como($this->admin)->get(route('finanzas.index'))->assertOk()->viewData('cuentas')[$this->dc->id]['disponible']);
    }

    public function test_sin_presupuesto_asignado_no_registra_nada_ni_bloquea_el_trabajo(): void
    {
        $operador = $this->crearOperador($this->otra, ['name' => 'Otro Operador']);
        $m = $this->correctivo($this->ajenoActivo, $operador, $this->ajeno);
        $t = $this->tarea($this->ajeno, $m, ['descripcion' => 'Externa', 'ejecutor' => 'contratista', 'contratista_id' => $this->norte->id, 'costo_contratacion' => '400']);
        $this->avance($this->ajeno, $t, ['estado' => 'completada', 'comentario' => 'Listo']);
        $this->assertSame('completada', $t->fresh()->estado->value);
        $this->assertSame(0, $this->gastos($t)->count(), 'La infraestructura no tiene presupuesto asignado.');
        $this->assertSame(40000, $this->concepto($m, 'contratacion'), 'El costo sigue en Contabilidad.');
    }

    public function test_las_tareas_completadas_antes_del_cambio_reciben_su_gasto_una_vez(): void
    {
        $m = $this->correctivo($this->ups, $this->ana, $this->sara);
        $t = $this->tarea($this->sara, $m, ['descripcion' => 'Histórica', 'ejecutor' => 'contratista', 'contratista_id' => $this->norte->id, 'costo_contratacion' => '750']);
        // Datos anteriores al cambio: completada sin gasto.
        $t->forceFill(['estado' => 'completada', 'completada_at' => CarbonImmutable::create(2026, 3, 2, 15, 0, 0, Zona::ZONA)->utc()])->save();
        $this->assertSame(0, $this->ejecutado());
        $sincronizador = app(GastoContratacionMantenimiento::class);
        $this->assertSame(1, $sincronizador->sincronizarCompletadas($this->admin));
        $this->assertSame([75000, '2026-03-02'], [$this->ejecutado(), $this->gastos($t)[0]->fecha->toDateString()]);
        $this->assertSame(0, $sincronizador->sincronizarCompletadas($this->admin), 'No se registra dos veces.');
        $this->assertSame(75000, $this->ejecutado());
    }

    private function contratista(string $codigo, string $nombre): Proveedor
    {
        $p = (new Proveedor)->forceFill(['codigo' => $codigo, 'clase' => Proveedor::CONTRATISTA, 'token_envio' => (string) Str::uuid(), 'razon_social' => $nombre,
            'razon_clave' => Str::lower($nombre), 'contacto_comercial' => 'Contacto', 'correo' => Str::lower($codigo).'@example.test', 'telefono' => '555',
            'activo' => true, 'creado_por_id' => $this->admin->id]);
        $p->save();

        return $p;
    }

    private function como(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u);
    }

    private function correctivo(Activo $activo, User $operador, User $supervisor): Mantenimiento
    {
        $this->como($operador)->post(route('tickets.store'), ['activo_id' => $activo->id, 'tipo' => 'falla', 'titulo' => 'Falla',
            'descripcion' => 'Descripción de la falla.', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $ticket = Ticket::query()->latest('id')->firstOrFail();
        $this->como($supervisor)->post(route('tickets.correctivo', $ticket), ['fecha_programada' => now(Zona::ZONA)->toDateString(), 'prioridad' => 'alta',
            'responsable_id' => $supervisor->id])->assertSessionHasNoErrors();

        return Mantenimiento::query()->findOrFail($ticket->fresh()->mantenimiento_id);
    }

    private function tarea(User $u, Mantenimiento $m, array $datos): TareaTrabajo
    {
        $this->como($u)->post(route('mantenimientos.tareas.store', $m), $datos + ['fecha_prevista' => now(Zona::ZONA)->toDateString()])->assertSessionHasNoErrors();

        return TareaTrabajo::query()->latest('id')->firstOrFail();
    }

    private function avance(User $u, TareaTrabajo $t, array $datos): void
    {
        $this->como($u)->patch(route('tareas-trabajo.avance', $t), $datos)->assertSessionHasNoErrors();
    }

    /** @return Collection<int, MovimientoPresupuesto> */
    private function gastos(TareaTrabajo $t)
    {
        return MovimientoPresupuesto::query()->where('tarea_trabajo_id', $t->id)->orderBy('id')->get();
    }

    private function ejecutado(): int
    {
        return app(EstadoCuentaInfraestructura::class)->calcular($this->presupuesto->fresh(), $this->dc->id)['ejecutado'];
    }

    private function concepto(Mantenimiento $m, string $concepto): int
    {
        return (int) app(CostosOperacion::class)->lineas($this->admin, new FiltrosCosto(mantenimientoId: $m->id))->where('concepto', $concepto)->sum('centavos');
    }
}
