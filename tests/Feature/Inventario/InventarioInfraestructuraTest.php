<?php

namespace Tests\Feature\Inventario;

use App\Actions\Inventario\RegistrarMovimientoMaterial;
use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\Operacion;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/** Versión reducida, etapa 4: inventario por infraestructura y lotes bloqueados fuera de las salidas. */
class InventarioInfraestructuraTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    protected User $admin;

    protected User $supervisor;

    protected User $operador;

    protected User $operadorOtra;

    protected User $supervisorOtra;

    protected Area $area;

    protected InfraestructuraCritica $dc;

    protected InfraestructuraCritica $planta;

    protected Activo $ups;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $otra = Area::factory()->create();
        $elec = $this->proceso(['codigo' => 'ELEC', 'area_id' => $this->area->id]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->supervisorOtra = User::factory()->rol('supervisor')->create(['area_id' => $otra->id]);
        $this->area->supervisores()->attach($this->supervisor->id);
        $otra->supervisores()->attach($this->supervisorOtra->id);
        $this->dc = $this->infra('DC-1', $this->area, $this->supervisor);
        $this->planta = $this->infra('PL-1', $otra, $this->supervisorOtra);
        $this->operador = User::factory()->rol('operador')->create(['area_id' => $this->area->id, 'infraestructura_base_id' => $this->dc->id]);
        $this->operadorOtra = User::factory()->rol('operador')->create(['area_id' => $otra->id, 'infraestructura_base_id' => $this->planta->id]);
        $elec->usuarios()->attach($this->supervisor, ['activo' => true]);
        $this->ups = $this->activo($elec, $this->tipo([$elec]), ['codigo' => 'UPS-1', 'infraestructura_id' => $this->dc->id]);
        (new Moneda)->forceFill(['codigo' => 'HNL', 'nombre' => 'Lempira', 'activo' => true, 'creado_por_id' => $this->admin->id])->save();
    }

    protected function infra(string $codigo, Area $area, User $supervisor): InfraestructuraCritica
    {
        $infra = new InfraestructuraCritica;
        $infra->forceFill(['codigo' => $codigo, 'nombre' => 'Infraestructura '.$codigo, 'area_id' => $area->id, 'criticidad' => 'alta',
            'estado' => 'operativa', 'supervisor_id' => $supervisor->id, 'creado_por_id' => $this->admin->id])->save();

        return $infra;
    }

    protected function material(array $cambios = []): Material
    {
        $this->actingAs($this->supervisor)->post(route('materiales.store'), $cambios + ['codigo' => 'BAT-'.Str::upper(Str::random(5)), 'nombre' => 'Batería 12 V', 'unidad' => 'unidades',
            'area_id' => $this->area->id, 'infraestructura_id' => $this->dc->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

        return Material::query()->latest('id')->firstOrFail();
    }

    protected function entrada(Material $material, string $cantidad, ?string $lote = null): void
    {
        $this->actingAs($this->supervisor)->post(route('materiales.entrada', $material), ['cantidad' => $cantidad, 'costo_unitario' => '10',
            'token_envio' => (string) Str::uuid()] + ($lote ? ['lote' => $lote] : []))->assertSessionHasNoErrors();
    }

    protected function correctivo(): Mantenimiento
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $this->ups->id, 'tipo' => 'correctivo',
            'nombre' => 'Cambio de baterías', 'fecha_programada' => '2026-03-02', 'responsable_id' => $this->operador->id])->assertSessionHasNoErrors();
        $m = Mantenimiento::query()->latest('id')->firstOrFail();
        $this->actingAs($this->supervisor)->patch(route('mantenimientos.estado', $m), ['estado' => 'aprobado'])->assertSessionHasNoErrors();

        return $m;
    }

    public function test_el_inventario_pertenece_a_la_infraestructura(): void
    {
        $material = $this->material();
        $this->assertSame($this->dc->id, (int) $material->infraestructura_id);
        $this->actingAs($this->supervisor)->post(route('materiales.store'), ['codigo' => 'CAB-1', 'nombre' => 'Cable', 'unidad' => 'metros', 'area_id' => $this->area->id,
            'infraestructura_id' => $this->planta->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('infraestructura_id');

        // Quien trabaja en la infraestructura lo ve; el operador y el Supervisor de otra, no; el Auditor, sí.
        $this->actingAs($this->operador)->get(route('materiales.index'))->assertOk()->assertSee('Batería 12 V');
        $this->actingAs($this->operadorOtra)->get(route('materiales.index'))->assertOk()->assertDontSee('Batería 12 V');
        $this->actingAs($this->supervisorOtra)->get(route('materiales.show', $material))->assertForbidden();
        $this->actingAs(User::factory()->rol('auditor')->create())->get(route('materiales.index'))->assertOk()->assertSee('Batería 12 V');
    }

    public function test_un_lote_bloqueado_no_sale_en_el_consumo(): void
    {
        $material = $this->material(['controla_lotes' => '1']);
        $this->entrada($material, '5', 'L-ANT');
        $this->entrada($material, '5', 'L-NUE');
        $antiguo = $material->lotes()->where('lote', 'L-ANT')->firstOrFail();
        $antiguo->forceFill(['estado' => 'bloqueado'])->save();
        $m = $this->correctivo();

        app(RegistrarMovimientoMaterial::class)->consumo($this->operador, $material->fresh(), $m, ['cantidad' => '3', 'token_envio' => (string) Str::uuid()]);
        $existencias = $material->lotes()->get()->mapWithKeys(fn ($l) => [$l->lote => (string) Cantidades::de($l->existencia)])->all();
        $this->assertSame(['L-ANT' => '5.000', 'L-NUE' => '2.000'], $existencias);

        $this->expectException(ValidationException::class);
        app(RegistrarMovimientoMaterial::class)->consumo($this->operador, $material->fresh(), $m, ['cantidad' => '3', 'token_envio' => (string) Str::uuid()]);
    }
}
