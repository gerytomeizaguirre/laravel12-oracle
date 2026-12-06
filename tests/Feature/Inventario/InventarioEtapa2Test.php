<?php

namespace Tests\Feature\Inventario;

use App\Enums\EstadoConteo;
use App\Enums\EstadoTraslado;
use App\Enums\TipoMovimientoMaterial;
use App\Models\Almacen;
use App\Models\Area;
use App\Models\ConteoInventario;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\MovimientoMaterial;
use App\Models\Proceso;
use App\Models\TrasladoMaterial;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use App\Support\Zona;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Inventario por infraestructura: almacenes, lotes y vencimientos (FEFO), transferencias entre infraestructuras que
 * recibe el Supervisor del destino, conteo físico del Supervisor en funciones e informe M11 de movimientos.
 */
class InventarioEtapa2Test extends TestCase
{
    use ContextoActivos, ContextoInfraestructura, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $destino;

    private Area $areaA;

    private Area $areaB;

    private Proceso $elec;

    private Proceso $hidro;

    private InfraestructuraCritica $infraA;

    private InfraestructuraCritica $infraB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->administrador()->create();
        [$this->areaA, $this->areaB] = [Area::factory()->create(['nombre' => 'Área A']), Area::factory()->create(['nombre' => 'Área B'])];
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Eléctrico', 'area_id' => $this->areaA->id]);
        $this->hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $this->areaB->id]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $this->areaA->id]);
        $this->areaA->supervisores()->attach([$this->supervisor->id]);
        $this->operador = User::factory()->rol('operador')->create(['area_id' => $this->areaA->id]);
        foreach ([$this->supervisor, $this->operador] as $u) {
            $this->elec->usuarios()->attach($u, ['activo' => true]);
        }
        $this->destino = User::factory()->rol('supervisor')->create(['area_id' => $this->areaB->id]);
        $this->areaB->supervisores()->attach($this->destino->id);
        $this->hidro->usuarios()->attach($this->destino, ['activo' => true]);
        // Versión reducida: cada Supervisor es titular de una infraestructura con su propio inventario.
        $this->infraA = $this->crearInfraestructura($this->supervisor, ['area_id' => $this->areaA->id]);
        $this->infraB = $this->crearInfraestructura($this->destino, ['area_id' => $this->areaB->id]);
        $this->operador->forceFill(['infraestructura_base_id' => $this->infraA->id])->save();
        (new Moneda)->forceFill(['codigo' => 'GTQ', 'nombre' => 'Quetzal', 'activo' => true, 'creado_por_id' => $this->admin->id])->save();
    }

    private function material(User $actor, array $cambios = []): Material
    {
        $this->actingAs($actor)->post(route('materiales.store'), $cambios + [
            'codigo' => 'REA-'.Str::upper(Str::random(5)), 'nombre' => 'Reactivo', 'unidad' => 'litros', 'infraestructura_id' => $this->infraA->id,
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors()->assertRedirect();

        return Material::query()->latest('id')->firstOrFail();
    }

    private function entrada(Material $material, string $cantidad, array $extra = [], ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->supervisor)->post(route('materiales.entrada', $material),
            $extra + ['cantidad' => $cantidad, 'costo_unitario' => '10', 'token_envio' => (string) Str::uuid()]);
    }

    private function existencia(Material $material): string
    {
        return (string) Cantidades::de($material->fresh()->existencia);
    }

    /** @return array<string, string> lote => existencia */
    private function lotes(Material $material): array
    {
        return $material->fresh()->lotes->mapWithKeys(fn ($l) => [$l->lote => (string) Cantidades::de($l->existencia)])->all();
    }

    private function actividad(): Mantenimiento
    {
        $activo = $this->activo($this->elec, $this->tipo([$this->elec]), ['infraestructura_id' => $this->infraA->id]);
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), [
            'activo_id' => $activo->id, 'tipo' => 'preventivo', 'nombre' => 'Preventivo con lotes', 'periodicidad' => 'mensual',
            'fecha_programada' => now()->toDateString(), 'responsable_id' => $this->operador->id,
        ])->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
    }

    public function test_almacenes_por_infraestructura_y_material_solo_en_almacen_de_su_infraestructura(): void
    {
        $this->actingAs($this->supervisor)->post(route('almacenes.store'), ['codigo' => 'ALM-A', 'nombre' => 'Bodega A', 'infraestructura_id' => $this->infraA->id,
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $almacenA = Almacen::query()->where('codigo', 'ALM-A')->firstOrFail();
        // El Supervisor de otra infraestructura no crea almacenes en esta; el Operador no crea almacenes.
        $this->actingAs($this->destino)->post(route('almacenes.store'), ['codigo' => 'ALM-X', 'nombre' => 'Ajeno', 'infraestructura_id' => $this->infraA->id,
            'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('infraestructura_id');
        $this->actingAs($this->operador)->get(route('almacenes.create'))->assertForbidden();
        $this->actingAs($this->destino)->post(route('almacenes.store'), ['codigo' => 'ALM-B', 'nombre' => 'Bodega B', 'infraestructura_id' => $this->infraB->id,
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $almacenB = Almacen::query()->where('codigo', 'ALM-B')->firstOrFail();

        $material = $this->material($this->supervisor, ['almacen_id' => $almacenA->id]);
        $this->assertSame($almacenA->id, (int) $material->almacen_id);
        // Un material no se asigna al almacén de otra infraestructura.
        $this->actingAs($this->supervisor)->post(route('materiales.store'), ['codigo' => 'MAL-01', 'nombre' => 'Mal', 'unidad' => 'unidades',
            'infraestructura_id' => $this->infraA->id, 'almacen_id' => $almacenB->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('almacen_id');
        // No se inactiva un almacén con materiales activos.
        $this->actingAs($this->supervisor)->patch(route('almacenes.estado', $almacenA), ['activo' => 0])->assertSessionHasErrors('activo');
        $this->assertTrue((bool) $almacenA->fresh()->activo);

        $this->actingAs($this->supervisor)->get(route('almacenes.index'))->assertOk()->assertSee('ALM-A')->assertDontSee('ALM-B');
        $this->actingAs($this->supervisor)->get(route('materiales.index', ['almacen_id' => $almacenA->id]))->assertOk()->assertSee($material->codigo);
    }

    public function test_lotes_fefo_vencidos_y_devolucion_al_lote_consumido(): void
    {
        $material = $this->material($this->supervisor, ['controla_lotes' => '1']);
        $this->assertTrue($material->controla_lotes);
        // Sin lote no entra; un lote ya vencido tampoco.
        $this->entrada($material, '5')->assertSessionHasErrors('lote', null, 'entrada');
        $this->entrada($material, '5', ['lote' => 'L-OLD', 'vence' => now(Zona::ZONA)->subDay()->toDateString()])->assertSessionHasErrors('vence', null, 'entrada');
        $this->entrada($material, '5', ['lote' => 'l-largo', 'vence' => now(Zona::ZONA)->addDays(60)->toDateString()])->assertSessionHasNoErrors();
        $this->entrada($material, '3', ['lote' => 'L-CORTO', 'vence' => now(Zona::ZONA)->addDays(10)->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(['L-CORTO' => '3.000', 'L-LARGO' => '5.000'], $this->lotes($material));
        // El mismo lote con otro vencimiento se rechaza.
        $this->entrada($material, '1', ['lote' => 'L-CORTO', 'vence' => now(Zona::ZONA)->addDays(11)->toDateString()])->assertSessionHasErrors('vence', null, 'entrada');

        // FEFO: el consumo toma primero el lote que vence antes.
        $actividad = $this->actividad();
        $this->actingAs($this->operador)->post(route('mantenimientos.materiales', [$actividad, 'consumo']), [
            'material_id' => $material->id, 'cantidad' => '4', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(['L-CORTO' => '0.000', 'L-LARGO' => '4.000'], $this->lotes($material));
        $consumo = MovimientoMaterial::query()->where('tipo', TipoMovimientoMaterial::Consumo)->latest('id')->firstOrFail();
        $this->assertEquals(['L-CORTO' => '3.000', 'L-LARGO' => '1.000'],
            $consumo->lotes->mapWithKeys(fn ($l) => [$l->lote => (string) Cantidades::de($l->pivot->cantidad)])->all());

        // La devolución vuelve a los lotes consumidos en ese trabajo (primero al que vence después).
        $this->actingAs($this->operador)->post(route('mantenimientos.materiales', [$actividad, 'devolucion']), [
            'material_id' => $material->id, 'cantidad' => '2', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame('6.000', $this->existencia($material));
        $this->assertSame('6.000', (string) Cantidades::sumar(...array_values($this->lotes($material))));

        // Un lote vencido no se consume (aunque haya existencia), pero sí sale en un ajuste.
        DB::table('lotes_material')->where('material_id', $material->id)->update(['vence' => now(Zona::ZONA)->subDay()->toDateString()]);
        $this->actingAs($this->operador)->post(route('mantenimientos.materiales', [$actividad, 'consumo']), [
            'material_id' => $material->id, 'cantidad' => '1', 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors();
        $this->assertSame('6.000', $this->existencia($material));
        $this->actingAs($this->supervisor)->get(route('materiales.index', ['alerta' => 'vence']))->assertOk()->assertSee($material->codigo);
        $this->actingAs($this->supervisor)->post(route('materiales.ajuste', $material), ['sentido' => 'resta', 'cantidad' => '6',
            'motivo' => 'Descarte de reactivo vencido', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame('0.000', $this->existencia($material));

        // El control de lotes solo cambia con existencia cero.
        $this->entrada($material, '1', ['lote' => 'L-NUEVO'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->put(route('materiales.update', $material), ['nombre' => 'Reactivo', 'unidad' => 'litros',
            'controla_lotes' => '0', 'version' => $material->fresh()->version])->assertSessionHasErrors('controla_lotes');
        $this->assertTrue($material->fresh()->controla_lotes);
    }

    public function test_transferencia_entre_infraestructuras_la_recibe_el_destino_y_cancelar_devuelve(): void
    {
        $origen = $this->material($this->supervisor);
        $this->entrada($origen, '10', ['costo_unitario' => '12.5'])->assertSessionHasNoErrors();
        $destinoMaterial = $this->material($this->destino, ['infraestructura_id' => $this->infraB->id, 'codigo' => 'REA-B']);
        $otraUnidad = $this->material($this->destino, ['infraestructura_id' => $this->infraB->id, 'codigo' => 'REA-KG', 'unidad' => 'kilogramos']);

        // El Operador no envía; el Administrador tampoco tiene la custodia.
        $this->actingAs($this->operador)->post(route('traslados-material.store', $origen), ['infraestructura_destino_id' => $this->infraB->id, 'cantidad' => '1',
            'motivo' => 'Apoyo al área B', 'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->supervisor)->post(route('traslados-material.store', $origen), ['infraestructura_destino_id' => $this->infraB->id, 'cantidad' => '11',
            'motivo' => 'Apoyo al área B', 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('cantidad', null, 'traslado');
        $this->actingAs($this->supervisor)->post(route('traslados-material.store', $origen), ['infraestructura_destino_id' => $this->infraB->id, 'cantidad' => '4',
            'motivo' => 'Apoyo al área B', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $traslado = TrasladoMaterial::query()->latest('id')->firstOrFail();
        $this->assertSame(EstadoTraslado::EnTransito, $traslado->estado);
        $this->assertSame('6.000', $this->existencia($origen));
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->destino->id, 'type' => 'traslado.enviado']);

        // Quien envía no recibe; tampoco se recibe en un material incompatible o de otra infraestructura.
        $this->actingAs($this->supervisor)->post(route('traslados-material.recibir', $traslado), ['material_destino_id' => $destinoMaterial->id])->assertForbidden();
        $this->actingAs($this->destino)->post(route('traslados-material.recibir', $traslado), ['material_destino_id' => $otraUnidad->id])
            ->assertSessionHasErrors('material_destino_id');
        $this->actingAs($this->destino)->post(route('traslados-material.recibir', $traslado), ['material_destino_id' => $origen->id])
            ->assertSessionHasErrors('material_destino_id');
        $this->actingAs($this->destino)->get(route('traslados-material.show', $traslado))->assertOk()->assertSee('REA-B')->assertDontSee('REA-KG');
        $this->actingAs($this->destino)->post(route('traslados-material.recibir', $traslado), ['material_destino_id' => $destinoMaterial->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoTraslado::Recibido, $traslado->fresh()->estado);
        $this->assertSame('4.000', $this->existencia($destinoMaterial));
        // Viaja al costo promedio del origen.
        $this->assertSame('12.5000', (string) Cantidades::costo($destinoMaterial->fresh()->costo_promedio));

        // Cancelar devuelve la existencia al origen.
        $this->actingAs($this->supervisor)->post(route('traslados-material.store', $origen), ['infraestructura_destino_id' => $this->infraB->id, 'cantidad' => '2',
            'motivo' => 'Segundo envío', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $segundo = TrasladoMaterial::query()->latest('id')->firstOrFail();
        $this->assertSame('4.000', $this->existencia($origen));
        $this->actingAs($this->supervisor)->post(route('traslados-material.cancelar', $segundo), ['motivo_cancelacion' => 'Ya no lo necesitan'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoTraslado::Cancelado, $segundo->fresh()->estado);
        $this->assertSame('6.000', $this->existencia($origen));
        $this->assertSame(2, MovimientoMaterial::query()->where('material_id', $origen->id)->where('tipo', TipoMovimientoMaterial::TrasladoSalida)->count());
        $this->assertSame(1, MovimientoMaterial::query()->where('material_id', $origen->id)->where('tipo', TipoMovimientoMaterial::TrasladoEntrada)->count());
        $this->actingAs($this->supervisor)->post(route('traslados-material.recibir', $segundo), ['material_destino_id' => $destinoMaterial->id])->assertForbidden();
    }

    public function test_conteo_fisico_del_supervisor_en_funciones_crea_ajustes(): void
    {
        $a = $this->material($this->supervisor, ['codigo' => 'MAT-A']);
        $b = $this->material($this->supervisor, ['codigo' => 'MAT-B']);
        $this->entrada($a, '10')->assertSessionHasNoErrors();
        $this->entrada($b, '5')->assertSessionHasNoErrors();

        $this->actingAs($this->operador)->get(route('conteos-inventario.index'))->assertForbidden();
        $this->actingAs($this->supervisor)->post(route('conteos-inventario.store'), ['infraestructura_id' => $this->infraA->id, 'token_envio' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
        $conteo = ConteoInventario::query()->with('lineas')->latest('id')->firstOrFail();
        $this->assertSame(2, $conteo->lineas->count());
        // Un solo conteo vigente por infraestructura y almacén; el Supervisor de otra infraestructura no la cuenta.
        $this->actingAs($this->destino)->post(route('conteos-inventario.store'), ['infraestructura_id' => $this->infraA->id, 'token_envio' => (string) Str::uuid()])
            ->assertSessionHasErrors('infraestructura_id');
        $this->actingAs($this->supervisor)->post(route('conteos-inventario.store'), ['infraestructura_id' => $this->infraA->id, 'token_envio' => (string) Str::uuid()])
            ->assertSessionHasErrors();

        $linea = fn (Material $m) => $conteo->lineas->firstWhere('material_id', $m->id)->id;
        // Incompleto: no se presenta.
        $this->actingAs($this->supervisor)->put(route('conteos-inventario.update', $conteo), ['version' => $conteo->version, 'accion' => 'presentar',
            'cantidades' => [$linea($a) => '8']])->assertSessionHasErrors();
        $conteo->refresh();
        $this->actingAs($this->supervisor)->put(route('conteos-inventario.update', $conteo), ['version' => $conteo->version, 'accion' => 'presentar',
            'cantidades' => [$linea($a) => '8', $linea($b) => '6.5']])->assertSessionHasNoErrors();
        $conteo->refresh();
        $this->assertSame(EstadoConteo::Presentado, $conteo->estado);
        // Versión reducida: cada infraestructura tiene un único responsable, que también aprueba; el ajeno no.
        $this->actingAs($this->destino)->post(route('conteos-inventario.aprobar', $conteo))->assertForbidden();
        // Movimientos durante el conteo no cambian la diferencia calculada contra la foto de apertura.
        $this->entrada($a, '1')->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('conteos-inventario.aprobar', $conteo))->assertSessionHasNoErrors();
        $this->assertSame(EstadoConteo::Aprobado, $conteo->fresh()->estado);
        $this->assertSame('9.000', $this->existencia($a));
        $this->assertSame('6.500', $this->existencia($b));
        $this->assertSame(2, MovimientoMaterial::query()->where('conteo_inventario_id', $conteo->id)->count());
        $this->actingAs($this->supervisor)->post(route('conteos-inventario.aprobar', $conteo))->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('conteos-inventario.show', $conteo))->assertOk()->assertSee('Ajustado');
    }

    public function test_conteo_devuelto_vuelve_a_contarse_y_anulado_no_ajusta(): void
    {
        $a = $this->material($this->supervisor, ['codigo' => 'MAT-A']);
        $this->entrada($a, '3')->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('conteos-inventario.store'), ['infraestructura_id' => $this->infraA->id, 'token_envio' => (string) Str::uuid()]);
        $conteo = ConteoInventario::query()->with('lineas')->latest('id')->firstOrFail();
        $this->actingAs($this->supervisor)->put(route('conteos-inventario.update', $conteo), ['version' => $conteo->version, 'accion' => 'presentar',
            'cantidades' => [$conteo->lineas->first()->id => '0']])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('conteos-inventario.cerrar', [$conteo, 'devolver']), ['motivo' => 'Recontar la estantería 2'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoConteo::Abierto, $conteo->fresh()->estado);
        $this->actingAs($this->supervisor)->post(route('conteos-inventario.cerrar', [$conteo, 'anular']), ['motivo' => 'Se repetirá el mes próximo'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoConteo::Anulado, $conteo->fresh()->estado);
        $this->assertSame('3.000', $this->existencia($a));
    }

    public function test_informe_de_movimientos_respeta_alcance_y_costos(): void
    {
        $a = $this->material($this->supervisor, ['codigo' => 'MAT-VIS']);
        $this->entrada($a, '3')->assertSessionHasNoErrors();
        $b = $this->material($this->destino, ['codigo' => 'MAT-AJE', 'infraestructura_id' => $this->infraB->id]);
        $this->entrada($b, '2', [], $this->destino)->assertSessionHasNoErrors();

        $this->actingAs($this->supervisor)->get(route('reportes.index', ['reporte' => 'inventario']))->assertOk()
            ->assertSee('MAT-VIS')->assertDontSee('MAT-AJE')->assertSee('Costo unitario');
        $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'inventario']))->assertOk()
            ->assertSee('MAT-VIS')->assertDontSee('Costo unitario');
        foreach (['pdf', 'xlsx'] as $formato) {
            $this->actingAs($this->supervisor)->get(route('reportes.exportar', ['reporte' => 'inventario', 'formato' => $formato]))->assertOk();
        }
    }
}
