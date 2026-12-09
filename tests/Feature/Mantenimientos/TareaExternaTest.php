<?php

namespace Tests\Feature\Mantenimientos;

use App\Models\Proveedor;
use App\Models\TareaTrabajo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Contabilidad\EscenarioCostos;
use Tests\TestCase;

/** Plan v4, bloque 1: tareas de mantenimiento con personal interno o empresa externa, y tareas sin responsable. */
class TareaExternaTest extends TestCase
{
    use EscenarioCostos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenarioCostos();
    }

    public function test_tarea_de_empresa_externa_con_monto_visible_solo_para_quien_ve_costos(): void
    {
        $empresa = $this->contratista();
        $m = $this->mantenimientoDe($this->activo, $this->supervisor);
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['mantenimiento_id' => $m->id, 'descripcion' => 'Carga de refrigerante',
            'fecha_prevista' => now()->toDateString(), 'ejecutor' => 'contratista', 'contratista_id' => $empresa->id,
            'costo_contratacion' => '2,500.00', 'periodo_texto' => 'Mensual'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Tarea creada y asignada a la empresa Climatización S.A..');
        $tarea = TareaTrabajo::query()->latest('id')->firstOrFail();
        $this->assertSame(['contratista', $empresa->id, '2500.00', 'Mensual', null],
            [$tarea->ejecutor, $tarea->contratista_id, $tarea->costo_contratacion, $tarea->periodo_texto, $tarea->responsable_id]);
        $this->assertSame('Externo: Climatización S.A.', $tarea->quienEjecuta());

        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.show', $tarea))->assertOk()
            ->assertSee('Empresa externa: Climatización S.A.')->assertSee('Monto de contratación: Q 2,500.00');
        $this->actingAs($this->admin)->get(route('tareas-trabajo.show', $tarea))->assertOk()->assertSee('Q 2,500.00');

        // El Supervisor registra el monto final al avanzar (las tareas de contratista las avanza quien las gestiona).
        $this->actingAs($this->supervisor)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'completada', 'costo_contratacion' => '2800'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['2800.00', 'completada'], [$tarea->refresh()->costo_contratacion, $tarea->estado->value]);
        $this->assertDatabaseHas('eventos_mantenimiento', ['accion' => 'tarea.contratacion', 'tarea_trabajo_id' => $tarea->id]);
    }

    public function test_el_operador_y_otra_infraestructura_no_ven_el_monto(): void
    {
        $empresa = $this->contratista();
        $m = $this->mantenimientoDe($this->activo, $this->supervisor);
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['mantenimiento_id' => $m->id, 'descripcion' => 'Servicio externo',
            'fecha_prevista' => now()->toDateString(), 'ejecutor' => 'contratista', 'contratista_id' => $empresa->id, 'costo_contratacion' => '1500'])
            ->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->latest('id')->firstOrFail();
        // Un operador asignado como apoyo ve la tarea, pero no el importe.
        $tarea->operadores()->attach($this->juan->id, ['asignado_por_id' => $this->supervisor->id]);
        $this->actingAs($this->juan)->get(route('tareas-trabajo.show', $tarea))->assertOk()
            ->assertSee('Empresa externa: Climatización S.A.')->assertDontSee('data-monto-contratacion', false)->assertDontSee('1,500.00');
        $this->actingAs($this->supervisorAjeno)->get(route('tareas-trabajo.show', $tarea))->assertForbidden();
        // El operador no avanza tareas de contratista ni fija su monto.
        $this->actingAs($this->juan)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'completada', 'costo_contratacion' => '1'])->assertForbidden();
        $this->assertSame('1500.00', $tarea->refresh()->costo_contratacion);
    }

    public function test_empresa_no_contratista_inactiva_o_monto_negativo_se_rechazan(): void
    {
        $proveedor = $this->contratista('Ferretería Central', Proveedor::PROVEEDOR);
        $inactiva = $this->contratista('Empresa inactiva');
        $inactiva->forceFill(['activo' => false])->save();
        $m = $this->mantenimientoDe($this->activo, $this->supervisor);
        $base = ['mantenimiento_id' => $m->id, 'descripcion' => 'Servicio', 'fecha_prevista' => now()->toDateString(), 'ejecutor' => 'contratista'];

        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), $base)->assertSessionHasErrors('contratista_id');
        $this->post(route('tareas-trabajo.store'), $base + ['contratista_id' => $proveedor->id])->assertSessionHasErrors('contratista_id');
        $this->post(route('tareas-trabajo.store'), $base + ['contratista_id' => $inactiva->id])->assertSessionHasErrors('contratista_id');
        $this->post(route('tareas-trabajo.store'), $base + ['contratista_id' => $this->contratista()->id, 'costo_contratacion' => '-1'])
            ->assertSessionHasErrors('costo_contratacion');
        $this->assertSame(0, TareaTrabajo::query()->count());
    }

    public function test_tarea_interna_sin_responsable_no_se_ejecuta_hasta_asignarla(): void
    {
        $m = $this->mantenimientoDe($this->activo, $this->supervisor);
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['mantenimiento_id' => $m->id, 'descripcion' => 'Revisar termostato',
            'fecha_prevista' => now()->toDateString(), 'ejecutor' => 'propio'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Tarea creada sin responsable: asígnalo con «Reasignar».');
        $tarea = TareaTrabajo::query()->latest('id')->firstOrFail();
        $this->assertNull($tarea->responsable_id);

        $this->get(route('tareas-trabajo.show', $tarea))->assertOk()->assertSee('Sin asignar');
        $this->get(route('mantenimientos.show', $m))->assertOk()->assertSee('Sin asignar');
        $this->get(route('tareas-trabajo.index', ['alcance' => 'todas']))->assertOk()->assertSee('Sin asignar');
        $this->actingAs($this->juan)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'completada'])->assertForbidden();

        $this->actingAs($this->supervisor)->patch(route('tareas-trabajo.responsable', $tarea), ['responsable_id' => $this->juan->id])->assertSessionHasNoErrors();
        $this->actingAs($this->juan)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'completada'])->assertSessionHasNoErrors();
        $this->assertSame('completada', $tarea->refresh()->estado->value);
    }

    public function test_crear_desde_el_mantenimiento_y_editar_quien_la_ejecuta(): void
    {
        $empresa = $this->contratista();
        $m = $this->mantenimientoDe($this->activo, $this->supervisor);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()->assertSee('data-ejecucion-tarea', false)->assertSee('Climatización S.A.');
        $this->post(route('mantenimientos.tareas.store', $m), ['descripcion' => 'Inspección', 'fecha_prevista' => now()->toDateString(),
            'ejecutor' => 'propio', 'responsable_id' => $this->ana->id])->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->latest('id')->firstOrFail();
        $this->assertSame([$this->ana->id, 'propio'], [$tarea->responsable_id, $tarea->ejecutor]);

        $this->put(route('tareas-trabajo.update', $tarea), ['descripcion' => 'Inspección', 'fecha_prevista' => now()->toDateString(),
            'ejecutor' => 'contratista', 'contratista_id' => $empresa->id, 'costo_contratacion' => '900'])->assertSessionHasNoErrors();
        $this->assertSame(['contratista', $empresa->id, '900.00'], [$tarea->refresh()->ejecutor, $tarea->contratista_id, $tarea->costo_contratacion]);

        $this->put(route('tareas-trabajo.update', $tarea), ['descripcion' => 'Inspección', 'fecha_prevista' => now()->toDateString(), 'ejecutor' => 'propio'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['propio', null, null], [$tarea->refresh()->ejecutor, $tarea->contratista_id, $tarea->costo_contratacion]);
    }

    public function test_reasignar_desde_el_mantenimiento_ofrece_operadores_y_no_supervisores(): void
    {
        $m = $this->mantenimientoDe($this->activo, $this->supervisor);
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['mantenimiento_id' => $m->id, 'descripcion' => 'Sin responsable',
            'fecha_prevista' => now()->toDateString()])->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->latest('id')->firstOrFail();
        $html = $this->get(route('mantenimientos.show', $m))->assertOk()->getContent();
        preg_match('/id="reasignar-'.$tarea->id.'".*?<\/form>/s', $html, $modal);
        $this->assertNotEmpty($modal, 'Falta el modal de reasignar.');
        $this->assertStringContainsString('Juan Pérez', $modal[0]);
        $this->assertStringContainsString('Ana López', $modal[0]);
        $this->assertStringNotContainsString('Laura Supervisora', $modal[0]);
    }
}
