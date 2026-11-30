<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\ActivarCompromiso;
use App\Actions\Presupuestos\AjustarCompromiso;
use App\Actions\Presupuestos\CrearCompromiso;
use App\Actions\Presupuestos\GestionCierreCompromiso;
use App\Enums\EstadoCompromiso;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\CompromisoPresupuestario;
use App\Models\MovimientoCompromiso;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** M10.2 §16: cuatro roles, alcance por área y proceso, cuentas inactivas, Actions directas e IDs manipulados. */
class PermisosCompromisosM102Test extends TestCase
{
    use ContextoCompromisos, RefreshDatabase;

    private CompromisoPresupuestario $activo;

    private CompromisoPresupuestario $propuesto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        $this->autorizado('10000');
        $this->activo = $this->compromisoActivo('3456.78');
        $this->propuesto = $this->compromisoPropuesto('1000');
    }

    /** @return list<TestResponse> */
    private function escrituras($actor): array
    {
        return [
            $this->registrarCompromiso('100', [], $actor),
            $this->activarCompromiso($this->propuesto, $actor),
            $this->ajustarCompromiso($this->activo, 'incremento', '1', $actor),
            $this->cerrarCompromiso($this->activo, 'cancelacion', $actor),
        ];
    }

    private function assertSinCambios(): void
    {
        $this->assertSame(2, CompromisoPresupuestario::query()->count());
        $this->assertSame(EstadoCompromiso::Activo, $this->activo->fresh()->estado);
        $this->assertSame('3456.78', $this->activo->fresh()->importe_vigente);
        $this->assertSame(EstadoCompromiso::Propuesto, $this->propuesto->fresh()->estado);
    }

    public function test_operador_no_consulta_ni_escribe_y_no_recibe_importes(): void
    {
        $this->actingAs($this->pedro)->get(route('operaciones.presupuesto.show', $this->operacion))->assertForbidden()->assertDontSee('3,456.78');
        foreach ($this->escrituras($this->pedro) as $respuesta) {
            $respuesta->assertForbidden()->assertDontSee('3,456.78')->assertDontSee('disponible');
        }
        $this->assertSinCambios();
    }

    public function test_auditor_consulta_importes_e_historial_sin_formularios_ni_escritura(): void
    {
        $this->actingAs($this->auditor)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee($this->activo->codigo)->assertSee('3,456.78')->assertSee('Historial de movimientos')
            ->assertDontSee('Registrar compromiso')->assertDontSee('Registrar ajuste')->assertDontSee('Confirmar cierre');
        foreach ($this->escrituras($this->auditor) as $respuesta) {
            $respuesta->assertForbidden();
        }
        $this->assertSinCambios();
    }

    public function test_supervisor_de_otra_area_no_consulta_ni_escribe(): void
    {
        $this->actingAs($this->otroSupervisor)->get(route('operaciones.presupuesto.show', $this->operacion))->assertForbidden();
        foreach ($this->escrituras($this->otroSupervisor) as $respuesta) {
            $respuesta->assertForbidden()->assertDontSee('3,456.78');
        }
        $this->assertSinCambios();
    }

    public function test_supervisor_revocado_del_proceso_pierde_la_gestion(): void
    {
        $this->procesoOrden->usuarios()->updateExistingPivot($this->laura->id, ['activo' => false]);
        foreach ($this->escrituras($this->laura) as $respuesta) {
            $respuesta->assertForbidden();
        }
        $this->assertSinCambios();
    }

    public function test_cuenta_inactiva_es_expulsada(): void
    {
        $this->laura->forceFill(['activo' => false])->save();
        foreach ($this->escrituras($this->laura) as $respuesta) {
            $respuesta->assertRedirect(route('login'));
        }
        $this->assertSinCambios();
    }

    public function test_administrador_no_gestiona_y_supervisor_designado_no_omite_el_limite(): void
    {
        $this->registrarCompromiso('6543.22', [], $this->admin)->assertForbidden();
        $this->registrarCompromiso('6543.22', [], $this->laura)->assertSessionHasNoErrors();
        $suyo = $this->ultimoCompromiso();
        $this->activarCompromiso($suyo, $this->admin)->assertForbidden();
        $this->activarCompromiso($suyo, $this->laura)->assertSessionHasNoErrors();
        $this->assertMontos('10000', '0');

        $this->activarCompromiso($this->propuesto, $this->laura)->assertSessionHasErrorsIn('compromiso', 'importe');
        $this->ajustarCompromiso($suyo, 'incremento', '0.01', $this->laura)->assertSessionHasErrorsIn('compromiso', 'importe');
        $this->assertMontos('10000', '0');
        $this->expectException(AuthorizationException::class);
        app(ActivarCompromiso::class)->ejecutar($this->admin, $this->operacion, $this->propuesto->id, null);
    }

    public function test_llamadas_directas_a_actions_reautorizan(): void
    {
        $llamadas = [
            fn () => app(CrearCompromiso::class)->ejecutar($this->pedro, $this->operacion, ['concepto' => 'Directa', 'importe' => '10', 'token_envio' => (string) Str::uuid()]),
            fn () => app(ActivarCompromiso::class)->ejecutar($this->auditor, $this->operacion, $this->propuesto->id, null),
            fn () => app(AjustarCompromiso::class)->ejecutar($this->otroSupervisor, $this->operacion, $this->activo->id, TipoMovimientoCompromiso::Incremento, '1', 'Llamada directa', null),
            fn () => app(GestionCierreCompromiso::class)->solicitar($this->pedro, $this->operacion, $this->activo->id, TipoMovimientoCompromiso::Cancelacion, 'Llamada directa', (string) Str::uuid()),
            fn () => app(GestionCierreCompromiso::class)->autorizar($this->auditor, $this->operacion, $this->activo->id, 1, (string) Str::uuid()),
        ];
        foreach ($llamadas as $llamada) {
            try {
                $llamada();
                $this->fail('La Action debió rechazar al actor sin permiso.');
            } catch (AuthorizationException) {
                // esperado
            }
        }
        $this->assertSinCambios();

        // Un tipo de movimiento ajeno a la Action se rechaza sin escribir.
        $this->expectException(ValidationException::class);
        app(AjustarCompromiso::class)->ejecutar($this->laura, $this->operacion, $this->activo->id, TipoMovimientoCompromiso::Cancelacion, '1', 'Tipo indebido', null);
    }

    public function test_ids_manipulados_y_http_alterado(): void
    {
        $this->post('/operaciones/'.$this->operacion->id.'/presupuesto/compromisos/abc/activar', ['token_envio' => (string) Str::uuid()])->assertNotFound();
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.compromisos.activar', [$this->operacion, 999999]), ['token_envio' => (string) Str::uuid()])->assertNotFound();
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.compromisos.ajustar', [$this->operacion, $this->activo->id]), [
            'tipo' => 'liberacion', 'importe' => '1', 'motivo' => 'Tipo manipulado', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrorsIn('compromiso', 'tipo');
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.compromisos.cerrar', [$this->operacion, $this->activo->id]), [
            'tipo' => 'cancelacion', 'motivo' => 'Sin token',
        ])->assertSessionHasErrorsIn('compromiso', 'token_envio');
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.compromisos.ajustar', [$this->operacion, $this->activo->id]), [
            'tipo' => 'incremento', 'importe' => '1', 'motivo' => 'Con importe forzado', 'importe_vigente' => '1', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasErrorsIn('compromiso', 'importe_vigente');
        $this->assertSinCambios();
        $this->assertSame(3, MovimientoCompromiso::query()->count());
    }
}
