<?php

namespace Tests\Feature\Finanzas;

use App\Models\AsignacionPresupuestoInfraestructura;
use App\Models\HoraExtra;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\OrdenCompra;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\ReasignacionPresupuesto;
use App\Models\SolicitudCompra;
use App\Models\SolicitudMaterial;
use App\Models\TareaTrabajo;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\Feature\Reportes\LecturaDocumentos;
use Tests\TestCase;

/**
 * Recorrido completo de presupuestos y contabilidad con reportes:
 * presupuesto anual repartido entre dos infraestructuras; compra de cable (gasto al recibir); correctivo con compromiso,
 * gasto que lo liquida, otro gasto, un ingreso, horas internas (con horas extra autorizadas) y una empresa externa;
 * proyecto de una infraestructura existente que consume cable del inventario; proyecto de infraestructura nueva con
 * fondos del institucional; reasignación parcial; cierre anual. Se comprueba que Finanzas, Presupuesto, Contabilidad
 * (resumen, sueldos, horas extra y descargas) y los reportes Gastos, Sueldos y Proyectos dicen lo mismo.
 */
class RecorridoPresupuestoContabilidadTest extends TestCase
{
    use ContextoInfraestructura, LecturaDocumentos, RefreshDatabase;

    private const LISTA = ['tareas', 'evidencias', 'materiales', 'equipo'];

    private User $admin;

    private User $sara;

    private User $pablo;

    private User $diego;

    private User $ana;

    private InfraestructuraCritica $dc;

    private InfraestructuraCritica $pl;

    private PresupuestoAnual $presupuesto;

    private Proveedor $norte;

    private Proveedor $sur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA)); // lunes
        $this->admin = User::factory()->administrador()->create(['name' => 'Admin Recorrido']);
        $this->sara = $this->crearSupervisor(['name' => 'Sara Supervisora']);
        $this->pablo = $this->crearSupervisor(['name' => 'Pablo Supervisor']);
        $this->diego = $this->crearSupervisor(['name' => 'Diego Designado']);
        $this->dc = $this->crearInfraestructura($this->sara, ['codigo' => 'DC-1', 'nombre' => 'Centro de datos']);
        $this->pl = $this->crearInfraestructura($this->pablo, ['codigo' => 'PL-1', 'nombre' => 'Planta de bombeo']);
        $this->ana = $this->crearOperador($this->dc, ['name' => 'Ana Operadora']);
        $this->ana->forceFill(['tarifa_hora' => '50.00'])->save();
        $this->norte = $this->contratista('CTR-1', 'Servicios Norte S. A.');
        $this->sur = $this->contratista('CTR-2', 'Técnica del Sur S. de R. L.');
    }

    private function contratista(string $codigo, string $nombre): Proveedor
    {
        $p = (new Proveedor)->forceFill(['codigo' => $codigo, 'clase' => Proveedor::CONTRATISTA, 'token_envio' => (string) Str::uuid(), 'razon_social' => $nombre,
            'razon_clave' => Str::lower($nombre), 'contacto_comercial' => 'Contacto', 'correo' => Str::lower($codigo).'@example.test', 'telefono' => '555',
            'activo' => true, 'creado_por_id' => $this->admin->id, 'tipo' => 'empresa']);
        $p->save();
        DB::table('versiones_proveedor')->insert(['proveedor_id' => $p->id, 'version' => 1, 'datos' => '{}', 'registrada_por_id' => $this->admin->id, 'created_at' => now()]);

        return $p;
    }

    private function proveedorCompras(): Proveedor
    {
        $p = new Proveedor;
        $p->forceFill(['razon_social' => 'Suministros Eléctricos S. A.', 'razon_clave' => 'suministros eléctricos s. a.', 'contacto_comercial' => 'Contacto',
            'correo' => 'compras@example.test', 'telefono' => '0000-0000', 'token_envio' => (string) Str::uuid(), 'creado_por_id' => $this->admin->id,
            'activo' => true, 'version' => 1, 'tipo' => 'empresa'])->save();
        $p->forceFill(['codigo' => 'PRV-'.str_pad((string) $p->id, 6, '0', STR_PAD_LEFT)])->save();
        DB::table('versiones_proveedor')->insert(['proveedor_id' => $p->id, 'version' => 1, 'datos' => '{}', 'registrada_por_id' => $this->admin->id, 'created_at' => now()]);

        return $p;
    }

    private function como(User $u): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u);
    }

    private function cuenta(InfraestructuraCritica $i): array
    {
        return app(EstadoCuentaInfraestructura::class)->calcular($this->presupuesto->fresh(), $i->id);
    }

    private function sinDistribuir(): int
    {
        return app(EstadoCuentaInfraestructura::class)->sinDistribuir($this->presupuesto->fresh());
    }

    private function movimiento(Mantenimiento $m, array $datos): void
    {
        $this->como($this->sara)->post(route('mantenimientos.movimientos.store', $m), $datos)->assertSessionHasNoErrors();
    }

    private function proyecto(User $actor, array $datos): ProyectoInfraestructura
    {
        $this->como($actor)->post(route('proyectos-infraestructura.store'), $datos)->assertSessionHasNoErrors();

        return ProyectoInfraestructura::query()->latest('id')->firstOrFail();
    }

    private function estado(User $actor, ProyectoInfraestructura $p, string $accion): void
    {
        $this->como($actor)->patch(route('proyectos-infraestructura.estado', $p), ['accion' => $accion]);
        $this->assertSame([], collect(session('errors')?->getBags() ?? [])->map->toArray()->filter()->all(), "Acción {$accion}");
    }

    private function tareaProyecto(User $sup, ProyectoInfraestructura $p, array $datos): TareaTrabajo
    {
        $this->como($sup)->post(route('proyectos-infraestructura.tareas.store', $p), $datos + ['fecha_prevista' => now(Zona::ZONA)->toDateString()])->assertSessionHasNoErrors();

        return TareaTrabajo::query()->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function totales(string $reporte, array $q = [], ?User $u = null): array
    {
        $r = $this->como($u ?? $this->admin)->get(route('reportes.index', $q + ['reporte' => $reporte, 'desde' => '2026-03-01', 'hasta' => '2026-03-31']))->assertOk();

        return collect($r->viewData('totales'))->mapWithKeys(fn ($t) => [$t['etiqueta'] => $t['valor']])->all();
    }

    /** @return list<array<string, mixed>> */
    private function filas(string $reporte, array $q = [], ?User $u = null): array
    {
        return $this->como($u ?? $this->admin)->get(route('reportes.index', $q + ['reporte' => $reporte, 'desde' => '2026-03-01', 'hasta' => '2026-03-31']))
            ->assertOk()->viewData('paginas')->items();
    }

    public function test_recorrido_de_presupuesto_y_contabilidad_con_reportes(): void
    {
        // ---- Presupuesto anual Q 1,000,000 repartido: DC Q 300,000 y PL Q 200,000; quedan Q 500,000 sin distribuir.
        $moneda = (new Moneda)->forceFill(['codigo' => 'GTQ', 'nombre' => 'Quetzal', 'activo' => true, 'creado_por_id' => $this->admin->id]);
        $moneda->save();
        $this->como($this->sara)->post(route('presupuestos-anuales.store'), ['anio' => 2026, 'moneda_id' => $moneda->id, 'monto_total' => '1000000'])->assertForbidden();
        $this->como($this->admin)->post(route('presupuestos-anuales.store'), ['anio' => 2026, 'moneda_id' => $moneda->id, 'monto_total' => '1000000'])->assertSessionHasNoErrors();
        $this->presupuesto = PresupuestoAnual::query()->sole();
        $this->como($this->sara)->post(route('finanzas.distribuir', $this->presupuesto), ['infraestructura_id' => $this->dc->id, 'monto' => '300000'])->assertForbidden();
        foreach ([[$this->dc, '300000'], [$this->pl, '200000']] as [$infra, $monto]) {
            $this->como($this->admin)->post(route('finanzas.distribuir', $this->presupuesto), ['infraestructura_id' => $infra->id, 'monto' => $monto])->assertSessionHasNoErrors();
        }
        $this->como($this->admin)->post(route('finanzas.distribuir', $this->presupuesto), ['infraestructura_id' => $this->pl->id, 'monto' => '800000'])->assertSessionHasErrors('monto'); // 300,000 + 800,000 excede el total
        $this->assertSame(50000000, $this->sinDistribuir());

        // ---- Compra de 20 m de cable × Q 25 para el centro de datos: gasto Q 500 al recibir.
        $this->como($this->sara)->post(route('materiales.store'), ['codigo' => 'CAB-01', 'nombre' => 'Cable UTP', 'unidad' => 'metros',
            'infraestructura_id' => $this->dc->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $cable = Material::query()->sole();
        $this->como($this->sara)->post(route('solicitudes-compra.store'), ['origen_tipo' => 'reposicion', 'origen_id' => $this->dc->id, 'justificacion' => 'Cable para la bodega.',
            'lineas' => [['material_id' => $cable->id, 'cantidad' => '20']], 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $sc = SolicitudCompra::query()->sole()->load('lineas');
        $this->como($this->sara)->post(route('ordenes-compra.store', $sc), ['proveedor_id' => $this->proveedorCompras()->id, 'fecha_entrega' => '2026-03-03',
            'precios' => [$sc->lineas[0]->id => '25'], 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $oc = OrdenCompra::query()->sole()->load('lineas');
        $this->como($this->sara)->post(route('ordenes-compra.recibir', $oc), ['cantidades' => [$oc->lineas[0]->id => '20'], 'conforme' => '1',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(50000, $this->cuenta($this->dc)['ejecutado']);

        // ---- Correctivo (desde un ticket): compromiso 2,000; gasto 1,500 que lo liquida; gasto 3,000; ingreso 1,000.
        $ups = $this->crearActivo($this->dc, null, ['codigo' => 'UPS-1', 'nombre' => 'UPS principal']);
        $this->como($this->ana)->post(route('tickets.store'), ['activo_id' => $ups->id, 'tipo' => 'falla', 'titulo' => 'Falla del tablero',
            'descripcion' => 'El tablero del UPS no enciende.', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('tickets.correctivo', Ticket::query()->sole()), ['fecha_programada' => '2026-03-03', 'responsable_id' => $this->sara->id])->assertSessionHasNoErrors();
        $correctivo = Mantenimiento::query()->sole();
        $this->movimiento($correctivo, ['tipo' => 'compromiso', 'descripcion' => 'Reparación del tablero (cotizada)', 'fecha' => '2026-03-02', 'monto' => '2000']);
        $compromiso = MovimientoPresupuesto::query()->where('tipo', 'compromiso')->whereNotNull('mantenimiento_id')->sole();
        $this->movimiento($correctivo, ['tipo' => 'gasto', 'descripcion' => 'Reparación del tablero (factura)', 'fecha' => '2026-03-02', 'monto' => '1500', 'compromiso_origen_id' => $compromiso->id]);
        $this->movimiento($correctivo, ['tipo' => 'gasto', 'descripcion' => 'Repuestos', 'fecha' => '2026-03-02', 'monto' => '3000']);
        $this->movimiento($correctivo, ['tipo' => 'ingreso', 'descripcion' => 'Venta de chatarra', 'fecha' => '2026-03-02', 'monto' => '1000']);
        $this->como($this->ana)->post(route('mantenimientos.movimientos.store', $correctivo), ['tipo' => 'gasto', 'descripcion' => 'X', 'fecha' => '2026-03-02', 'monto' => '1'])->assertForbidden();
        $d = $this->cuenta($this->dc);
        $this->assertSame([50000, 50000 + 150000 + 300000, 100000], [$d['comprometido'], $d['ejecutado'], $d['ingresos']], 'Quedan Q 500 del compromiso por liquidar.');
        // Trabajo del correctivo: Ana 4 h (Q 200) y Servicios Norte Q 4,000.
        $this->como($this->sara)->post(route('mantenimientos.tareas.store', $correctivo), ['descripcion' => 'Diagnóstico del tablero', 'ejecutor' => 'propio',
            'responsable_id' => $this->ana->id, 'fecha_prevista' => '2026-03-03'])->assertSessionHasNoErrors();
        $diag = TareaTrabajo::query()->latest('id')->firstOrFail();
        $this->como($this->sara)->post(route('mantenimientos.tareas.store', $correctivo), ['descripcion' => 'Cambio de tarjeta', 'ejecutor' => 'contratista',
            'contratista_id' => $this->norte->id, 'costo_contratacion' => '4000', 'fecha_prevista' => '2026-03-03'])->assertSessionHasNoErrors();
        $tarjeta = TareaTrabajo::query()->latest('id')->firstOrFail();
        $this->travelTo(CarbonImmutable::create(2026, 3, 3, 13, 0, 0, Zona::ZONA));
        $this->como($this->ana)->patch(route('tareas-trabajo.avance', $diag), ['estado' => 'en_progreso', 'comentario' => 'Revisando', 'horas' => '4'])->assertSessionHasNoErrors();
        $this->como($this->sara)->patch(route('tareas-trabajo.avance', $tarjeta), ['estado' => 'completada', 'comentario' => 'Factura 501'])->assertSessionHasNoErrors();

        // Horas extra: el jueves 5/03 Ana trabaja 10 h (2 h extra); sin autorizar valen Q 500, autorizadas 8 × 50 + 2 × 75 = Q 550.
        $this->travelTo(CarbonImmutable::create(2026, 3, 5, 19, 0, 0, Zona::ZONA));
        $this->como($this->ana)->patch(route('tareas-trabajo.avance', $diag), ['estado' => 'completada', 'comentario' => 'Reparado', 'horas' => '10'])->assertSessionHasNoErrors();
        $he = HoraExtra::query()->sole();
        $this->assertSame([10.0, 2.0, HoraExtra::POR_AUTORIZAR], [(float) $he->horas_trabajadas, (float) $he->horas_extra, $he->estado]);
        $manoCorrectivo = fn () => (int) app(CostosOperacion::class)->lineas($this->admin, new FiltrosCosto(mantenimientoId: $correctivo->id))->where('concepto', 'mano_obra')->sum('centavos');
        $this->assertSame(20000 + 50000, $manoCorrectivo());
        $this->como($this->admin)->patch(route('contabilidad.horas-extra.decidir', $he), ['decision' => 'aprobar'])->assertForbidden();
        $this->como($this->sara)->patch(route('contabilidad.horas-extra.decidir', $he), ['decision' => 'aprobar'])->assertSessionHasNoErrors();
        $this->assertSame(20000 + 55000, $manoCorrectivo());
        $this->como($this->sara)->patch(route('mantenimientos.estado', $correctivo), ['estado' => 'en_revision'])->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('mantenimientos.revision', $correctivo), ['resultado' => 'conforme', 'lista' => self::LISTA])->assertSessionHasNoErrors();

        // ---- P1 (existente, DC): presupuesto Q 50,000; Norte Q 20,000; Ana usa 8 m del cable comprado (Q 200) y 2 h (Q 100).
        $this->travelTo(CarbonImmutable::create(2026, 3, 9, 9, 0, 0, Zona::ZONA));
        $p1 = $this->proyecto($this->sara, ['alcance' => 'existente', 'modalidad' => 'hibrida', 'nombre' => 'Ampliación del cuarto de UPS', 'infraestructura_id' => $this->dc->id]);
        $this->como($this->sara)->post(route('proyectos-infraestructura.presupuesto', $p1), ['presupuesto_anual_id' => $this->presupuesto->id, 'monto' => '50000'])->assertSessionHasNoErrors();
        $this->assertSame(50000 + 5000000, $this->cuenta($this->dc)['comprometido'], 'El presupuesto del proyecto abierto queda comprometido.');
        $this->estado($this->sara, $p1, 'planificar');
        $this->como($this->sara)->post(route('proyectos-infraestructura.contratistas.store', $p1), ['contratista_id' => $this->norte->id, 'contrato' => 'CT-001'])->assertSessionHasNoErrors();
        $obra = $this->tareaProyecto($this->sara, $p1, ['descripcion' => 'Obra civil', 'ejecutor' => 'contratista', 'contratista_id' => $this->norte->id, 'costo_contratacion' => '20000']);
        $cableado = $this->tareaProyecto($this->sara, $p1, ['descripcion' => 'Cableado', 'ejecutor' => 'propio', 'responsable_id' => $this->ana->id]);
        $this->estado($this->sara, $p1, 'iniciar');
        $this->como($this->ana)->post(route('solicitudes-material.store', $cableado), ['lineas' => [['material_id' => $cable->id, 'cantidad' => '8']],
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $sm = SolicitudMaterial::query()->sole();
        $linea = $sm->lineas()->sole();
        $this->como($this->sara)->patch(route('solicitudes-material.decidir', $sm), ['autorizadas' => [$linea->id => '8']])->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('solicitudes-material.entregar', $sm))->assertSessionHasNoErrors();
        $this->como($this->ana)->post(route('solicitudes-material.uso', $sm), ['consumidas' => [$linea->id => '8']])->assertSessionHasNoErrors();
        $this->travelTo(CarbonImmutable::create(2026, 3, 9, 11, 0, 0, Zona::ZONA));
        $this->como($this->ana)->patch(route('tareas-trabajo.avance', $cableado), ['estado' => 'completada', 'comentario' => 'Listo', 'horas' => '2'])->assertSessionHasNoErrors();
        $this->como($this->sara)->patch(route('tareas-trabajo.avance', $obra), ['estado' => 'completada', 'comentario' => 'Recibida'])->assertSessionHasNoErrors();
        $this->estado($this->sara, $p1, 'recepcion');
        $this->estado($this->sara, $p1, 'recibir');
        $this->assertSame(['cerrado', '29900.00'], [$p1->fresh()->estado->value, (string) $p1->fresh()->saldo_devuelto], 'Costo real 20,300; consume 20,100 porque el cable (Q 200) ya se descontó al comprarlo.');

        // ---- P2 (infraestructura nueva, fondos del institucional): presupuesto Q 100,000; Técnica del Sur Q 70,000.
        $p2 = $this->proyecto($this->admin, ['alcance' => 'nueva', 'modalidad' => 'externa', 'nombre' => 'Subestación de respaldo', 'supervisor_id' => $this->diego->id,
            'nueva_codigo' => 'SUB-1', 'nueva_nombre' => 'Subestación de respaldo', 'nueva_criticidad' => 'alta', 'contratista_id' => $this->sur->id, 'contrato' => 'CT-002']);
        $this->como($this->admin)->post(route('proyectos-infraestructura.presupuesto', $p2), ['presupuesto_anual_id' => $this->presupuesto->id, 'monto' => '100000'])->assertSessionHasNoErrors();
        $this->assertSame(50000000 - 10000000, $this->sinDistribuir());
        $this->estado($this->diego, $p2, 'planificar');
        $this->como($this->diego)->post(route('proyectos-infraestructura.contratistas.store', $p2), ['contratista_id' => $this->sur->id, 'contrato' => 'CT-002'])->assertSessionHasNoErrors();
        $sub = $this->tareaProyecto($this->diego, $p2, ['descripcion' => 'Construcción', 'ejecutor' => 'contratista', 'contratista_id' => $this->sur->id, 'costo_contratacion' => '70000']);
        $this->estado($this->diego, $p2, 'iniciar');
        $this->como($this->diego)->patch(route('tareas-trabajo.avance', $sub), ['estado' => 'completada', 'comentario' => 'Entregada'])->assertSessionHasNoErrors();
        $this->estado($this->diego, $p2, 'recepcion');
        $this->estado($this->admin, $p2, 'recibir');
        $this->assertSame('30000.00', (string) $p2->fresh()->saldo_devuelto);
        $this->assertSame(50000000 - 7000000, $this->sinDistribuir(), 'Vuelven Q 30,000 al institucional.');

        // ---- Reasignación DC → PL: se proponen 40,000; Sara aprueba 25,000; el Administrador ejecuta.
        $this->como($this->admin)->post(route('finanzas.proponer', $this->presupuesto), ['origen_infraestructura_id' => $this->dc->id,
            'destino_infraestructura_id' => $this->pl->id, 'monto' => '40000', 'motivo' => 'Refuerzo de la planta'])->assertSessionHasNoErrors();
        $r = ReasignacionPresupuesto::query()->sole();
        $this->como($this->pablo)->patch(route('finanzas.decidir', $r), ['monto_aprobado' => '40000'])->assertForbidden();
        $this->como($this->sara)->patch(route('finanzas.decidir', $r), ['monto_aprobado' => '25000', 'motivo_decision' => 'Solo puedo ceder una parte'])->assertSessionHasNoErrors();
        $this->como($this->admin)->post(route('finanzas.ejecutar', $r))->assertSessionHasNoErrors();

        // ================= Estado de cuenta =================
        // DC: 300,000 − 25,000 + 1,000 − 500 (compromiso) − ejecutado (500 compra + 1,500 + 3,000 + 4,000 de Norte en el correctivo
        // + 20,100 del proyecto, sin el cable ya comprado) = 246,400.
        $d = $this->cuenta($this->dc);
        $this->assertSame(['asignado' => 30000000, 'reasignado' => -2500000, 'comprometido' => 50000, 'ejecutado' => 2910000, 'ingresos' => 100000, 'disponible' => 24640000], $d);
        $p = $this->cuenta($this->pl);
        $this->assertSame([20000000, 2500000, 0, 0, 22500000], [$p['asignado'], $p['reasignado'], $p['comprometido'], $p['ejecutado'], $p['disponible']]);

        // Finanzas y Presupuesto muestran lo mismo; cada Supervisor solo lo suyo; el Operador no entra.
        $fin = $this->como($this->admin)->get(route('finanzas.index'))->assertOk();
        $this->assertSame([24640000, 22500000, 43000000], [$fin->viewData('cuentas')[$this->dc->id]['disponible'], $fin->viewData('cuentas')[$this->pl->id]['disponible'], $fin->viewData('sinDistribuir')]);
        $fin->assertSee('Q 246,400.00')->assertSee('Q 225,000.00')->assertSee('Q 430,000.00');
        $this->como($this->pablo)->get(route('finanzas.index'))->assertOk()->assertSee('data-cuenta="PL-1"', false)->assertDontSee('data-cuenta="DC-1"', false);
        $this->como($this->ana)->get(route('finanzas.index'))->assertForbidden();
        $show = $this->como($this->admin)->get(route('presupuestos-anuales.show', $this->presupuesto))->assertOk();
        $this->assertSame(43000000, $show->viewData('noDistribuido'));
        $this->assertSame([24640000, 22500000], $show->viewData('balances')->map(fn ($b) => $b['disponible'])->all());
        $this->assertSame([$correctivo->codigo.' · '.$correctivo->nombre, 850000], [$show->viewData('mayoresMantenimientos')[0]['etiqueta'], $show->viewData('mayoresMantenimientos')[0]['valor']]);
        $show->assertSee($p1->codigo)->assertSee($p2->codigo);
        $this->como($this->pablo)->get(route('presupuestos-anuales.show', $this->presupuesto))->assertOk()->assertDontSee($p1->codigo);

        // ================= Contabilidad y reportes =================
        // Costo de operación de marzo: correctivo (750 + 4,000 + 4,500) + P1 (20,000 + 200 + 100) + P2 (70,000) = 99,550.
        $mes = ['desde' => '2026-03-01', 'hasta' => '2026-03-31'];
        $conta = $this->como($this->admin)->get(route('contabilidad.index', $mes))->assertOk();
        $this->assertSame(9955000, $conta->viewData('directoTotal'));
        $dcConta = collect($conta->viewData('porInfraestructura'))->keyBy('id')[$this->dc->id]['conceptos'];
        $this->assertSame([85000, 2400000, 20000, 450000, 50000], [$dcConta['mano_obra'], $dcConta['contratacion'], $dcConta['materiales'], $dcConta['otros'], $dcConta['compras']]);
        $g = $this->totales('gastos');
        $this->assertSame(['850.00', '94000.00', '200.00', '4500.00', '99550.00'], [$g['Mano de obra interna'], $g['Contratación externa'], $g['Materiales'], $g['Otros costos'], $g['Costo de operación']]);
        $this->assertSame('20300.00', $this->totales('gastos', ['proyecto' => $p1->id])['Costo de operación']);
        $this->assertSame('9250.00', $this->totales('gastos', ['tipo_mantenimiento' => 'correctivo'])['Costo de operación']);
        // Sueldos: Ana 16 h (4 + 10 + 2) con las 2 h extra aprobadas: Q 850.
        $s = $this->totales('sueldos', ['persona' => $this->ana->id]);
        $this->assertSame(['16.000', '850.00'], [$s['Horas'], $s['Gasto en sueldos']]);
        $sueldos = $this->como($this->admin)->get(route('contabilidad.sueldos', ['agrupacion' => 'mes'] + $mes))->assertOk();
        $filaAna = $sueldos->viewData('resumenSueldos')->firstWhere('nombre', 'Ana Operadora');
        $this->assertSame([16.0, 85000, 2.0], [(float) $filaAna['horas_aplicadas'], (int) $filaAna['costo_aplicado'], (float) $filaAna['horas_extra']], 'Sueldos de Contabilidad: tiempo aplicado y horas extra de Ana.');
        $this->como($this->sara)->get(route('contabilidad.horas-extra', $mes))->assertOk()->assertSee('Ana Operadora')->assertSee('Aprobada');
        // Proyectos: presupuesto, costo y saldo de cada uno.
        $fp = collect($this->filas('proyectos'))->keyBy('codigo');
        $this->assertSame(['50000.00', '20300.00', '29700.00'], [$fp[$p1->codigo]['presupuesto'], $fp[$p1->codigo]['costo'], $fp[$p1->codigo]['saldo']]);
        $this->assertSame(['100000.00', '70000.00', '30000.00'], [$fp[$p2->codigo]['presupuesto'], $fp[$p2->codigo]['costo'], $fp[$p2->codigo]['saldo']]);
        // Descargas: resumen XLSX, sueldos XLSX/PDF y horas extra con la misma información.
        $this->como($this->admin)->get(route('contabilidad.descargar', ['vista' => 'resumen'] + $mes))->assertOk();
        $pdf = $this->como($this->admin)->get(route('contabilidad.descargar-sueldos-pdf', ['agrupacion' => 'mes'] + $mes))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $textoPdf = str_replace(' ', '', $this->textoPdf($pdf->getContent()));
        foreach (['Ana Operadora', 'Q 8,800.00', 'Q 850.00', 'Q 150.00', 'Q 8,950.00'] as $texto) {
            $this->assertStringContainsString($texto, $textoPdf, 'PDF de Sueldos: sueldo del período, tiempo aplicado, horas extra y total pagado.');
        }
        $this->como($this->sara)->get(route('contabilidad.horas-extra.descargar', ['formato' => 'xlsx'] + $mes))->assertOk();
        $gx = $this->leerXlsx($this->como($this->admin)->get(route('reportes.exportar', ['reporte' => 'gastos', 'formato' => 'xlsx'] + $mes))->assertOk()->getContent());
        $col = array_search('Total', $this->encabezadosXlsx($gx), true);
        $this->assertSame(9955000, (int) round(array_sum(array_map(fn ($f) => (float) $f[$col], $this->datosXlsx($gx))) * 100));
        // Alcance: Pablo no ve los costos del centro de datos; Ana no entra a Contabilidad.
        $this->assertSame(0, $this->como($this->pablo)->get(route('contabilidad.index', $mes))->viewData('directoTotal'));
        $this->como($this->ana)->get(route('contabilidad.index'))->assertForbidden();

        // ================= Cierre anual =================
        $this->como($this->sara)->post(route('finanzas.cierre', $this->presupuesto))->assertForbidden();
        $this->como($this->admin)->post(route('finanzas.cierre', $this->presupuesto))->assertSessionHasNoErrors();
        $this->assertSame('en_cierre', $this->presupuesto->fresh()->estado);
        $this->como($this->admin)->post(route('finanzas.distribuir', $this->presupuesto), ['infraestructura_id' => $this->dc->id, 'monto' => '1'])->assertSessionHasErrors('presupuesto');
        $this->como($this->admin)->post(route('finanzas.cierre', $this->presupuesto))->assertSessionHasNoErrors();
        $this->assertSame('cerrado', $this->presupuesto->fresh()->estado);
        $devuelto = AsignacionPresupuestoInfraestructura::query()->pluck('saldo_devuelto', 'infraestructura_id');
        $this->assertSame(['246400.00', '225000.00'], [(string) $devuelto[$this->dc->id], (string) $devuelto[$this->pl->id]], 'Cada infraestructura devuelve su disponible.');
        $this->como($this->admin)->get(route('finanzas.index'))->assertOk()->assertSee('data-ejercicio="cerrado"', false);
    }
}
