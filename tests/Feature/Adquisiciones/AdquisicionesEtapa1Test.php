<?php

namespace Tests\Feature\Adquisiciones;

use App\Enums\EstadoOrdenCompra;
use App\Enums\EstadoSolicitudCompra;
use App\Enums\TipoMovimientoPresupuesto;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\OrdenCompra;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\SolicitudCompra;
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
 * Adquisiciones, etapa 1: solicitud → aprobación → orden de compra (compromiso de la infraestructura) →
 * recepción (gasto que liquida el compromiso y entrada de inventario) → cierre o anulación (liberación).
 */
class AdquisicionesEtapa1Test extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $carlos;

    private User $operador;

    private User $auditor;

    private User $ajeno;

    private User $financiero;

    private InfraestructuraCritica $infra;

    private InfraestructuraCritica $otraInfra;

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
        $this->laura = $this->crearSupervisor(['name' => 'Laura']);
        // Carlos es Supervisor de otra infraestructura: no decide ni recibe compras de la de Laura.
        $this->carlos = $this->crearSupervisor(['name' => 'Carlos']);
        $this->crearInfraestructura($this->carlos);
        $this->infra = $this->crearInfraestructura($this->laura, []);
        $this->operador = $this->crearOperador($this->infra);
        $this->auditor = User::factory()->administrador()->create();
        $this->ajeno = $this->crearSupervisor();
        $this->otraInfra = $this->crearInfraestructura($this->ajeno, []);
        $this->financiero = $this->admin;
        $this->gtq = new Moneda;
        $this->gtq->forceFill(['codigo' => 'GTQ', 'nombre' => 'Quetzal', 'activo' => true, 'creado_por_id' => $this->admin->id])->save();

        // Presupuesto anual 2026: 100 000; 40 000 asignados a la infraestructura.
        $this->actingAs($this->financiero)->post(route('presupuestos-anuales.store'), ['anio' => 2026, 'moneda_id' => $this->gtq->id, 'monto_total' => '100000'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->financiero)->post(route('finanzas.distribuir', PresupuestoAnual::query()->firstOrFail()),
            ['infraestructura_id' => $this->infra->id, 'monto' => '40000'])->assertSessionHasNoErrors();

        $activo = $this->crearActivo($this->infra);
        $this->mantenimiento = new Mantenimiento;
        $this->mantenimiento->forceFill(['activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'Revisión de filtros',
            'periodicidad' => 'unica', 'fecha_programada' => '2026-03-02', 'supervisor_id' => $this->laura->id,
            'responsable_id' => $this->operador->id, 'estado' => 'en_ejecucion', 'creado_por_id' => $this->laura->id])->save();
        $this->assertTrue($this->operador->can('view', $this->mantenimiento));

        $this->proveedor = $this->proveedorRegistrado('Suministros Eléctricos Demo');
        $this->filtro = new Material;
        $this->filtro->forceFill(['codigo' => 'FIL-01', 'nombre' => 'Filtro de combustible', 'unidad' => 'unidades',
            'infraestructura_id' => $this->infra->id,
            'moneda_id' => $this->gtq->id, 'existencia' => '0.000', 'activo' => true, 'version' => 1,
            'token_envio' => (string) Str::uuid(), 'creado_por_id' => $this->laura->id])->save();
        $this->flushSession();
    }

    private function proveedorRegistrado(string $razon): Proveedor
    {
        $p = new Proveedor;
        $p->forceFill(['razon_social' => $razon, 'razon_clave' => mb_strtolower($razon), 'contacto_comercial' => 'Contacto', 'correo' => 'demo@example.test',
            'telefono' => '0000-0000', 'token_envio' => (string) Str::uuid(), 'creado_por_id' => $this->admin->id, 'activo' => true, 'version' => 1,
            'tipo' => 'empresa'])->save();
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

    public function test_flujo_completo_compromete_recibe_en_partes_y_entra_al_inventario(): void
    {
        $s = $this->aprobada();
        $this->assertSame(EstadoSolicitudCompra::Aprobada, $s->estado);
        $this->assertStringStartsWith('SC-2026-', $s->codigo);

        $this->emitir($s, $this->laura)->assertSessionHasNoErrors()->assertRedirect();
        $orden = OrdenCompra::query()->with('lineas')->firstOrFail();
        $this->assertSame('4000.50', (string) $orden->total); // 10 × 150 + 2500.50
        $this->assertSame(EstadoSolicitudCompra::Atendida, $s->fresh()->estado);
        $this->assertSame(400050, $this->balanceA()['comprometido']);
        $this->assertSame(4000000 - 400050, $this->balanceA()['disponible']);

        // La Supervisora en funciones recibe seis filtros; el servicio sigue pendiente.
        [$l1, $l2] = [$orden->lineas[0], $orden->lineas[1]];
        $this->como($this->laura)->post(route('ordenes-compra.recibir', $orden), ['cantidades' => [$l1->id => '6', $l2->id => '0'], 'conforme' => '1',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $orden->refresh();
        $this->assertSame(EstadoOrdenCompra::RecibidaParcial, $orden->estado);
        $this->assertSame('6.000', (string) Cantidades::de($this->filtro->fresh()->existencia));
        $this->assertSame('150.0000', (string) Cantidades::costo($this->filtro->fresh()->costo_promedio));
        $this->assertSame(90000, $this->balanceA()['ejecutado']);
        $this->assertSame(400050 - 90000, $this->balanceA()['comprometido']);

        // No más de lo pendiente.
        $this->como($this->laura)->post(route('ordenes-compra.recibir', $orden), ['cantidades' => [$l1->id => '5'], 'conforme' => '1',
            'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('cantidades.'.$l1->id, null, 'recepcion');

        // Resto: completa; liquida exactamente el compromiso.
        $this->como($this->laura)->post(route('ordenes-compra.recibir', $orden), ['cantidades' => [$l1->id => '4', $l2->id => '1'],
            'observaciones' => 'Calibración entregada con certificado.', 'conforme' => '1', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(EstadoOrdenCompra::Recibida, $orden->fresh()->estado);
        $balance = $this->balanceA();
        $this->assertSame(0, $balance['comprometido']);
        $this->assertSame(400050, $balance['ejecutado']);
        $this->assertSame(4000000 - 400050, $balance['disponible']);
        $this->assertSame('10.000', (string) Cantidades::de($this->filtro->fresh()->existencia));
        $this->assertSame(3, MovimientoPresupuesto::query()->where('orden_compra_id', $orden->id)->count());

        $p = PresupuestoAnual::query()->firstOrFail();
        $this->assertSame($balance, app(EstadoCuentaInfraestructura::class)->calcular($p, $this->infra->id));

        $this->como($this->laura)->get(route('ordenes-compra.show', $orden))->assertOk()->assertSee('Recibida completa')->assertSee('Q 4,000.50');
        $this->como($this->laura)->get(route('presupuestos-anuales.show', $p))->assertOk()->assertSee($orden->codigo);
    }

    public function test_solo_el_supervisor_en_funciones_decide_emite_y_recibe(): void
    {
        // Un Supervisor de otra infraestructura no compra para un trabajo ajeno.
        $this->como($this->carlos)->post(route('solicitudes-compra.store'), [
            'origen_tipo' => 'mantenimiento', 'origen_id' => $this->mantenimiento->id,
            'justificacion' => 'Intento de solicitud de otro supervisor', 'lineas' => [['material_id' => $this->filtro->id, 'cantidad' => '1']],
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrors('origen_id');
        $s = $this->solicitar($this->operador);
        $this->como($this->operador)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'aprobar'])->assertForbidden();
        $this->como($this->ajeno)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'aprobar'])->assertForbidden();
        $this->como($this->carlos)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'aprobar'])->assertForbidden();
        $this->como($this->laura)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'aprobar'])->assertSessionHasNoErrors();
        $s->refresh()->load('lineas');
        $this->emitir($s, $this->carlos)->assertForbidden();
        $this->emitir($s, $this->laura)->assertSessionHasNoErrors();
        $orden = OrdenCompra::query()->with('lineas')->firstOrFail();
        $this->como($this->carlos)->post(route('ordenes-compra.recibir', $orden), ['cantidades' => [$orden->lineas[0]->id => '1'], 'conforme' => '1',
            'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->como($this->laura)->post(route('ordenes-compra.recibir', $orden), ['cantidades' => [$orden->lineas[0]->id => '1'], 'conforme' => '1',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        // El Administrador consulta con importes (pone el presupuesto), sin actuar sobre la compra.
        $this->como($this->admin)->get(route('ordenes-compra.show', $orden))->assertOk()->assertDontSee('Registrar recepción');
        $this->como($this->admin)->get(route('solicitudes-compra.create'))->assertForbidden();
    }

    public function test_devolver_corregir_rechazar_y_cancelar(): void
    {
        $s = $this->solicitar($this->operador);
        $this->como($this->laura)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'devolver'])->assertSessionHasErrors('motivo_decision');
        $this->como($this->laura)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'devolver', 'motivo_decision' => 'Indica la cantidad real de filtros.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoSolicitudCompra::Devuelta, $s->fresh()->estado);
        $this->assertSame(1, $this->operador->notifications()->where('type', 'compra.decidida')->count());

        $this->como($this->operador)->put(route('solicitudes-compra.update', $s), ['justificacion' => 'Reponer filtros para la planta de emergencia.',
            'lineas' => [['material_id' => $this->filtro->id, 'cantidad' => '4']], 'version' => $s->fresh()->version])->assertSessionHasNoErrors();
        $s->refresh();
        $this->assertSame(EstadoSolicitudCompra::Enviada, $s->estado);
        $this->assertSame(1, $s->lineas()->count());

        $this->como($this->laura)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'rechazar', 'motivo_decision' => 'Hay existencia suficiente en otra bodega.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoSolicitudCompra::Rechazada, $s->fresh()->estado);
        $this->como($this->operador)->post(route('solicitudes-compra.cancelar', $s), ['motivo' => 'Ya no se necesita la compra.'])->assertForbidden();

        $otra = $this->solicitar($this->operador);
        $this->como($this->operador)->post(route('solicitudes-compra.cancelar', $otra), ['motivo' => 'Ya no se necesita la compra.'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoSolicitudCompra::Cancelada, $otra->fresh()->estado);
    }

    public function test_validaciones_alcance_e_ids_ajenos(): void
    {
        // Un mantenimiento de otra infraestructura no concede acceso al Operador.
        $activoAjeno = $this->crearActivo($this->otraInfra);
        $mantenimientoAjeno = new Mantenimiento;
        $mantenimientoAjeno->forceFill(['activo_id' => $activoAjeno->id, 'tipo' => 'correctivo', 'nombre' => 'Trabajo ajeno',
            'periodicidad' => 'unica', 'fecha_programada' => '2026-03-02', 'supervisor_id' => $this->ajeno->id,
            'estado' => 'en_ejecucion', 'creado_por_id' => $this->ajeno->id])->save();
        $this->como($this->operador)->post(route('solicitudes-compra.store'), [
            'origen_tipo' => 'mantenimiento', 'origen_id' => $mantenimientoAjeno->id, 'justificacion' => 'Compra fuera de mi infraestructura.',
            'lineas' => [['descripcion' => 'Tubo', 'unidad' => 'unidades', 'cantidad' => '1']], 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrors('origen_id');
        $ajeno = (new Material)->forceFill(['codigo' => 'HID-1', 'nombre' => 'Teflón', 'unidad' => 'rollos',
            'infraestructura_id' => $this->otraInfra->id, 'moneda_id' => $this->gtq->id, 'existencia' => 0, 'activo' => true, 'version' => 1,
            'token_envio' => (string) Str::uuid(), 'creado_por_id' => $this->ajeno->id]);
        $ajeno->save();
        $this->como($this->operador)->post(route('solicitudes-compra.store'), ['origen_tipo' => 'mantenimiento', 'origen_id' => $this->mantenimiento->id,
            'justificacion' => 'Compra con material de otra infraestructura.',
            'lineas' => [['material_id' => $ajeno->id, 'cantidad' => '1']], 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('lineas');
        $this->como($this->operador)->post(route('solicitudes-compra.store'), ['origen_tipo' => 'mantenimiento', 'origen_id' => $this->mantenimiento->id,
            'justificacion' => 'Solicitud sin ninguna línea.',
            'lineas' => [], 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('lineas');

        $s = $this->aprobada();
        // Lectura: el Supervisor ajeno y otro Operador no la ven; el Administrador sí.
        $this->como($this->ajeno)->get(route('solicitudes-compra.show', $s))->assertForbidden();
        $otro = User::factory()->rol('operador')->create();
        $this->como($otro)->get(route('solicitudes-compra.show', $s))->assertForbidden();
        $this->como($this->auditor)->get(route('solicitudes-compra.show', $s))->assertOk();
        $this->como($this->operador)->get(route('solicitudes-compra.index'))->assertOk()->assertSee($s->codigo);
        $this->como($this->ajeno)->get(route('solicitudes-compra.index'))->assertOk()->assertDontSee($s->codigo);

        // Proveedor inactivo y precios inválidos.
        $otroProveedor = $this->proveedorRegistrado('Hidráulica Demo');
        $otroProveedor->forceFill(['activo' => false])->save();
        $this->emitir($s, $this->laura, ['proveedor_id' => $otroProveedor->id])->assertSessionHasErrors('proveedor_id');
        $this->emitir($s, $this->laura, ['precios' => [$s->lineas[0]->id => '0', $s->lineas[1]->id => '10']])->assertSessionHasErrors('precios.'.$s->lineas[0]->id);
        $this->emitir($s, $this->laura, ['fecha_entrega' => '2026-02-01'])->assertSessionHasErrors('fecha_entrega');
        $this->assertSame(0, OrdenCompra::query()->count());
    }

    public function test_saldo_insuficiente_no_compromete(): void
    {
        $s = $this->aprobada();
        $this->emitir($s, $this->laura, ['precios' => [$s->lineas[0]->id => '3000', $s->lineas[1]->id => '20000']])->assertSessionHasErrors('precios');
        $this->assertSame(0, OrdenCompra::query()->count());
        $this->assertSame(0, $this->balanceA()['comprometido']);
        $this->assertSame(EstadoSolicitudCompra::Aprobada, $s->fresh()->estado);
    }

    public function test_cerrar_por_lo_recibido_y_anular_liberan_el_compromiso(): void
    {
        $s = $this->aprobada();
        $this->emitir($s, $this->laura)->assertSessionHasNoErrors();
        $orden = OrdenCompra::query()->with('lineas')->firstOrFail();
        $this->como($this->laura)->post(route('ordenes-compra.finalizar', [$orden, 'anular']), ['motivo' => 'El proveedor no puede entregar a tiempo.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoOrdenCompra::Anulada, $orden->fresh()->estado);
        $this->assertSame(EstadoSolicitudCompra::Aprobada, $s->fresh()->estado);
        $this->assertSame(0, $this->balanceA()['comprometido']);
        $this->assertSame(4000000, $this->balanceA()['disponible']);

        // Segunda orden: recibe parte y se cierra por lo recibido.
        $this->emitir($s->fresh('lineas'), $this->laura)->assertSessionHasNoErrors();
        $orden = OrdenCompra::query()->with('lineas')->latest('id')->firstOrFail();
        $this->como($this->laura)->post(route('ordenes-compra.recibir', $orden), ['cantidades' => [$orden->lineas[0]->id => '2'], 'conforme' => '0',
            'observaciones' => 'Llegaron solo dos filtros; el resto agotado.', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->como($this->laura)->post(route('ordenes-compra.finalizar', [$orden, 'anular']), ['motivo' => 'Intento de anular con recepción.'])->assertForbidden();
        $this->como($this->laura)->post(route('ordenes-compra.finalizar', [$orden, 'cerrar']), ['motivo' => 'El proveedor no tiene más existencia.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoOrdenCompra::Cerrada, $orden->fresh()->estado);
        $b = $this->balanceA();
        $this->assertSame(0, $b['comprometido']);
        $this->assertSame(30000, $b['ejecutado']);
        $this->assertSame(4000000 - 30000, $b['disponible']);
        $this->assertSame(2, MovimientoPresupuesto::query()->where('tipo', TipoMovimientoPresupuesto::Liberacion)->count());
    }

    public function test_envios_idempotentes_y_avisos(): void
    {
        $token = (string) Str::uuid();
        $datos = ['origen_tipo' => 'mantenimiento', 'origen_id' => $this->mantenimiento->id, 'justificacion' => 'Reponer filtros de combustible.',
            'lineas' => [['material_id' => $this->filtro->id, 'cantidad' => '2']],
            'token_envio' => $token];
        $this->como($this->operador)->post(route('solicitudes-compra.store'), $datos)->assertSessionHasNoErrors();
        $this->como($this->operador)->post(route('solicitudes-compra.store'), $datos)->assertSessionHasNoErrors();
        $this->assertSame(1, SolicitudCompra::query()->count());
        $this->assertSame(1, $this->laura->notifications()->where('type', 'compra.solicitada')->count());
        $this->assertSame(0, $this->carlos->notifications()->where('type', 'compra.solicitada')->count());
        $this->assertSame(0, $this->ajeno->notifications()->count());

        $s = SolicitudCompra::query()->firstOrFail();
        $this->como($this->laura)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'aprobar'])->assertSessionHasNoErrors();
        $s->refresh()->load('lineas');
        $token = (string) Str::uuid();
        foreach ([1, 2] as $_) {
            $this->como($this->laura)->post(route('ordenes-compra.store', $s), ['proveedor_id' => $this->proveedor->id, 'fecha_entrega' => '2026-03-05',
                'precios' => [$s->lineas[0]->id => '100'], 'token_envio' => $token])->assertRedirect();
        }
        $this->assertSame(1, OrdenCompra::query()->count());
        $this->assertSame(1, MovimientoPresupuesto::query()->where('tipo', TipoMovimientoPresupuesto::Compromiso)->count());
    }

    /** Ajuste del asesor: el Supervisor de la infraestructura registra la factura y confirma el pago; otro Supervisor no. */
    public function test_el_supervisor_de_la_infraestructura_paga_la_factura(): void
    {
        $this->emitir($this->aprobada(), $this->laura)->assertSessionHasNoErrors();
        $orden = \App\Models\OrdenCompra::query()->firstOrFail();
        $linea = $orden->lineas()->firstOrFail();
        $this->como($this->laura)->post(route('ordenes-compra.recibir', $orden), ['cantidades' => [$linea->id => (string) $linea->cantidad], 'conforme' => '1',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->como($this->laura)->post(route('facturas-compra.store', $orden), ['numero' => 'F-001', 'fecha_emision' => '2026-03-02',
            'importe' => '50.00', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $factura = \App\Models\FacturaCompra::query()->sole();
        $this->como($this->carlos)->post(route('facturas-compra.pagar', $factura), ['fecha' => '2026-03-02', 'importe' => '50.00',
            'referencia' => 'TRF-1', 'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->como($this->laura)->post(route('facturas-compra.pagar', $factura), ['fecha' => '2026-03-02', 'importe' => '50.00',
            'referencia' => 'TRF-1', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(1, \App\Models\PagoCompra::query()->count());
    }

    /** Ajuste del asesor: el Supervisor compra directamente (reposición o para un trabajo) y su compra queda aprobada. */
    public function test_el_supervisor_compra_directamente_y_queda_aprobada(): void
    {
        $this->como($this->laura)->get(route('solicitudes-compra.create'))->assertOk()->assertSee('data-reposicion', false);
        $this->como($this->laura)->get(route('solicitudes-compra.create', ['reposicion' => $this->infra->id]))->assertOk()
            ->assertSee('Reposición de inventario');
        // Reposición de una infraestructura ajena: no.
        $this->como($this->laura)->post(route('solicitudes-compra.store'), ['origen_tipo' => 'reposicion', 'origen_id' => $this->otraInfra->id,
            'justificacion' => 'Reponer filtros de la otra planta.', 'lineas' => [['material_id' => $this->filtro->id, 'cantidad' => '5']],
            'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('origen_id');
        $s = $this->solicitar($this->laura, ['origen_tipo' => 'reposicion', 'origen_id' => $this->infra->id, 'justificacion' => 'Reponer existencia de filtros.']);
        $this->assertSame([EstadoSolicitudCompra::Aprobada, $this->laura->id], [$s->estado, (int) $s->decidida_por_id]);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('origenes_solicitud_compra')->where('solicitud_compra_id', $s->id)->count());
        // Puede emitir la orden de su propia compra.
        $this->emitir($s, $this->laura)->assertSessionHasNoErrors();
        // La del Operador sigue esperando la decisión del Supervisor.
        $this->assertSame(EstadoSolicitudCompra::Enviada, $this->solicitar($this->operador)->estado);
    }

    public function test_nueva_solicitud_sin_origen_permite_elegir_el_trabajo(): void
    {
        $this->como($this->operador)->get(route('solicitudes-compra.create'))->assertOk()
            ->assertSee('data-elegir-origen', false)->assertSee($this->mantenimiento->codigo)
            ->assertSee(route('solicitudes-compra.create', ['mantenimiento' => $this->mantenimiento->id]), false);
        $this->como($this->operador)->get(route('solicitudes-compra.create', ['mantenimiento' => $this->mantenimiento->id]))->assertOk()
            ->assertSee('Para el mantenimiento '.$this->mantenimiento->codigo, false);
        $this->como($this->admin)->get(route('solicitudes-compra.create'))->assertForbidden();
    }

    public function test_menu_muestra_compras_en_adquisiciones(): void
    {
        $this->como($this->operador)->get(route('solicitudes-compra.index'))->assertOk()
            ->assertSeeInOrder(['Adquisiciones', 'Compras', 'Nueva solicitud']);
        $this->como($this->operador)->get(route('solicitudes-compra.create'))->assertOk()->assertSee('data-elegir-origen', false);
        $this->como($this->operador)->get(route('solicitudes-compra.create', ['mantenimiento' => $this->mantenimiento->id]))
            ->assertOk()->assertSee('FIL-01');
    }
}
