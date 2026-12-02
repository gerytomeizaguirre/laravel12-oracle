<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Models\DesignacionEconomica;
use App\Models\Operacion;
use App\Queries\Dashboard\PanelOperativo;
use App\Support\Seguridad\ProyeccionAuditoriaEconomica;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PrivacidadEconomicaB23B24Test extends TestCase
{
    use ContextoPresupuestos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        $this->crear()->assertSessionHasNoErrors();
        $this->partida()->assertSessionHasNoErrors();
    }

    public function test_administrador_conserva_la_orden_y_catalogos_pero_no_recibe_detalle_economico_por_rutas_paneles_ni_exportaciones(): void
    {
        $orden = $this->operacion;
        $this->actingAs($this->admin)->get(route('operaciones.show', $orden))->assertOk()->assertDontSee('100.00');
        $this->actingAs($this->admin)->get(route('operaciones.presupuesto.show', $orden))->assertForbidden();
        $this->actingAs($this->admin)->get(route('operaciones.presupuesto.gastos.index', $orden))->assertForbidden();
        $this->actingAs($this->admin)->get(route('operaciones.presupuesto.pagos.index', $orden))->assertForbidden();
        $this->actingAs($this->admin)->get(route('operaciones.conciliacion.show', $orden))->assertForbidden();
        $this->actingAs($this->admin)->get(route('panel.indicadores'))->assertOk()->assertDontSee('Situación financiera');
        $this->assertNull(app(PanelOperativo::class)->consultar($this->admin, null, null)['finanzas']);
        $this->assertSame([], Operacion::query()->finanzasVisiblesPara($this->admin)->pluck('id')->all());
        $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'economico']))->assertForbidden();
        foreach (['pdf', 'xlsx'] as $formato) {
            $this->actingAs($this->admin)->get(route('reportes.exportar', ['reporte' => 'economico', 'formato' => $formato]))->assertForbidden();
        }
        $this->actingAs($this->admin)->get(route('tendencias.index', ['grupo' => 'economico']))->assertForbidden();
        $this->actingAs($this->admin)->get(route('catalogos-presupuestarios.index'))->assertOk();
    }

    public function test_supervisor_responsable_solo_ve_presupuesto_y_auditor_con_proceso_vigente_puede_consultar_detalle(): void
    {
        $orden = $this->operacion;
        $designacion = DesignacionEconomica::query()->where('user_id', $this->laura->id)->sole();
        app(GestionarDesignacionEconomica::class)->revocar($this->admin, $designacion, 'Prueba de lectura presupuestaria sin facultad de gestión.');
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $orden))->assertOk()->assertSee('100.00');
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.index', $orden))->assertForbidden();
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.pagos.index', $orden))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('operaciones.presupuesto.gastos.index', $orden))->assertOk();
        DB::table('proceso_usuario')->where('user_id', $this->auditor->id)->where('proceso_id', $orden->proceso_id)->update(['activo' => false]);
        $this->actingAs($this->auditor)->get(route('operaciones.presupuesto.gastos.index', $orden))->assertForbidden();
    }

    public function test_bitacora_administrativa_oculta_campos_economicos_sin_alterar_evento_original(): void
    {
        DB::table('eventos_auditoria')->insert([
            'entidad_tipo' => 'operacion', 'entidad_id' => $this->operacion->id, 'actor_id' => $this->laura->id,
            'accion' => 'operacion.autorizacion_solicitada', 'campos' => '["importe"]',
            'valores' => json_encode(['solicitud_tipo' => 'presupuestaria', 'solicitud_numero' => 987,
                'importe' => '876543.21'], JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
        $html = $this->actingAs($this->admin)->get(route('operaciones.show', $this->operacion))->assertOk()->getContent();
        $this->assertStringContainsString('Actuación económica', $html);
        $this->assertStringNotContainsString('876543.21', $html);
        $this->assertStringNotContainsString('solicitud n.º 987', $html);
        $this->assertSame('876543.21', json_decode(DB::table('eventos_auditoria')->where('accion', 'operacion.autorizacion_solicitada')
            ->orderByDesc('id')->value('valores'), true)['importe']);

        $evento = (object) ['entidad_tipo' => 'pago', 'accion' => 'pago.registrado', 'campos' => '["importe"]',
            'valores' => '{"importe":"876543.21"}'];
        $proyeccion = app(ProyeccionAuditoriaEconomica::class);
        $this->assertNull($proyeccion->para($this->admin, $evento)->valores);
        $this->assertSame('economia.actividad', $proyeccion->para($this->admin, $evento)->accion);
        $this->assertSame($evento->valores, $proyeccion->para($this->auditor, $evento)->valores);

        $contrato = (object) ['entidad_tipo' => 'contrato', 'accion' => 'contrato.actualizado', 'campos' => '["valor"]',
            'valores' => '{"valor":{"antes":"1.00","despues":"2.00"}}'];
        $this->assertSame('[]', $proyeccion->para($this->admin, $contrato)->campos);
        $this->assertSame($contrato->valores, $proyeccion->para($this->auditor, $contrato)->valores);
    }

    public function test_historial_de_usuario_oculta_designacion_economica_sin_modificar_el_registro(): void
    {
        DB::table('eventos_auditoria')->insert([
            'entidad_tipo' => 'usuario', 'entidad_id' => $this->laura->id, 'user_id' => $this->laura->id, 'actor_id' => $this->admin->id,
            'accion' => 'usuario.designacion_economica_designada', 'campos' => '["limite_monetario"]',
            'valores' => json_encode(['limite_monetario' => '876543.21'], JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);

        $html = $this->actingAs($this->admin)->get(route('usuarios.show', $this->laura))->assertOk()->getContent();
        $this->assertStringContainsString('Actuación económica', $html);
        $this->assertStringNotContainsString('876543.21', $html);
        $this->assertSame('876543.21', json_decode(DB::table('eventos_auditoria')
            ->where('accion', 'usuario.designacion_economica_designada')->latest('id')->value('valores'), true)['limite_monetario']);
    }
}
