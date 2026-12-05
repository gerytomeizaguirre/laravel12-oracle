<?php

namespace Tests\Feature\Adquisiciones;

use App\Enums\EstadoOrdenCompra;
use App\Enums\EstadoSolicitudCompra;
use App\Enums\TipoMovimientoPresupuesto;
use App\Models\Area;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\Operacion;
use App\Models\OrdenCompra;
use App\Models\PresupuestoAnual;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\SolicitudCompra;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use App\Support\Presupuestos\EstadoCuentaPresupuesto;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Adquisiciones, etapa 1: solicitud → aprobación → orden de compra (compromiso del presupuesto anual del área, D-29) →
 * recepción (gasto que liquida el compromiso y entrada de inventario) → cierre o anulación (liberación).
 */
class AdquisicionesEtapa1Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $carlos;

    private User $operador;

    private User $auditor;

    private User $ajeno;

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
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        [$this->areaA, $this->areaB] = [Area::factory()->create(['nombre' => 'Área A']), Area::factory()->create(['nombre' => 'Área B'])];
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Eléctrico', 'area_id' => $this->areaA->id]);
        $this->hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $this->areaB->id]);
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura', 'area_id' => $this->areaA->id]);
        $this->carlos = User::factory()->rol('supervisor')->create(['name' => 'Carlos', 'area_id' => $this->areaA->id]);
        $this->areaA->supervisores()->attach([$this->laura->id, $this->carlos->id]);
        $this->operador = User::factory()->rol('operador')->create(['area_id' => $this->areaA->id]);
        $this->auditor = User::factory()->rol('auditor')->create();
        foreach ([$this->laura, $this->carlos, $this->operador, $this->auditor] as $u) {
            $this->elec->usuarios()->attach($u, ['activo' => true]);
        }
        $this->ajeno = User::factory()->rol('supervisor')->create(['area_id' => $this->areaB->id]);
        $this->areaB->supervisores()->attach($this->ajeno->id);
        $this->hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
        $this->gtq = new Moneda;
        $this->gtq->forceFill(['codigo' => 'GTQ', 'nombre' => 'Quetzal', 'activo' => true, 'creado_por_id' => $this->admin->id])->save();

        // Presupuesto anual 2026: 100 000 con 40 % al área A (40 000).
        $this->actingAs($this->admin)->post(route('presupuestos-anuales.store'), ['anio' => 2026, 'moneda_id' => $this->gtq->id, 'monto_total' => '100000'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('presupuestos-anuales.distribuir', PresupuestoAnual::query()->firstOrFail()),
            ['porcentajes' => [$this->areaA->id => 40, $this->areaB->id => 60]])->assertSessionHasNoErrors();

        $this->proveedor = $this->proveedorHomologado($this->areaA, $this->elec, 'Suministros Eléctricos Demo');
        $this->actingAs($this->laura)->post(route('materiales.store'), [
            'codigo' => 'FIL-01', 'nombre' => 'Filtro de combustible', 'unidad' => 'unidades', 'area_id' => $this->areaA->id,
            'proceso_id' => $this->elec->id, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $this->filtro = Material::query()->where('codigo', 'FIL-01')->firstOrFail();
        $this->flushSession();
    }

    private function proveedorHomologado(Area $area, Proceso $proceso, string $razon): Proveedor
    {
        $p = new Proveedor;
        $p->forceFill(['razon_social' => $razon, 'razon_clave' => mb_strtolower($razon), 'contacto_comercial' => 'Contacto', 'correo' => 'demo@example.test',
            'telefono' => '0000-0000', 'token_envio' => (string) Str::uuid(), 'creado_por_id' => $this->admin->id, 'activo' => true, 'version' => 1,
            'tipo' => 'empresa', 'area_id' => $area->id, 'proceso_id' => $proceso->id])->save();
        $p->forceFill(['codigo' => 'PRV-'.str_pad((string) $p->id, 6, '0', STR_PAD_LEFT)])->save();
        DB::table('versiones_proveedor')->insert(['proveedor_id' => $p->id, 'version' => 1, 'datos' => '{}', 'registrada_por_id' => $this->admin->id, 'created_at' => now()]);
        $solicitud = DB::table('solicitudes_homologacion')->insertGetId(['token_envio' => (string) Str::uuid(), 'proveedor_id' => $p->id, 'version_proveedor' => 1,
            'solicitada_por_id' => $this->laura->id, 'estado' => 'aprobada', 'decidida_por_id' => $this->admin->id, 'decidida_at' => now(),
            'motivo' => 'Homologación de prueba', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('alcances_homologacion')->insert(['solicitud_homologacion_id' => $solicitud, 'area_id' => $area->id, 'proceso_id' => $proceso->id]);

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
            'proceso_id' => $this->elec->id, 'justificacion' => 'Reponer filtros y comprar servicio de calibración.',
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
        return PresupuestoAnual::query()->with(['asignaciones', 'movimientos'])->firstOrFail()->balanceArea($this->areaA->id);
    }

    public function test_flujo_completo_compromete_recibe_en_partes_y_entra_al_inventario(): void
    {
        $s = $this->aprobada();
        $this->assertSame(EstadoSolicitudCompra::Aprobada, $s->estado);
        $this->assertStringStartsWith('SC-2026-', $s->codigo);

        $this->emitir($s, $this->carlos)->assertSessionHasNoErrors()->assertRedirect();
        $orden = OrdenCompra::query()->with('lineas')->firstOrFail();
        $this->assertSame('4000.50', (string) $orden->total); // 10 × 150 + 2500.50
        $this->assertSame(EstadoSolicitudCompra::Atendida, $s->fresh()->estado);
        $this->assertSame(400050, $this->balanceA()['comprometido']);
        $this->assertSame(4000000 - 400050, $this->balanceA()['disponible']);

        // Recibe Laura (no emitió): 6 filtros, servicio pendiente.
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

        // El estado de cuenta concilia con el balance.
        $p = PresupuestoAnual::query()->with(['asignaciones.area', 'movimientos'])->firstOrFail();
        $this->assertSame([], EstadoCuentaPresupuesto::areasSinConciliar($p->movimientos->sortBy('id')->values(),
            [['asignacion' => $p->asignaciones->firstWhere('area_id', $this->areaA->id), 'disponible' => $balance['disponible']]]));

        $this->como($this->laura)->get(route('ordenes-compra.show', $orden))->assertOk()->assertSee('Recibida completa')->assertSee('Q 4,000.50');
        $this->como($this->laura)->get(route('presupuestos-anuales.show', $p))->assertOk()->assertSee($orden->codigo);
    }

    public function test_separacion_de_funciones_en_cada_paso(): void
    {
        $s = $this->solicitar($this->laura);
        // Laura no aprueba lo que pidió; el Operador y el ajeno tampoco.
        $this->como($this->laura)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'aprobar'])->assertForbidden();
        $this->como($this->operador)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'aprobar'])->assertForbidden();
        $this->como($this->ajeno)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'aprobar'])->assertForbidden();
        $this->como($this->carlos)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'aprobar'])->assertSessionHasNoErrors();
        $s->refresh()->load('lineas');
        // Quien aprobó (Carlos) no emite; Laura sí.
        $this->emitir($s, $this->carlos)->assertForbidden();
        $this->emitir($s, $this->laura)->assertSessionHasNoErrors();
        $orden = OrdenCompra::query()->with('lineas')->firstOrFail();
        // Quien emitió (Laura) no recibe; Carlos sí.
        $this->como($this->laura)->post(route('ordenes-compra.recibir', $orden), ['cantidades' => [$orden->lineas[0]->id => '1'], 'conforme' => '1',
            'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->como($this->carlos)->post(route('ordenes-compra.recibir', $orden), ['cantidades' => [$orden->lineas[0]->id => '1'], 'conforme' => '1',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        // El Administrador consulta sin actuar ni ver importes.
        $this->como($this->admin)->get(route('ordenes-compra.show', $orden))->assertOk()->assertDontSee('Recibido (gasto)')
            ->assertDontSee('Presupuesto del área')->assertDontSee('Registrar recepción');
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
        // Proceso ajeno, material de otra área y líneas vacías.
        $this->como($this->operador)->post(route('solicitudes-compra.store'), ['proceso_id' => $this->hidro->id, 'justificacion' => 'Compra fuera de mi proceso.',
            'lineas' => [['descripcion' => 'Tubo', 'unidad' => 'unidades', 'cantidad' => '1']], 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('proceso_id');
        $ajeno = (new Material)->forceFill(['codigo' => 'HID-1', 'nombre' => 'Teflón', 'unidad' => 'rollos', 'area_id' => $this->areaB->id, 'proceso_id' => $this->hidro->id,
            'moneda_id' => $this->gtq->id, 'existencia' => 0, 'activo' => true, 'version' => 1, 'token_envio' => (string) Str::uuid(), 'creado_por_id' => $this->ajeno->id]);
        $ajeno->save();
        $this->como($this->operador)->post(route('solicitudes-compra.store'), ['proceso_id' => $this->elec->id, 'justificacion' => 'Compra con material de otra área.',
            'lineas' => [['material_id' => $ajeno->id, 'cantidad' => '1']], 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('lineas');
        $this->como($this->operador)->post(route('solicitudes-compra.store'), ['proceso_id' => $this->elec->id, 'justificacion' => 'Solicitud sin ninguna línea.',
            'lineas' => [], 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('lineas');

        $s = $this->aprobada();
        // Lectura: el ajeno, otro operador y el Auditor sin proceso no la ven.
        $this->como($this->ajeno)->get(route('solicitudes-compra.show', $s))->assertForbidden();
        $otro = User::factory()->rol('operador')->create(['area_id' => $this->areaA->id]);
        $this->como($otro)->get(route('solicitudes-compra.show', $s))->assertForbidden();
        $this->como($this->auditor)->get(route('solicitudes-compra.show', $s))->assertOk();
        $this->como($this->operador)->get(route('solicitudes-compra.index'))->assertOk()->assertSee($s->codigo);
        $this->como($this->ajeno)->get(route('solicitudes-compra.index'))->assertOk()->assertDontSee($s->codigo);

        // Proveedor no homologado para el proceso y precios inválidos.
        $otroProveedor = $this->proveedorHomologado($this->areaB, $this->hidro, 'Hidráulica Demo');
        $this->emitir($s, $this->carlos, ['proveedor_id' => $otroProveedor->id])->assertSessionHasErrors('proveedor_id');
        $this->emitir($s, $this->carlos, ['precios' => [$s->lineas[0]->id => '0', $s->lineas[1]->id => '10']])->assertSessionHasErrors('precios.'.$s->lineas[0]->id);
        $this->emitir($s, $this->carlos, ['fecha_entrega' => '2026-02-01'])->assertSessionHasErrors('fecha_entrega');
        $this->assertSame(0, OrdenCompra::query()->count());
    }

    public function test_saldo_insuficiente_no_compromete(): void
    {
        $s = $this->aprobada();
        $this->emitir($s, $this->carlos, ['precios' => [$s->lineas[0]->id => '3000', $s->lineas[1]->id => '20000']])->assertSessionHasErrors('precios');
        $this->assertSame(0, OrdenCompra::query()->count());
        $this->assertSame(0, $this->balanceA()['comprometido']);
        $this->assertSame(EstadoSolicitudCompra::Aprobada, $s->fresh()->estado);
    }

    public function test_cerrar_por_lo_recibido_y_anular_liberan_el_compromiso(): void
    {
        $s = $this->aprobada();
        $this->emitir($s, $this->carlos)->assertSessionHasNoErrors();
        $orden = OrdenCompra::query()->with('lineas')->firstOrFail();
        $this->como($this->laura)->post(route('ordenes-compra.finalizar', [$orden, 'anular']), ['motivo' => 'El proveedor no puede entregar a tiempo.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoOrdenCompra::Anulada, $orden->fresh()->estado);
        $this->assertSame(EstadoSolicitudCompra::Aprobada, $s->fresh()->estado);
        $this->assertSame(0, $this->balanceA()['comprometido']);
        $this->assertSame(4000000, $this->balanceA()['disponible']);

        // Segunda orden: recibe parte y se cierra por lo recibido.
        $this->emitir($s->fresh('lineas'), $this->carlos)->assertSessionHasNoErrors();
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
        $datos = ['proceso_id' => $this->elec->id, 'justificacion' => 'Reponer filtros de combustible.', 'lineas' => [['material_id' => $this->filtro->id, 'cantidad' => '2']],
            'token_envio' => $token];
        $this->como($this->operador)->post(route('solicitudes-compra.store'), $datos)->assertSessionHasNoErrors();
        $this->como($this->operador)->post(route('solicitudes-compra.store'), $datos)->assertSessionHasNoErrors();
        $this->assertSame(1, SolicitudCompra::query()->count());
        $this->assertSame(1, $this->laura->notifications()->where('type', 'compra.solicitada')->count());
        $this->assertSame(1, $this->carlos->notifications()->where('type', 'compra.solicitada')->count());
        $this->assertSame(0, $this->ajeno->notifications()->count());

        $s = SolicitudCompra::query()->firstOrFail();
        $this->como($this->laura)->post(route('solicitudes-compra.decidir', $s), ['decision' => 'aprobar'])->assertSessionHasNoErrors();
        $s->refresh()->load('lineas');
        $token = (string) Str::uuid();
        foreach ([1, 2] as $_) {
            $this->como($this->carlos)->post(route('ordenes-compra.store', $s), ['proveedor_id' => $this->proveedor->id, 'fecha_entrega' => '2026-03-05',
                'precios' => [$s->lineas[0]->id => '100'], 'token_envio' => $token])->assertRedirect();
        }
        $this->assertSame(1, OrdenCompra::query()->count());
        $this->assertSame(1, MovimientoPresupuesto::query()->where('tipo', TipoMovimientoPresupuesto::Compromiso)->count());
    }

    public function test_menu_muestra_compras_en_adquisiciones(): void
    {
        $this->como($this->operador)->get(route('solicitudes-compra.index'))->assertOk()
            ->assertSeeInOrder(['Adquisiciones', 'Compras', 'Nueva solicitud']);
        $this->como($this->operador)->get(route('solicitudes-compra.create'))->assertOk()->assertSee('FIL-01');
    }
}
