<?php

namespace Tests\Feature\Inventario;

use App\Enums\EstadoActividad;
use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoOperacion;
use App\Enums\TipoMovimientoMaterial;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\MovimientoMaterial;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Inventario de consumo, etapa 1: materiales, libro de movimientos, costo promedio ponderado (D-30), custodia del
 * Supervisor del área (D-31), consumo y devolución desde actividades (M5) y mantenimientos (M6), aviso de reorden.
 */
class InventarioConsumoEtapa1Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $auditor;

    private User $ajeno;

    private Area $areaA;

    private Area $areaB;

    private Proceso $elec;

    private Proceso $hidro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->administrador()->create();
        [$this->areaA, $this->areaB] = [Area::factory()->create(['nombre' => 'Área A']), Area::factory()->create(['nombre' => 'Área B'])];
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Eléctrico', 'area_id' => $this->areaA->id]);
        $this->hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $this->areaB->id]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $this->areaA->id]);
        $this->areaA->supervisores()->attach($this->supervisor->id);
        $this->operador = User::factory()->rol('operador')->create(['area_id' => $this->areaA->id]);
        $this->auditor = User::factory()->rol('auditor')->create();
        foreach ([$this->supervisor, $this->operador, $this->auditor] as $u) {
            $this->elec->usuarios()->attach($u, ['activo' => true]);
        }
        $this->ajeno = User::factory()->rol('supervisor')->create(['area_id' => $this->areaB->id]);
        $this->areaB->supervisores()->attach($this->ajeno->id);
        $this->hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
        (new Moneda)->forceFill(['codigo' => 'GTQ', 'nombre' => 'Quetzal', 'activo' => true, 'creado_por_id' => $this->admin->id])->save();
    }

    private function crearMaterial(User $actor, array $cambios = []): Material
    {
        $this->actingAs($actor)->post(route('materiales.store'), $cambios + [
            'codigo' => 'fil-ace-01', 'nombre' => 'Filtro de aceite', 'unidad' => 'unidades', 'area_id' => $this->areaA->id,
            'proceso_id' => $this->elec->id, 'stock_minimo' => '2', 'punto_reorden' => '5', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors()->assertRedirect();

        return Material::query()->latest('id')->firstOrFail();
    }

    private function entrada(Material $material, string $cantidad, ?string $costo = null, ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->supervisor)->post(route('materiales.entrada', $material), array_filter([
            'cantidad' => $cantidad, 'costo_unitario' => $costo, 'token_envio' => (string) Str::uuid(),
        ]));
    }

    private function actividad(EstadoActividad $estado = EstadoActividad::EnEjecucion, ?Area $area = null, ?Proceso $proceso = null): Actividad
    {
        $operacion = Operacion::factory()->en($area ?? $this->areaA, $this->supervisor)->estado(EstadoOperacion::EnEjecucion)->create();
        $operacion->forceFill(['proceso_id' => ($proceso ?? $this->elec)->id])->save();

        return Actividad::factory()->en($operacion, $this->operador)->estado($estado)->create();
    }

    private function mantenimiento(): Mantenimiento
    {
        $tipo = $this->tipo([$this->elec]);
        $activo = $this->activo($this->elec, $tipo);
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), [
            'activo_id' => $activo->id, 'tipo' => 'preventivo', 'nombre' => 'Preventivo de planta', 'periodicidad' => 'mensual',
            'fecha_programada' => now()->toDateString(), 'responsable_id' => $this->operador->id,
        ])->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
    }

    private function usar(object $contexto, Material $material, string $operacion, string $cantidad, ?User $actor = null, ?string $token = null)
    {
        $ruta = $contexto instanceof Actividad ? 'actividades.materiales' : 'mantenimientos.materiales';

        return $this->actingAs($actor ?? $this->operador)->post(route($ruta, [$contexto, $operacion]), [
            'material_id' => $material->id, 'cantidad' => $cantidad, 'token_envio' => $token ?? (string) Str::uuid(),
        ]);
    }

    private function saldoDelLibro(Material $material): string
    {
        $saldo = '0.000';
        foreach (MovimientoMaterial::query()->where('material_id', $material->id)->orderBy('id')->get() as $m) {
            $saldo = $m->tipo->suma() ? Cantidades::sumar($saldo, $m->cantidad) : Cantidades::restar($saldo, $m->cantidad);
        }

        return $saldo;
    }

    public function test_supervisor_registra_material_y_entradas_con_costo_promedio_ponderado(): void
    {
        $material = $this->crearMaterial($this->supervisor);
        $this->assertSame('FIL-ACE-01', $material->codigo);
        $this->assertTrue(Cantidades::de($material->existencia)->isZero());

        $this->entrada($material, '10', '100')->assertSessionHasNoErrors();
        $this->entrada($material, '10', '130')->assertSessionHasNoErrors();
        $this->entrada($material, '5')->assertSessionHasNoErrors(); // sin costo: al promedio vigente, no lo cambia
        $material->refresh();
        $this->assertSame('25.000', (string) Cantidades::de($material->existencia));
        $this->assertSame('115.0000', (string) Cantidades::costo($material->costo_promedio));
        $this->assertSame('115.0000', (string) Cantidades::costo(MovimientoMaterial::query()->latest('id')->value('costo_unitario')));

        $this->actingAs($this->supervisor)->get(route('materiales.show', $material))->assertOk()
            ->assertSee('Costo promedio')->assertSee('115.0000')->assertSee('Registrar entrada')->assertSee('Ajustar existencia');
        $this->assertSame(4, DB::table('eventos_auditoria')->where('entidad_tipo', 'material')->where('entidad_id', $material->id)->count());
        $this->assertStringNotContainsString('115', (string) DB::table('eventos_auditoria')->where('entidad_tipo', 'material')->pluck('valores')->implode(' '));
    }

    public function test_validaciones_de_alta_codigo_unico_y_reorden_no_menor_que_minimo(): void
    {
        $this->crearMaterial($this->supervisor);
        $this->actingAs($this->supervisor)->post(route('materiales.store'), [
            'codigo' => 'FIL-ACE-01', 'nombre' => 'Otro', 'unidad' => 'unidades', 'area_id' => $this->areaA->id, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrors('codigo');
        $this->actingAs($this->supervisor)->post(route('materiales.store'), [
            'codigo' => 'X-1', 'nombre' => 'Cable', 'unidad' => 'metros', 'area_id' => $this->areaA->id, 'stock_minimo' => '10',
            'punto_reorden' => '5', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrors('punto_reorden');
        $this->actingAs($this->supervisor)->post(route('materiales.store'), [
            'codigo' => 'X-2', 'nombre' => 'Cable', 'unidad' => '$$', 'area_id' => $this->areaA->id, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrors('unidad');
        // Área ajena y proceso de otra área.
        $this->actingAs($this->supervisor)->post(route('materiales.store'), [
            'codigo' => 'X-3', 'nombre' => 'Cable', 'unidad' => 'metros', 'area_id' => $this->areaB->id, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrors('area_id');
        $this->actingAs($this->supervisor)->post(route('materiales.store'), [
            'codigo' => 'X-4', 'nombre' => 'Cable', 'unidad' => 'metros', 'area_id' => $this->areaA->id, 'proceso_id' => $this->hidro->id,
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrors('proceso_id');
        $this->assertSame(1, Material::query()->count());
    }

    public function test_alta_idempotente_con_el_mismo_token(): void
    {
        $token = (string) Str::uuid();
        $datos = ['codigo' => 'ACE-15W40', 'nombre' => 'Aceite 15W40', 'unidad' => 'litros', 'area_id' => $this->areaA->id, 'token_envio' => $token];
        $this->actingAs($this->supervisor)->post(route('materiales.store'), $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('materiales.store'), $datos)->assertSessionHasNoErrors();
        $this->assertSame(1, Material::query()->count());
    }

    public function test_administrador_consulta_sin_gestionar_ni_ver_costos_salvo_revision_del_asesor(): void
    {
        $material = $this->crearMaterial($this->supervisor);
        $this->entrada($material, '10', '100');

        $this->actingAs($this->admin)->get(route('materiales.index'))->assertOk()->assertSee('FIL-ACE-01')->assertDontSee('Nuevo material');
        $this->actingAs($this->admin)->get(route('materiales.show', $material))->assertOk()
            ->assertDontSee('Costo promedio')->assertDontSee('100.0000')->assertDontSee('Registrar entrada');
        $this->actingAs($this->admin)->get(route('materiales.create'))->assertForbidden();
        $this->entrada($material, '1', null, $this->admin)->assertForbidden();

        config(['revision.administrador_gestiona_inventario' => true]);
        $this->actingAs($this->admin)->get(route('materiales.create'))->assertOk();
        $this->entrada($material, '1', null, $this->admin)->assertSessionHasNoErrors();
        $this->entrada($material, '1', '50', $this->admin)->assertSessionHasErrors('costo_unitario', null, 'entrada');
        $this->assertSame('11.000', (string) Cantidades::de($material->fresh()->existencia));
    }

    public function test_alcance_de_lectura_por_rol_y_manipulacion_de_ids(): void
    {
        $material = $this->crearMaterial($this->supervisor);
        $sinProceso = $this->crearMaterial($this->supervisor, ['codigo' => 'TRAPO', 'nombre' => 'Trapo industrial', 'proceso_id' => '']);

        // Versión reducida: el Auditor consulta todo el inventario.
        $this->actingAs($this->auditor)->get(route('materiales.index'))->assertOk()->assertSee('FIL-ACE-01')->assertSee('Trapo industrial');
        $this->actingAs($this->auditor)->get(route('materiales.show', $material))->assertOk()->assertSee('Costo promedio')->assertDontSee('Registrar entrada');
        $this->actingAs($this->auditor)->get(route('materiales.show', $sinProceso))->assertOk();
        $this->actingAs($this->operador)->get(route('materiales.show', $sinProceso))->assertOk()->assertDontSee('Costo promedio');
        $this->actingAs($this->operador)->get(route('materiales.edit', $material))->assertForbidden();
        $this->entrada($material, '1', null, $this->operador)->assertForbidden();

        $this->actingAs($this->ajeno)->get(route('materiales.index'))->assertOk()->assertDontSee('FIL-ACE-01');
        $this->actingAs($this->ajeno)->get(route('materiales.show', $material))->assertForbidden();
        $this->entrada($material, '1', null, $this->ajeno)->assertForbidden();
        $this->actingAs($this->ajeno)->put(route('materiales.update', $material), ['nombre' => 'X', 'unidad' => 'u', 'area_id' => $this->areaB->id, 'version' => 1])
            ->assertForbidden();

        $this->operador->forceFill(['activo' => false])->save();
        $this->actingAs($this->operador)->get(route('materiales.index'))->assertRedirect();
    }

    public function test_operador_consume_y_devuelve_desde_su_actividad_sin_superar_saldo_ni_lo_usado(): void
    {
        $material = $this->crearMaterial($this->supervisor);
        $this->entrada($material, '10', '100');
        $actividad = $this->actividad();

        $this->actingAs($this->operador)->get(route('actividades.show', $actividad))->assertOk()
            ->assertSee('Materiales usados')->assertSee('Registrar consumo')->assertDontSee('Costo de materiales');
        $this->usar($actividad, $material, 'consumo', '4')->assertRedirect()->assertSessionHasNoErrors();
        $this->usar($actividad, $material, 'consumo', '7')->assertSessionHasErrors('cantidad', null, 'consumo');
        $this->usar($actividad, $material, 'devolucion', '5')->assertSessionHasErrors('cantidad', null, 'devolucion');
        $this->usar($actividad, $material, 'devolucion', '1.5')->assertSessionHasNoErrors();

        $material->refresh();
        $this->assertSame('7.500', (string) Cantidades::de($material->existencia));
        $this->assertSame((string) Cantidades::de($material->existencia), $this->saldoDelLibro($material));
        $this->assertSame(2, MovimientoMaterial::query()->where('actividad_id', $actividad->id)->count());

        $this->actingAs($this->supervisor)->get(route('actividades.show', $actividad))->assertOk()
            ->assertSee('Costo de materiales')->assertSee('250.00'); // 2.5 × 100
    }

    public function test_consumo_rechazado_fuera_de_contexto_area_o_responsable(): void
    {
        $material = $this->crearMaterial($this->supervisor);
        $this->entrada($material, '10', '100');
        $ajenoMaterial = $this->crearMaterial($this->ajeno, ['codigo' => 'HID-01', 'area_id' => $this->areaB->id, 'proceso_id' => $this->hidro->id]);
        $this->entrada($ajenoMaterial, '10', null, $this->ajeno);

        $actividad = $this->actividad();
        // Material de otra área por manipulación del ID.
        $this->usar($actividad, $ajenoMaterial, 'consumo', '1')->assertSessionHasErrors('material_id', null, 'consumo');
        // Otro operador (no responsable) y Auditor.
        $otro = User::factory()->rol('operador')->create(['area_id' => $this->areaA->id]);
        $this->elec->usuarios()->attach($otro, ['activo' => true]);
        $this->usar($actividad, $material, 'consumo', '1', $otro)->assertForbidden();
        $this->usar($actividad, $material, 'consumo', '1', $this->auditor)->assertForbidden();
        // Actividad terminal.
        $cerrada = $this->actividad(EstadoActividad::Completada);
        $this->usar($cerrada, $material, 'consumo', '1')->assertForbidden();
        // Material inactivo.
        $this->actingAs($this->supervisor)->patch(route('materiales.estado', $material), ['activo' => 0, 'motivo' => 'Producto descontinuado'])->assertSessionHasNoErrors();
        $this->usar($actividad, $material, 'consumo', '1')->assertSessionHasErrors('material_id', null, 'consumo');
        $this->assertSame(0, MovimientoMaterial::query()->whereNotNull('actividad_id')->count());
    }

    public function test_consumo_desde_mantenimiento_del_responsable_y_bloqueo_al_cerrar(): void
    {
        $material = $this->crearMaterial($this->supervisor);
        $this->entrada($material, '10', '20');
        $mantenimiento = $this->mantenimiento();

        $this->actingAs($this->operador)->get(route('mantenimientos.show', $mantenimiento))->assertOk()->assertSee('Registrar consumo');
        $this->usar($mantenimiento, $material, 'consumo', '3')->assertSessionHasNoErrors();
        $this->assertSame(1, MovimientoMaterial::query()->where('mantenimiento_id', $mantenimiento->id)->count());

        $mantenimiento->forceFill(['estado' => EstadoMantenimiento::Finalizado])->save();
        $this->usar($mantenimiento, $material, 'consumo', '1')->assertForbidden();
        $this->actingAs($this->operador)->get(route('mantenimientos.show', $mantenimiento))->assertOk()
            ->assertSee('Materiales usados')->assertDontSee('Registrar consumo');
    }

    public function test_aviso_de_reorden_a_los_supervisores_una_sola_vez_al_cruzar(): void
    {
        $material = $this->crearMaterial($this->supervisor); // reorden 5
        $this->entrada($material, '8', '10');
        $actividad = $this->actividad();

        $this->usar($actividad, $material, 'consumo', '2')->assertSessionHasNoErrors(); // queda 6
        $this->assertSame(0, $this->supervisor->notifications()->count());
        $this->usar($actividad, $material, 'consumo', '2')->assertSessionHasNoErrors(); // queda 4: cruza
        $this->usar($actividad, $material, 'consumo', '1')->assertSessionHasNoErrors(); // sigue debajo: no repite
        $this->assertSame(1, $this->supervisor->notifications()->where('type', 'material.reorden')->count());
        $this->assertSame(0, $this->ajeno->notifications()->count());

        $this->actingAs($this->supervisor)->get(route('materiales.index', ['alerta' => 'reorden']))->assertOk()->assertSee('FIL-ACE-01')->assertSee('1 por reponer');
    }

    public function test_movimientos_idempotentes_inmutables_y_ajuste_con_motivo(): void
    {
        $material = $this->crearMaterial($this->supervisor);
        $token = (string) Str::uuid();
        foreach ([1, 2] as $_) {
            $this->actingAs($this->supervisor)->post(route('materiales.entrada', $material), ['cantidad' => '5', 'token_envio' => $token])->assertSessionHasNoErrors();
        }
        $this->assertSame(1, MovimientoMaterial::query()->count());

        $this->actingAs($this->supervisor)->post(route('materiales.ajuste', $material), [
            'sentido' => 'resta', 'cantidad' => '1', 'motivo' => 'corto', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrors('motivo', null, 'ajuste');
        $this->actingAs($this->supervisor)->post(route('materiales.ajuste', $material), [
            'sentido' => 'resta', 'cantidad' => '9', 'motivo' => 'Conteo físico de bodega', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrors('cantidad', null, 'ajuste');
        $this->actingAs($this->supervisor)->post(route('materiales.ajuste', $material), [
            'sentido' => 'resta', 'cantidad' => '1', 'motivo' => 'Conteo físico de bodega', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $this->assertSame(TipoMovimientoMaterial::AjusteSalida, MovimientoMaterial::query()->latest('id')->first()->tipo);
        $this->assertSame('4.000', $this->saldoDelLibro($material));

        $this->expectException(LogicException::class);
        MovimientoMaterial::query()->first()->forceFill(['cantidad' => '99'])->save();
    }

    public function test_menu_muestra_materiales_en_gestion_de_inventario(): void
    {
        $this->actingAs($this->operador)->get(route('materiales.index'))->assertOk()
            ->assertSeeInOrder(['Gestión de inventario', 'Recursos y reservas', 'Materiales']);
    }
}
