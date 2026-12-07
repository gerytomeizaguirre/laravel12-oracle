<?php

namespace Tests\Feature\Inventario;

use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\SolicitudMaterial;
use App\Models\TareaTrabajo;
use App\Models\TrasladoMaterial;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/** Versión reducida, etapa 4: inventario por infraestructura y lotes bloqueados fuera de las salidas. */
class InventarioInfraestructuraTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    protected User $admin;

    protected User $supervisor;

    protected User $operador;

    protected User $operadorOtra;

    protected User $supervisorOtra;

    protected InfraestructuraCritica $dc;

    protected InfraestructuraCritica $planta;

    protected Activo $ups;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->supervisor = $this->crearSupervisor();
        $this->supervisorOtra = $this->crearSupervisor();
        $this->dc = $this->crearInfraestructura($this->supervisor, ['codigo' => 'DC-1', 'nombre' => 'Infraestructura DC-1']);
        $this->planta = $this->crearInfraestructura($this->supervisorOtra, ['codigo' => 'PL-1', 'nombre' => 'Infraestructura PL-1']);
        $this->operador = $this->crearOperador($this->dc);
        $this->operadorOtra = $this->crearOperador($this->planta);
        $this->ups = $this->crearActivo($this->dc, null, ['codigo' => 'UPS-1']);
        (new Moneda)->forceFill(['codigo' => 'HNL', 'nombre' => 'Lempira', 'activo' => true, 'creado_por_id' => $this->admin->id])->save();
    }

    protected function material(array $cambios = []): Material
    {
        $this->actingAs($this->supervisor)->post(route('materiales.store'), $cambios + ['codigo' => 'BAT-'.Str::upper(Str::random(5)), 'nombre' => 'Batería 12 V', 'unidad' => 'unidades',
            'infraestructura_id' => $this->dc->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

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
            'nombre' => 'Cambio de baterías', 'fecha_programada' => '2026-03-02'])->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
    }

    protected function tareaDe(Mantenimiento $m): TareaTrabajo
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.tareas.store', $m), ['descripcion' => 'Reemplazar baterías',
            'responsable_id' => $this->operador->id, 'fecha_prevista' => '2026-03-02'])->assertSessionHasNoErrors();

        return TareaTrabajo::query()->latest('id')->firstOrFail();
    }

    public function test_el_inventario_pertenece_a_la_infraestructura(): void
    {
        $material = $this->material();
        $this->assertSame($this->dc->id, (int) $material->infraestructura_id);
        $this->actingAs($this->supervisor)->post(route('materiales.store'), ['codigo' => 'CAB-1', 'nombre' => 'Cable', 'unidad' => 'metros',
            'infraestructura_id' => $this->planta->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('infraestructura_id');

        // Quien trabaja en la infraestructura lo ve; el operador y el Supervisor de otra, no; el Administrador, sí.
        $this->actingAs($this->operador)->get(route('materiales.index'))->assertOk()->assertSee('Batería 12 V');
        $this->actingAs($this->operadorOtra)->get(route('materiales.index'))->assertOk()->assertDontSee('Batería 12 V');
        $this->actingAs($this->supervisorOtra)->get(route('materiales.show', $material))->assertForbidden();
        $this->actingAs($this->admin)->get(route('materiales.index'))->assertOk()->assertSee('Batería 12 V');
    }

    public function test_solicitud_de_materiales_autorizada_parcial_entregada_y_cerrada_con_devolucion(): void
    {
        $bateria = $this->material();
        $cable = $this->material(['nombre' => 'Cable de poder', 'unidad' => 'metros']);
        $this->entrada($bateria, '20');
        $m = $this->correctivo();
        $tarea = $this->tareaDe($m);

        // El operador de la tarea pide desde ella; el Supervisor no pide.
        // Compra desde la tarea.
        $this->actingAs($this->operador)->get(route('tareas-trabajo.show', $tarea))->assertOk()->assertSee('data-formulario-solicitud-material', false)
            ->assertSee(route('solicitudes-compra.create', ['mantenimiento' => $m->id]), false);
        $this->actingAs($this->operador)->get(route('solicitudes-compra.create', ['mantenimiento' => $m->id]))->assertOk()->assertSee($m->codigo);
        $pedir = fn (User $actor, array $lineas) => $this->actingAs($actor)->post(route('solicitudes-material.store', $tarea),
            ['lineas' => $lineas, 'motivo' => 'Cambio del banco', 'token_envio' => (string) Str::uuid()]);
        $pedir($this->supervisor, [['material_id' => $bateria->id, 'cantidad' => '10']])->assertSessionHasErrors('solicitud');
        $pedir($this->operador, [['material_id' => $bateria->id, 'cantidad' => '0']])->assertSessionHasErrors('lineas.0.cantidad');
        $pedir($this->operador, [['material_id' => $bateria->id, 'cantidad' => '10'], ['material_id' => $cable->id, 'cantidad' => '5']])->assertRedirect();
        $solicitud = SolicitudMaterial::query()->sole();
        $this->assertSame('solicitada', $solicitud->estado->value);
        [$lBat, $lCab] = $solicitud->lineas->all();

        // Decide el Supervisor del mantenimiento: parcial (6 de 10 y el cable en cero).
        $this->actingAs($this->operador)->patch(route('solicitudes-material.decidir', $solicitud), ['autorizadas' => [$lBat->id => '10']])->assertForbidden();
        $this->actingAs($this->supervisorOtra)->get(route('solicitudes-material.show', $solicitud))->assertForbidden();
        $this->actingAs($this->supervisor)->patch(route('solicitudes-material.decidir', $solicitud), ['autorizadas' => [$lBat->id => '12', $lCab->id => '0']])
            ->assertSessionHasErrors("autorizadas.{$lBat->id}");
        $this->actingAs($this->supervisor)->patch(route('solicitudes-material.decidir', $solicitud), ['autorizadas' => [$lBat->id => '6', $lCab->id => '0']])
            ->assertSessionHasNoErrors();
        $this->assertSame('autorizada_parcial', $solicitud->fresh()->estado->value);

        // Entrega: sale del inventario como consumo del mantenimiento.
        $this->actingAs($this->supervisor)->post(route('solicitudes-material.entregar', $solicitud))->assertSessionHasNoErrors();
        $this->assertSame(['entregada', '14.000'], [$solicitud->fresh()->estado->value, (string) Cantidades::de($bateria->fresh()->existencia)]);

        // El operador registra 4 consumidas: las 2 sobrantes vuelven al inventario y la solicitud se cierra.
        $this->actingAs($this->supervisorOtra)->post(route('solicitudes-material.uso', $solicitud), ['consumidas' => [$lBat->id => '4']])->assertForbidden();
        $this->actingAs($this->operador)->post(route('solicitudes-material.uso', $solicitud), ['consumidas' => [$lBat->id => '7']])
            ->assertSessionHasErrors("consumidas.{$lBat->id}");
        $this->actingAs($this->operador)->post(route('solicitudes-material.uso', $solicitud), ['consumidas' => [$lBat->id => '4']])->assertSessionHasNoErrors();
        $lBat->refresh();
        $this->assertSame(['cerrada', '16.000', '4.000', '2.000'], [$solicitud->fresh()->estado->value, (string) Cantidades::de($bateria->fresh()->existencia),
            (string) Cantidades::de($lBat->cantidad_consumida), (string) Cantidades::de($lBat->cantidad_devuelta)]);
        $this->actingAs($this->supervisor)->get(route('solicitudes-material.index'))->assertOk()->assertSee($solicitud->codigo);
    }

    public function test_rechazo_con_motivo_y_entrega_sin_existencia(): void
    {
        $bateria = $this->material();
        $m = $this->correctivo();
        $tarea = $this->tareaDe($m);
        foreach ([1, 2] as $n) {
            $this->actingAs($this->operador)->post(route('solicitudes-material.store', $tarea), ['lineas' => [['material_id' => $bateria->id, 'cantidad' => '3']],
                'token_envio' => (string) Str::uuid()])->assertRedirect();
        }
        [$uno, $dos] = SolicitudMaterial::query()->orderBy('id')->get()->all();
        $linea = $uno->lineas->first();
        $this->actingAs($this->supervisor)->patch(route('solicitudes-material.decidir', $uno), ['autorizadas' => [$linea->id => '0']])->assertSessionHasErrors('motivo_rechazo');
        $this->actingAs($this->supervisor)->patch(route('solicitudes-material.decidir', $uno), ['autorizadas' => [$linea->id => '0'], 'motivo_rechazo' => 'Hay repuesto en el sitio'])
            ->assertSessionHasNoErrors();
        $this->assertSame('rechazada', $uno->fresh()->estado->value);

        // Sin existencia no se entrega nada: se indica gestionar compra o transferencia.
        $this->actingAs($this->supervisor)->patch(route('solicitudes-material.decidir', $dos), ['autorizadas' => [$dos->lineas->first()->id => '3']])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('solicitudes-material.entregar', $dos))->assertSessionHasErrors('entrega');
        $this->assertSame('autorizada', $dos->fresh()->estado->value);
        $this->assertSame('0.000', (string) Cantidades::de($bateria->fresh()->existencia));
    }

    public function test_transferencia_solicitada_autorizada_parcial_20_a_12_y_rechazo(): void
    {
        $destino = $this->material();
        $this->actingAs($this->supervisorOtra)->post(route('materiales.store'), ['codigo' => 'BAT-PL', 'nombre' => 'Batería 12 V (planta)', 'unidad' => 'unidades',
            'infraestructura_id' => $this->planta->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $origen = Material::query()->where('codigo', 'BAT-PL')->firstOrFail();
        $this->actingAs($this->supervisorOtra)->post(route('materiales.entrada', $origen), ['cantidad' => '50', 'costo_unitario' => '10',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

        // El Supervisor de destino pide 20 desde su material.
        $this->actingAs($this->supervisor)->get(route('materiales.show', $destino))->assertOk()->assertSee('data-pedir-transferencia', false)->assertSee('BAT-PL');
        $pedir = fn () => $this->actingAs($this->supervisor)->post(route('traslados-material.solicitar', $destino), ['material_origen_id' => $origen->id,
            'cantidad' => '20', 'motivo' => 'Reposición urgente del banco de baterías', 'token_envio' => (string) Str::uuid()]);
        $pedir()->assertRedirect();
        $traslado = TrasladoMaterial::query()->latest('id')->firstOrFail();
        $this->assertSame(['solicitado', '50.000'], [$traslado->estado->value, (string) Cantidades::de($origen->fresh()->existencia)]);

        // Decide el Supervisor de origen: quien pidió y los operadores no pueden.
        $this->actingAs($this->supervisor)->patch(route('traslados-material.decidir', $traslado), ['cantidad' => '20'])->assertForbidden();
        $this->actingAs($this->operadorOtra)->patch(route('traslados-material.decidir', $traslado), ['cantidad' => '20'])->assertForbidden();
        $this->actingAs($this->supervisorOtra)->get(route('traslados-material.show', $traslado))->assertOk()->assertSee('data-decidir-transferencia', false);
        $this->actingAs($this->supervisorOtra)->patch(route('traslados-material.decidir', $traslado), ['cantidad' => '25'])->assertSessionHasErrors('cantidad');
        $this->actingAs($this->supervisorOtra)->patch(route('traslados-material.decidir', $traslado), ['cantidad' => '12'])->assertSessionHasNoErrors();
        $this->assertSame(['en_transito', '12.000', '38.000'], [$traslado->fresh()->estado->value, (string) Cantidades::de($traslado->fresh()->cantidad),
            (string) Cantidades::de($origen->fresh()->existencia)]);

        // El destino recibe las 12.
        $this->actingAs($this->supervisor)->post(route('traslados-material.recibir', $traslado), ['material_destino_id' => $destino->id])->assertSessionHasNoErrors();
        $this->assertSame(['recibido', '12.000'], [$traslado->fresh()->estado->value, (string) Cantidades::de($destino->fresh()->existencia)]);
        $this->actingAs($this->supervisor)->get(route('traslados-material.show', $traslado))->assertOk()->assertSee('Solicitado: 20');

        // Rechazo: exige motivo y no mueve existencias.
        $pedir()->assertRedirect();
        $otro = TrasladoMaterial::query()->latest('id')->firstOrFail();
        $this->actingAs($this->supervisorOtra)->patch(route('traslados-material.decidir', $otro), ['cantidad' => '0'])->assertSessionHasErrors('motivo_rechazo');
        $this->actingAs($this->supervisorOtra)->patch(route('traslados-material.decidir', $otro), ['cantidad' => '0', 'motivo_rechazo' => 'Se necesitan para la planta este mes'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['rechazado', '38.000'], [$otro->fresh()->estado->value, (string) Cantidades::de($origen->fresh()->existencia)]);
    }
}
