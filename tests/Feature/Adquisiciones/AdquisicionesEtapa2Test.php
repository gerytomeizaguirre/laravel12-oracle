<?php

namespace Tests\Feature\Adquisiciones;

use App\Enums\EstadoFacturaCompra;
use App\Enums\EstadoOrdenCompra;
use App\Enums\TipoMovimientoPresupuesto;
use App\Models\CotizacionCompra;
use App\Models\FacturaCompra;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\OrdenCompra;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\SolicitudCompra;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Inventario\Cantidades;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Adquisiciones, etapa 2 (docs/ADQUISICIONES_ETAPA2.md): cotizaciones, adjudicación D-33, facturas y pagos (pagar no
 * crea un segundo gasto), lotes en la recepción e informe M11 de compras.
 */
class AdquisicionesEtapa2Test extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $carlos;

    private User $operador;

    private User $ajeno;

    /** Segunda Supervisora de la infraestructura: confirma los pagos que registra Laura. */
    private User $marta;

    private InfraestructuraCritica $infra;

    private Mantenimiento $mantenimiento;

    private Moneda $gtq;

    private Proveedor $proveedor;

    private Material $filtro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        // Laura y Marta supervisan la infraestructura; Carlos es Supervisor sin infraestructura.
        $this->laura = $this->crearSupervisor(['name' => 'Laura']);
        $this->marta = $this->crearSupervisor(['name' => 'Marta']);
        $this->carlos = $this->crearSupervisor(['name' => 'Carlos']);
        $this->infra = $this->crearInfraestructura($this->laura, [], $this->marta);
        $this->operador = $this->crearOperador($this->infra);
        $this->ajeno = $this->crearSupervisor();
        $this->crearInfraestructura($this->ajeno);
        $this->gtq = new Moneda;
        $this->gtq->forceFill(['codigo' => 'GTQ', 'nombre' => 'Quetzal', 'activo' => true, 'creado_por_id' => $this->admin->id])->save();

        // Presupuesto anual 2026: 100 000; el Administrador asigna 40 000 a la infraestructura.
        $this->actingAs($this->admin)->post(route('presupuestos-anuales.store'), ['anio' => 2026, 'moneda_id' => $this->gtq->id, 'monto_total' => '100000'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('finanzas.distribuir', PresupuestoAnual::query()->firstOrFail()),
            ['infraestructura_id' => $this->infra->id, 'monto' => '40000'])->assertSessionHasNoErrors();

        $activo = $this->crearActivo($this->infra);
        $this->mantenimiento = new Mantenimiento;
        $this->mantenimiento->forceFill(['activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'Revisión de filtros',
            'periodicidad' => 'unica', 'fecha_programada' => '2026-03-02', 'supervisor_id' => $this->laura->id,
            'responsable_id' => $this->laura->id, 'estado' => 'en_ejecucion', 'creado_por_id' => $this->laura->id])->save();
        (new TareaTrabajo)->forceFill(['mantenimiento_id' => $this->mantenimiento->id, 'descripcion' => 'Cambiar filtros', 'responsable_id' => $this->operador->id,
            'fecha_prevista' => '2026-03-02', 'estado' => 'en_progreso', 'creado_por_id' => $this->laura->id])->save();
        $this->assertTrue($this->operador->can('view', $this->mantenimiento));

        $this->proveedor = $this->proveedorHomologado(true, 'Suministros Eléctricos Demo');
        $this->filtro = new Material;
        $this->filtro->forceFill(['codigo' => 'FIL-01', 'nombre' => 'Filtro de combustible', 'unidad' => 'unidades',
            'infraestructura_id' => $this->infra->id,
            'moneda_id' => $this->gtq->id, 'existencia' => '0.000', 'activo' => true, 'version' => 1,
            'token_envio' => (string) Str::uuid(), 'creado_por_id' => $this->laura->id])->save();
        $this->flushSession();
    }

    private function proveedorHomologado(bool $activo, string $razon): Proveedor
    {
        $p = new Proveedor;
        $p->forceFill(['razon_social' => $razon, 'razon_clave' => mb_strtolower($razon), 'contacto_comercial' => 'Contacto', 'correo' => 'demo@example.test',
            'telefono' => '0000-0000', 'token_envio' => (string) Str::uuid(), 'creado_por_id' => $this->admin->id, 'activo' => true, 'version' => 1,
            'tipo' => 'empresa', 'activo' => $activo])->save();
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
        $otro = $this->proveedorHomologado(true, 'Electro Andina Demo');
        $noHomologado = $this->proveedorHomologado(false, 'Hidro Sur Demo');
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

        // Las cotizaciones tienen importes: las ven quienes ven costos (Supervisores y Administrador), no el Operador.
        $this->como($this->laura)->get(route('solicitudes-compra.show', $s))->assertOk()->assertSee($barata->codigo);
        $this->como($this->admin)->get(route('solicitudes-compra.show', $s))->assertOk()->assertSee($barata->codigo);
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
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->marta->id, 'type' => 'compra.factura']);
        // Nada más por facturar; el mismo número no se repite para el proveedor.
        $factura(['numero' => 'B-1', 'importe' => '1'])->assertSessionHasErrors('importe', null, 'factura');

        $pagar = fn (User $u, string $importe) => $this->como($u)->post(route('facturas-compra.pagar', $f), [
            'fecha' => '2026-03-02', 'importe' => $importe, 'referencia' => 'Transferencia '.$importe, 'token_envio' => (string) Str::uuid()]);
        // Ajuste del asesor: el pago lo confirma un Supervisor de la infraestructura de la compra.
        $pagar($this->carlos, '400')->assertForbidden(); // Supervisor sin esa infraestructura
        $pagar($this->ajeno, '400')->assertForbidden();
        $pagar($this->admin, '400')->assertForbidden(); // el Administrador reparte el presupuesto, no paga
        $this->como($this->marta)->get(route('ordenes-compra.show', $orden))->assertOk()->assertSee('Registrar pago');
        $pagar($this->marta, '400')->assertSessionHasNoErrors();
        $pagar($this->marta, '300.01')->assertSessionHasErrors('importe', null, 'pago-'.$f->id);
        $this->assertSame(EstadoFacturaCompra::Registrada, $f->fresh()->estado);
        $pagar($this->marta, '300')->assertSessionHasNoErrors();
        $f = $f->fresh('pagos');
        $this->assertSame(EstadoFacturaCompra::Pagada, $f->estado);
        $this->assertSame('700.00', $f->pagado());
        $this->assertSame('0.00', $f->saldo());
        // Costo 700, saldo 0 y un solo gasto en el presupuesto.
        $this->assertSame(1, $gastos());
        $this->assertSame(70000, $this->balanceA()['ejecutado']);
        $pagar($this->marta, '1')->assertForbidden();
        $this->como($this->carlos)->post(route('facturas-compra.anular', $f), ['motivo_anulacion' => 'No debería poder anularse'])->assertForbidden();

        $this->como($this->laura)->get(route('ordenes-compra.show', $orden))->assertOk()->assertSee('Facturas y pagos')->assertSee('A-001 0001');
        $this->como($this->admin)->get(route('ordenes-compra.show', $orden))->assertOk()->assertSee('Facturas y pagos')->assertDontSee('Registrar pago');
        $this->como($this->laura)->get(route('reportes.index', ['reporte' => 'compras']))->assertOk()->assertSee($orden->codigo)->assertSee('Por pagar');
        $this->como($this->admin)->get(route('reportes.index', ['reporte' => 'compras']))->assertOk()->assertSee($orden->codigo)->assertSee('Por pagar');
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
            'infraestructura_id' => $this->infra->id,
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
                'infraestructura_id' => $this->infra->id,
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

    /** D-1 y D-3: la factura final menor que lo recibido ajusta el gasto y la orden queda sin saldo por facturar. */
    public function test_factura_final_menor_que_lo_recibido_ajusta_el_gasto(): void
    {
        $orden = $this->ordenRecibida700();
        $this->assertSame(70000, $this->balanceA()['ejecutado']);
        // Sin marcar «final», una factura menor deja el saldo pendiente (comportamiento anterior).
        $this->como($this->laura)->post(route('facturas-compra.store', $orden), ['numero' => 'F-1', 'fecha_emision' => '2026-03-02', 'importe' => '500',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(70000, $this->balanceA()['ejecutado']);
        // La factura final por 100 cierra lo facturado en 600: el ajuste devuelve 100 al presupuesto.
        $this->como($this->laura)->post(route('facturas-compra.store', $orden), ['numero' => 'F-2', 'fecha_emision' => '2026-03-02', 'importe' => '100',
            'final' => '1', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(60000, $this->balanceA()['ejecutado']);
        $ajuste = MovimientoPresupuesto::query()->where('orden_compra_id', $orden->id)->where('monto', '<', 0)->sole();
        $this->assertSame('-100.00', (string) $ajuste->monto);
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'compra.ajuste_factura_final']);
        // No queda nada por facturar ni se ofrece otra factura; la lista muestra el ajuste y el compromiso liquidado.
        $this->como($this->laura)->post(route('facturas-compra.store', $orden), ['numero' => 'F-3', 'fecha_emision' => '2026-03-02', 'importe' => '1',
            'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('importe', null, 'factura');
        $this->como($this->laura)->get(route('ordenes-compra.show', $orden))->assertOk()
            ->assertSee('data-orden-facturada', false)->assertDontSee('Registrar factura del proveedor')
            ->assertSee('Ajuste por factura final')->assertSee('data-compromiso-liquidado', false)
            ->assertSee('-Q 100.00')->assertDontSee('-,100'); // el negativo se muestra bien formateado
    }
}
