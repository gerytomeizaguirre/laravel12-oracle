<?php

namespace Tests\Feature\Adquisiciones;

use App\Enums\EstadoFacturaCompra;
use App\Enums\EstadoOrdenCompra;
use App\Enums\TipoMovimientoPresupuesto;
use App\Models\Area;
use App\Models\CotizacionCompra;
use App\Models\FacturaCompra;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\OrdenCompra;
use App\Models\PresupuestoAnual;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\ReclamoProveedor;
use App\Models\SolicitudCompra;
use App\Models\User;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Inventario\Cantidades;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Adquisiciones, etapa 2 (docs/ADQUISICIONES_ETAPA2.md): cotizaciones, adjudicación D-33, facturas y pagos (pagar no
 * crea un segundo gasto), lotes en la recepción e informe M11 de compras.
 */
class AdquisicionesEtapa2Test extends TestCase
{
    use ContextoActivos, ContextoInfraestructura, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $carlos;

    private User $operador;

    private User $auditor;

    private User $ajeno;

    private User $financiero;

    private InfraestructuraCritica $infra;

    private Mantenimiento $mantenimiento;

    private Area $areaA;

    private Area $areaB;

    private Proceso $elec;

    private Proceso $hidro;

    private Moneda $gtq;

    private Proveedor $proveedor;

    private Material $filtro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        [$this->areaA, $this->areaB] = [Area::factory()->create(['nombre' => 'Área A']), Area::factory()->create(['nombre' => 'Área B'])];
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Eléctrico', 'area_id' => $this->areaA->id]);
        $this->hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $this->areaB->id]);
        $this->laura = $this->crearSupervisor(['name' => 'Laura', 'area_id' => $this->areaA->id]);
        $this->carlos = User::factory()->rol('supervisor')->create(['name' => 'Carlos', 'area_id' => $this->areaA->id]);
        $this->areaA->supervisores()->attach([$this->laura->id, $this->carlos->id]);
        $this->infra = $this->crearInfraestructura($this->laura, ['area_id' => $this->areaA->id]);
        $this->operador = $this->crearOperador($this->infra, ['area_id' => $this->areaA->id]);
        $this->auditor = User::factory()->rol('auditor')->create();
        foreach ([$this->laura, $this->carlos, $this->operador, $this->auditor] as $u) {
            $this->elec->usuarios()->attach($u, ['activo' => true]);
        }
        $this->ajeno = User::factory()->rol('supervisor')->create(['area_id' => $this->areaB->id]);
        $this->areaB->supervisores()->attach($this->ajeno->id);
        $this->hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
        $this->financiero = $this->crearSupervisor(['name' => 'Finanzas', 'supervisor_financiero' => true]);
        $this->gtq = new Moneda;
        $this->gtq->forceFill(['codigo' => 'GTQ', 'nombre' => 'Quetzal', 'activo' => true, 'creado_por_id' => $this->admin->id])->save();

        // Presupuesto anual 2026: 100 000; 40 000 asignados a la infraestructura.
        $this->actingAs($this->financiero)->post(route('presupuestos-anuales.store'), ['anio' => 2026, 'moneda_id' => $this->gtq->id, 'monto_total' => '100000'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->financiero)->post(route('finanzas.distribuir', PresupuestoAnual::query()->firstOrFail()),
            ['infraestructura_id' => $this->infra->id, 'monto' => '40000'])->assertSessionHasNoErrors();

        $activo = $this->activo($this->elec, $this->tipo([$this->elec]), ['infraestructura_id' => $this->infra->id]);
        $this->mantenimiento = new Mantenimiento;
        $this->mantenimiento->forceFill(['activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'Revisión de filtros',
            'periodicidad' => 'unica', 'fecha_programada' => '2026-03-02', 'supervisor_id' => $this->laura->id,
            'responsable_id' => $this->operador->id, 'estado' => 'en_ejecucion', 'creado_por_id' => $this->laura->id])->save();
        $this->assertTrue($this->operador->can('view', $this->mantenimiento));

        $this->proveedor = $this->proveedorHomologado($this->areaA, $this->elec, 'Suministros Eléctricos Demo');
        $this->filtro = new Material;
        $this->filtro->forceFill(['codigo' => 'FIL-01', 'nombre' => 'Filtro de combustible', 'unidad' => 'unidades',
            'area_id' => $this->areaA->id, 'proceso_id' => $this->elec->id, 'infraestructura_id' => $this->infra->id,
            'moneda_id' => $this->gtq->id, 'existencia' => '0.000', 'activo' => true, 'version' => 1,
            'token_envio' => (string) Str::uuid(), 'creado_por_id' => $this->laura->id])->save();
        $this->flushSession();
    }

    private function proveedorHomologado(?Area $area, ?Proceso $proceso, string $razon): Proveedor
    {
        $p = new Proveedor;
        $p->forceFill(['razon_social' => $razon, 'razon_clave' => mb_strtolower($razon), 'contacto_comercial' => 'Contacto', 'correo' => 'demo@example.test',
            'telefono' => '0000-0000', 'token_envio' => (string) Str::uuid(), 'creado_por_id' => $this->admin->id, 'activo' => true, 'version' => 1,
            'tipo' => 'empresa', 'activo' => $area !== null])->save();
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

    private function solicitar(User $actor, array $cambios = []): SolicitudCompra
    {
        $this->como($actor)->post(route('solicitudes-compra.store'), $cambios + [
            'origen_tipo' => 'mantenimiento', 'origen_id' => $this->mantenimiento->id,
            'justificacion' => 'Reponer filtros y comprar servicio de calibración.',
            'lineas' => [
                ['material_id' => $this->filtro->id, 'cantidad' => '10'],
                ['descripcion' => 'Calibración de analizador de redes', 'unidad' => 'servicio', 'cantidad' => '1'],
                ['material_id' => '', 'descripcion' => '', 'unidad' => '', 'cantidad' => ''],
            ],
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors()->assertRedirect();

        return SolicitudCompra::query()->latest('id')->firstOrFail();
    }

    private function aprobada(): SolicitudCompra
    {
        $s = $this->solicitar($this->operador);
        $this->como($this->laura)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'aprobar'])->assertSessionHasNoErrors();

        return $s->fresh('lineas');
    }

    private function emitir(SolicitudCompra $s, User $actor, array $cambios = [])
    {
        [$l1, $l2] = [$s->lineas[0], $s->lineas[1]];

        return $this->como($actor)->post(route('ordenes-compra.store', $s), $cambios + [
            'proveedor_id' => $this->proveedor->id, 'fecha_entrega' => '2026-03-10', 'condiciones' => 'Entrega en bodega eléctrica.',
            'precios' => [$l1->id => '150', $l2->id => '2500.50'], 'token_envio' => (string) Str::uuid(),
        ]);
    }

    private function balanceA(): array
    {
        return app(EstadoCuentaInfraestructura::class)->calcular(PresupuestoAnual::query()->firstOrFail(), $this->infra->id);
    }

    private function cotizar(SolicitudCompra $s, User $actor, Proveedor $proveedor, array $precios, array $cambios = [])
    {
        [$l1, $l2] = [$s->lineas[0], $s->lineas[1]];

        return $this->como($actor)->post(route('cotizaciones-compra.store', $s), $cambios + [
            'proveedor_id' => $proveedor->id, 'validez' => '2026-03-20', 'plazo_entrega_dias' => '5',
            'precios' => [$l1->id => $precios[0], $l2->id => $precios[1]], 'token_envio' => (string) Str::uuid(),
        ]);
    }

    /** Orden de un solo servicio por 700, recibida completa: gasto 700. */
    private function ordenRecibida700(): OrdenCompra
    {
        $s = $this->solicitar($this->operador, ['lineas' => [['descripcion' => 'Mantenimiento de tablero', 'unidad' => 'servicio', 'cantidad' => '1']]]);
        $this->como($this->laura)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'aprobar'])->assertSessionHasNoErrors();
        $linea = $s->fresh('lineas')->lineas[0];
        $this->como($this->laura)->post(route('ordenes-compra.store', $s), ['proveedor_id' => $this->proveedor->id, 'fecha_entrega' => '2026-03-10',
            'precios' => [$linea->id => '700'], 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $orden = OrdenCompra::query()->with('lineas')->latest('id')->firstOrFail();
        $this->como($this->laura)->post(route('ordenes-compra.recibir', $orden), ['cantidades' => [$orden->lineas[0]->id => '1'], 'conforme' => '1',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

        return $orden->fresh();
    }

    public function test_cotizaciones_y_adjudicacion_d33(): void
    {
        config(['compras.umbral_cotizaciones' => '3000.00', 'compras.minimo_cotizaciones' => 3]);
        $otro = $this->proveedorHomologado($this->areaA, $this->elec, 'Electro Andina Demo');
        $noHomologado = $this->proveedorHomologado(null, null, 'Hidro Sur Demo');
        $s = $this->aprobada();

        $this->cotizar($s, $this->operador, $this->proveedor, ['150', '2500'])->assertForbidden();
        $this->cotizar($s, $this->ajeno, $this->proveedor, ['150', '2500'])->assertForbidden();
        $this->cotizar($s, $this->laura, $noHomologado, ['150', '2500'])->assertSessionHasErrors('proveedor_id', null, 'cotizacion');
        $this->cotizar($s, $this->laura, $this->proveedor, ['140', '2500'])->assertSessionHasNoErrors(); // 3900
        $this->cotizar($s, $this->laura, $this->proveedor, ['100', '2500'])->assertSessionHasErrors('proveedor_id', null, 'cotizacion');
        $this->cotizar($s, $this->laura, $otro, ['160', '2600'])->assertSessionHasNoErrors(); // 4200
        [$barata, $cara] = [CotizacionCompra::query()->where('proveedor_id', $this->proveedor->id)->firstOrFail(),
            CotizacionCompra::query()->where('proveedor_id', $otro->id)->firstOrFail()];
        $this->assertSame('3900.00', (string) $barata->total);

        // Desde el umbral: sin cotización no se emite; con menos del mínimo tampoco.
        $this->emitir($s, $this->laura)->assertSessionHasErrors('cotizacion_id');
        $this->emitir($s, $this->laura, ['cotizacion_id' => $barata->id])->assertSessionHasErrors('cotizacion_id');
        config(['compras.minimo_cotizaciones' => 2]);
        // La que no es de menor total exige motivo.
        $this->emitir($s, $this->laura, ['cotizacion_id' => $cara->id])->assertSessionHasErrors('motivo_adjudicacion');
        $this->emitir($s, $this->laura, ['cotizacion_id' => $cara->id, 'motivo_adjudicacion' => 'Plazo y garantía mejores en la visita técnica.'])
            ->assertSessionHasNoErrors();
        $orden = OrdenCompra::query()->firstOrFail();
        $this->assertSame((int) $otro->id, (int) $orden->proveedor_id);
        $this->assertSame((int) $cara->id, (int) $orden->cotizacion_compra_id);
        $this->assertSame('4200.00', (string) $orden->total); // precios de la cotización, no los del formulario

        // Las cotizaciones son privadas: el Administrador y el Operador no las ven.
        $this->como($this->laura)->get(route('solicitudes-compra.show', $s))->assertOk()->assertSee($barata->codigo);
        $this->como($this->admin)->get(route('solicitudes-compra.show', $s))->assertOk()->assertDontSee($barata->codigo);
        $this->como($this->operador)->get(route('solicitudes-compra.show', $s))->assertOk()->assertDontSee($barata->codigo);
    }

    public function test_bajo_el_umbral_la_cotizacion_es_opcional_y_se_puede_descartar(): void
    {
        $s = $this->aprobada();
        $this->cotizar($s, $this->laura, $this->proveedor, ['140', '2500'])->assertSessionHasNoErrors();
        $c = CotizacionCompra::query()->firstOrFail();
        $this->como($this->laura)->post(route('cotizaciones-compra.descartar', $c), ['motivo_descarte' => 'corto'])->assertSessionHasErrors('motivo_descarte', null, 'descarte');
        $this->como($this->laura)->post(route('cotizaciones-compra.descartar', $c), ['motivo_descarte' => 'Precio desactualizado por el proveedor'])
            ->assertSessionHasNoErrors();
        $this->emitir($s, $this->laura, ['cotizacion_id' => $c->id])->assertSessionHasErrors('cotizacion_id');
        $this->emitir($s, $this->laura)->assertSessionHasNoErrors();
        $this->assertNull(OrdenCompra::query()->firstOrFail()->cotizacion_compra_id);
    }

    public function test_factura_y_pagos_400_mas_300_no_crean_segundo_gasto(): void
    {
        $orden = $this->ordenRecibida700();
        $this->assertSame(70000, $this->balanceA()['ejecutado']);
        $gastos = fn () => MovimientoPresupuesto::query()->where('orden_compra_id', $orden->id)->where('tipo', TipoMovimientoPresupuesto::Gasto)->count();
        $this->assertSame(1, $gastos());

        $factura = fn (array $c = []) => $this->como($this->laura)->post(route('facturas-compra.store', $orden), $c + [
            'numero' => 'A-001 0001', 'fecha_emision' => '2026-03-02', 'importe' => '700', 'token_envio' => (string) Str::uuid()]);
        $this->como($this->operador)->post(route('facturas-compra.store', $orden), ['numero' => 'X', 'fecha_emision' => '2026-03-02', 'importe' => '1',
            'token_envio' => (string) Str::uuid()])->assertForbidden();
        $factura(['importe' => '700.01'])->assertSessionHasErrors('importe', null, 'factura');
        $factura(['fecha_emision' => '2026-03-03'])->assertSessionHasErrors('fecha_emision', null, 'factura');
        $factura()->assertSessionHasNoErrors();
        $f = FacturaCompra::query()->firstOrFail();
        $this->assertSame('A-0010001', $f->numero_clave);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->financiero->id, 'type' => 'compra.factura']);
        // Nada más por facturar; el mismo número no se repite para el proveedor.
        $factura(['numero' => 'B-1', 'importe' => '1'])->assertSessionHasErrors('importe', null, 'factura');

        $pagar = fn (User $u, string $importe) => $this->como($u)->post(route('facturas-compra.pagar', $f), [
            'fecha' => '2026-03-02', 'importe' => $importe, 'referencia' => 'Transferencia '.$importe, 'token_envio' => (string) Str::uuid()]);
        // Versión reducida: el pago lo confirma por separado el Supervisor financiero.
        $pagar($this->laura, '400')->assertForbidden(); // registró la factura
        $pagar($this->carlos, '400')->assertForbidden(); // Supervisor sin infraestructura, no financiero
        $this->como($this->financiero)->get(route('ordenes-compra.show', $orden))->assertOk()->assertSee('Registrar pago');
        $pagar($this->financiero, '400')->assertSessionHasNoErrors();
        $pagar($this->financiero, '300.01')->assertSessionHasErrors('importe', null, 'pago-'.$f->id);
        $this->assertSame(EstadoFacturaCompra::Registrada, $f->fresh()->estado);
        $pagar($this->financiero, '300')->assertSessionHasNoErrors();
        $f = $f->fresh('pagos');
        $this->assertSame(EstadoFacturaCompra::Pagada, $f->estado);
        $this->assertSame('700.00', $f->pagado());
        $this->assertSame('0.00', $f->saldo());
        // Costo 700, saldo 0 y un solo gasto en el presupuesto.
        $this->assertSame(1, $gastos());
        $this->assertSame(70000, $this->balanceA()['ejecutado']);
        $pagar($this->financiero, '1')->assertForbidden();
        $this->como($this->carlos)->post(route('facturas-compra.anular', $f), ['motivo_anulacion' => 'No debería poder anularse'])->assertForbidden();

        $this->como($this->laura)->get(route('ordenes-compra.show', $orden))->assertOk()->assertSee('Facturas y pagos')->assertSee('A-001 0001');
        $this->como($this->admin)->get(route('ordenes-compra.show', $orden))->assertOk()->assertDontSee('Facturas y pagos');
        $this->como($this->laura)->get(route('reportes.index', ['reporte' => 'compras']))->assertOk()->assertSee($orden->codigo)->assertSee('Por pagar');
        $this->como($this->admin)->get(route('reportes.index', ['reporte' => 'compras']))->assertOk()->assertSee($orden->codigo)->assertDontSee('Por pagar');
        foreach (['pdf', 'xlsx'] as $formato) {
            $this->como($this->laura)->get(route('reportes.exportar', ['reporte' => 'compras', 'formato' => $formato]))->assertOk();
        }
    }

    public function test_no_se_factura_sin_recepcion_y_la_factura_sin_pagos_se_anula(): void
    {
        $s = $this->aprobada();
        $this->emitir($s, $this->laura)->assertSessionHasNoErrors();
        $orden = OrdenCompra::query()->firstOrFail();
        $this->como($this->laura)->post(route('facturas-compra.store', $orden), ['numero' => 'F-1', 'fecha_emision' => '2026-03-02', 'importe' => '10',
            'token_envio' => (string) Str::uuid()])->assertForbidden();

        $orden700 = $this->ordenRecibida700();
        $this->como($this->laura)->post(route('facturas-compra.store', $orden700), ['numero' => 'F-1', 'fecha_emision' => '2026-03-02', 'importe' => '700',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $f = FacturaCompra::query()->firstOrFail();
        $this->como($this->laura)->post(route('facturas-compra.anular', $f), ['motivo_anulacion' => 'Factura emitida con datos erróneos'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoFacturaCompra::Anulada, $f->fresh()->estado);
        // Anulada, su importe vuelve a quedar por facturar (con otro número).
        $this->como($this->laura)->post(route('facturas-compra.store', $orden700), ['numero' => 'F-2', 'fecha_emision' => '2026-03-02', 'importe' => '700',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
    }

    public function test_recepcion_de_material_con_lotes_exige_lote(): void
    {
        $this->como($this->laura)->post(route('materiales.store'), ['codigo' => 'REA-01', 'nombre' => 'Reactivo', 'unidad' => 'litros',
            'area_id' => $this->areaA->id, 'proceso_id' => $this->elec->id, 'infraestructura_id' => $this->infra->id,
            'controla_lotes' => '1', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $reactivo = Material::query()->where('codigo', 'REA-01')->firstOrFail();
        $s = $this->solicitar($this->operador, ['lineas' => [['material_id' => $reactivo->id, 'cantidad' => '4']]]);
        $this->como($this->laura)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'aprobar'])->assertSessionHasNoErrors();
        $linea = $s->fresh('lineas')->lineas[0];
        $this->como($this->laura)->post(route('ordenes-compra.store', $s), ['proveedor_id' => $this->proveedor->id, 'fecha_entrega' => '2026-03-10',
            'precios' => [$linea->id => '25'], 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $orden = OrdenCompra::query()->with('lineas')->latest('id')->firstOrFail();
        $id = $orden->lineas[0]->id;

        $this->como($this->laura)->post(route('ordenes-compra.recibir', $orden), ['cantidades' => [$id => '4'], 'conforme' => '1',
            'token_envio' => (string) Str::uuid()])->assertSessionHasErrors("lotes.{$id}", null, 'recepcion');
        $this->assertSame(EstadoOrdenCompra::Emitida, $orden->fresh()->estado);
        $this->como($this->laura)->post(route('ordenes-compra.recibir', $orden), ['cantidades' => [$id => '4'], 'lotes' => [$id => 'lt-2026'],
            'vences' => [$id => '2026-09-30'], 'conforme' => '1', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(['LT-2026' => '4.000'], $reactivo->fresh()->lotes->mapWithKeys(fn ($l) => [$l->lote => (string) Cantidades::de($l->existencia)])->all());
    }

    /** Versión reducida, etapa 5: orden con una línea de material sin lotes, emitida por Carlos. */
    private function ordenDeMaterial(string $cantidad, string $precio): OrdenCompra
    {
        $material = Material::query()->where('codigo', 'FIL-01')->first();
        if ($material === null) {
            $this->como($this->laura)->post(route('materiales.store'), ['codigo' => 'FIL-01', 'nombre' => 'Filtro de aire', 'unidad' => 'unidades',
                'area_id' => $this->areaA->id, 'proceso_id' => $this->elec->id, 'infraestructura_id' => $this->infra->id,
                'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
            $material = Material::query()->where('codigo', 'FIL-01')->firstOrFail();
        }
        $s = $this->solicitar($this->operador, ['lineas' => [['material_id' => $material->id, 'cantidad' => $cantidad]]]);
        $this->como($this->laura)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'aprobar'])->assertSessionHasNoErrors();
        $linea = $s->fresh('lineas')->lineas[0];
        $this->como($this->laura)->post(route('ordenes-compra.store', $s), ['proveedor_id' => $this->proveedor->id, 'fecha_entrega' => '2026-03-10',
            'precios' => [$linea->id => $precio], 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

        return OrdenCompra::query()->with('lineas')->latest('id')->firstOrFail();
    }

    public function test_compra_de_100_con_70_conformes_5_defectuosos_25_pendientes_y_reclamo_con_sustitucion(): void
    {
        $orden = $this->ordenDeMaterial('100', '2');
        $id = $orden->lineas[0]->id;
        $material = Material::query()->where('codigo', 'FIL-01')->firstOrFail();
        $recibir = fn (array $datos) => $this->como($this->laura)->post(route('ordenes-compra.recibir', $orden), $datos + ['token_envio' => (string) Str::uuid()]);

        // Lo defectuoso exige describirlo y no puede superar lo pendiente junto con lo conforme.
        $recibir(['cantidades' => [$id => '70'], 'defectuosas' => [$id => '5']])->assertSessionHasErrors('observaciones', null, 'recepcion');
        $recibir(['cantidades' => [$id => '96'], 'defectuosas' => [$id => '5'], 'observaciones' => 'Filtros con la malla rota'])->assertSessionHasErrors("cantidades.{$id}", null, 'recepcion');
        $recibir(['cantidades' => [$id => '70'], 'defectuosas' => [$id => '5'], 'observaciones' => 'Filtros con la malla rota'])->assertSessionHasNoErrors();
        $orden->refresh();
        $linea = $orden->lineas()->firstOrFail();
        $this->assertSame([EstadoOrdenCompra::RecibidaParcial, '70.000', '5.000', '25.000'],
            [$orden->estado, (string) Cantidades::de($linea->cantidad_recibida), (string) Cantidades::de($linea->cantidad_defectuosa), (string) Cantidades::de($linea->pendiente())]);
        // Lo defectuoso nunca entra al inventario ni al gasto.
        $this->assertSame('70.000', (string) Cantidades::de($material->fresh()->existencia));
        $this->assertSame(14000, $this->balanceA()['ejecutado']);
        $reclamo = ReclamoProveedor::query()->sole();
        $this->assertSame(['abierto', '5.000', $this->proveedor->id, $orden->id], [$reclamo->estado->value, (string) Cantidades::de($reclamo->cantidad),
            (int) $reclamo->proveedor_id, (int) $reclamo->orden_compra_id]);
        $this->como($this->laura)->get(route('ordenes-compra.show', $orden))->assertOk()->assertSee($reclamo->codigo);

        // Flujo del reclamo: envío, sustitución (ingresa al inventario y al gasto) y cierre.
        $this->como($this->operador)->post(route('reclamos.enviar', $reclamo))->assertForbidden();
        $this->como($this->ajeno)->post(route('reclamos.enviar', $reclamo))->assertForbidden();
        $this->como($this->laura)->post(route('reclamos.enviar', $reclamo))->assertSessionHasNoErrors();
        $this->como($this->laura)->post(route('reclamos.responder', $reclamo), ['respuesta' => 'sustitucion', 'cantidad' => '6'])->assertSessionHasErrors('cantidad');
        $this->como($this->laura)->post(route('reclamos.responder', $reclamo), ['respuesta' => 'sustitucion', 'cantidad' => '5'])->assertSessionHasNoErrors();
        $this->assertSame(['sustitucion_recibida', '75.000', '25.000'], [$reclamo->fresh()->estado->value, (string) Cantidades::de($material->fresh()->existencia),
            (string) Cantidades::de($linea->fresh()->pendiente())]);
        $this->assertSame(15000, $this->balanceA()['ejecutado']);
        $this->como($this->laura)->post(route('reclamos.cerrar', $reclamo))->assertSessionHasNoErrors();
        $this->assertSame('cerrado', $reclamo->fresh()->estado->value);

        // Las 25 pendientes completan la orden y liquidan el compromiso (2 × 100 = 200).
        $recibir(['cantidades' => [$id => '25'], 'conforme' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([EstadoOrdenCompra::Recibida, '100.000'], [$orden->fresh()->estado, (string) Cantidades::de($material->fresh()->existencia)]);
        $this->assertSame(20000, $this->balanceA()['ejecutado']);
    }

    public function test_reclamo_con_reembolso_lo_confirma_el_supervisor_financiero(): void
    {
        $orden = $this->ordenDeMaterial('10', '3');
        $id = $orden->lineas[0]->id;
        $this->como($this->laura)->post(route('ordenes-compra.recibir', $orden), ['cantidades' => [$id => '8'], 'defectuosas' => [$id => '2'],
            'observaciones' => 'Dos filtros deformados', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $reclamo = ReclamoProveedor::query()->sole();
        $this->como($this->laura)->post(route('reclamos.enviar', $reclamo))->assertSessionHasNoErrors();
        $this->como($this->laura)->post(route('reclamos.responder', $reclamo), ['respuesta' => 'reembolso'])->assertSessionHasErrors('importe');
        $this->como($this->laura)->post(route('reclamos.responder', $reclamo), ['respuesta' => 'reembolso', 'importe' => '6'])->assertSessionHasNoErrors();
        $this->assertSame('reembolso_pendiente', $reclamo->fresh()->estado->value);
        $this->como($this->laura)->post(route('reclamos.cerrar', $reclamo))->assertSessionHasErrors('reclamo');
        $this->como($this->laura)->post(route('reclamos.confirmar', $reclamo))->assertForbidden();
        $this->como($this->financiero)->get(route('reclamos.show', $reclamo))->assertOk()->assertSee('data-confirmar-reembolso', false);
        $this->como($this->financiero)->post(route('reclamos.confirmar', $reclamo))->assertSessionHasNoErrors();
        $this->como($this->laura)->post(route('reclamos.cerrar', $reclamo))->assertSessionHasNoErrors();
        $this->assertSame('cerrado', $reclamo->fresh()->estado->value);
        // Sin sustitución, lo defectuoso no queda pendiente: la orden se cierra incompleta con autorización del Supervisor.
        $this->assertSame(EstadoOrdenCompra::RecibidaParcial, $orden->fresh()->estado);
        $this->assertSame('0.000', (string) Cantidades::de($orden->lineas()->firstOrFail()->pendiente()));
    }
}
