<?php

namespace Tests\Feature\Recursos;

use App\Actions\Recursos\SolicitarPrestamoRecurso;
use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Reserva;
use App\Models\SolicitudPrestamoRecurso;
use App\Queries\Recursos\DisponibilidadRecurso;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SolicitudesPrestamoB17Test extends TestCase
{
    use ContextoRecursos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->prepararRecursos();
    }

    public function test_solicitud_entre_procesos_permanece_pendiente_sin_ocupar_capacidad_y_es_idempotente(): void
    {
        [$recurso, $orden] = $this->entreProcesos();
        $datos = $this->datos($recurso->codigo, $orden->id);
        $accion = app(SolicitarPrestamoRecurso::class);
        $primera = $accion->ejecutar($this->laura, $datos);
        $segunda = $accion->ejecutar($this->laura, $datos);

        $this->assertSame($primera->id, $segunda->id);
        $this->assertSame('pendiente', $primera->estado);
        $this->assertSame(1, SolicitudPrestamoRecurso::query()->count());
        $this->assertSame(0, Reserva::query()->count());
        $evento = DB::table('eventos_auditoria')->where('accion', 'recurso.prestamo_solicitado')->sole();
        $this->assertSame($this->laura->id, (int) $evento->actor_id);
        $this->assertStringNotContainsString($datos['token_envio'], json_encode($evento));
        $disponibilidad = app(DisponibilidadRecurso::class)->consultar($recurso, $datos['inicio'], $datos['fin'], 1);
        $this->assertSame(1, $disponibilidad['disponible']);
        $this->assertTrue($disponibilidad['reservable']);
    }

    public function test_solicitud_entre_areas_no_concede_acceso_al_recurso_ni_entrega(): void
    {
        $datos = $this->datos($this->ajeno->codigo, $this->operacion->id);
        $solicitud = app(SolicitarPrestamoRecurso::class)->ejecutar($this->laura, $datos);
        $this->assertSame('pendiente', $solicitud->estado);
        $this->assertSame(0, Reserva::query()->count());
        $this->actingAs($this->laura)->get(route('recursos.show', $this->ajeno))->assertForbidden();
        $this->actingAs($this->laura)->get(route('prestamos.index'))->assertOk()->assertSee($this->ajeno->codigo);
        $this->actingAs($this->otroSupervisor)->get(route('prestamos.index'))->assertOk()->assertDontSee($this->ajeno->codigo);
    }

    public function test_formulario_http_valida_actor_orden_y_campos_controlados_por_el_servidor(): void
    {
        $datos = [
            'codigo_recurso' => $this->ajeno->codigo, 'operacion_id' => $this->operacion->id,
            'cantidad' => 1, 'inicio' => '2026-12-02T08:00', 'fin' => '2026-12-02T12:00',
            'finalidad' => 'Uso temporal para inspección operativa',
            'token_envio' => (string) Str::uuid(),
        ];
        $this->actingAs($this->laura)->post(route('prestamos.store'), $datos)
            ->assertRedirect(route('prestamos.index'))->assertSessionHasNoErrors();
        $this->assertSame(1, SolicitudPrestamoRecurso::query()->count());
        $this->actingAs($this->laura)->post(route('prestamos.store'), array_replace($datos, ['token_envio' => (string) Str::uuid(), 'estado' => 'aprobado']))
            ->assertSessionHasErrors('estado', null, 'prestamo');
        $this->actingAs($this->otroSupervisor)->post(route('prestamos.store'), array_replace($datos, ['token_envio' => (string) Str::uuid()]))
            ->assertForbidden();
        $this->actingAs($this->admin)->get(route('prestamos.index'))->assertForbidden();
        $this->actingAs($this->auditor)->post(route('prestamos.store'), array_replace($datos, ['token_envio' => (string) Str::uuid()]))
            ->assertForbidden();
        $this->assertSame(1, SolicitudPrestamoRecurso::query()->count());
    }

    public function test_solo_supervisor_del_destino_puede_solicitar_y_estructuras_inactivas_bloquean(): void
    {
        [$recurso, $orden, $origen] = $this->entreProcesos();
        $datos = $this->datos($recurso->codigo, $orden->id);
        foreach ([$this->admin, $this->pedro, $this->auditor, $this->otroSupervisor] as $actor) {
            try {
                app(SolicitarPrestamoRecurso::class)->ejecutar($actor, $datos);
                $this->fail('La solicitud debía denegarse.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
        $origen->forceFill(['activo' => false])->save();
        $this->expectException(ValidationException::class);
        app(SolicitarPrestamoRecurso::class)->ejecutar($this->laura, $datos);
    }

    public function test_reenvio_modificado_y_recurso_ocupado_no_generan_solicitud_adicional(): void
    {
        [$recurso, $orden] = $this->entreProcesos();
        $datos = $this->datos($recurso->codigo, $orden->id);
        $accion = app(SolicitarPrestamoRecurso::class);
        $accion->ejecutar($this->laura, $datos);
        try {
            $accion->ejecutar($this->laura, array_replace($datos, ['finalidad' => 'Finalidad modificada tras el primer envío']));
            $this->fail('El mismo token no puede usarse para otro contenido.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(1, SolicitudPrestamoRecurso::query()->count());
        $this->reserva($recurso, '2026-12-02 08:00', '2026-12-02 12:00');
        try {
            $accion->ejecutar($this->laura, $this->datos($recurso->codigo, $orden->id));
            $this->fail('La solicitud no debe prometer disponibilidad cuando existe conflicto.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('cantidad', $error->errors());
        }
        $this->assertSame(1, SolicitudPrestamoRecurso::query()->count());
    }

    private function entreProcesos(): array
    {
        $origen = (new Proceso)->forceFill(['codigo' => 'PR-ORIGEN', 'nombre' => 'Origen', 'area_id' => $this->area->id, 'activo' => true]);
        $origen->save();
        $destino = (new Proceso)->forceFill(['codigo' => 'PR-DESTINO', 'nombre' => 'Destino', 'area_id' => $this->area->id, 'activo' => true]);
        $destino->save();
        $this->laura->procesos()->attach([$origen->id => ['activo' => true], $destino->id => ['activo' => true]]);
        $this->taladro->forceFill(['proceso_id' => $origen->id])->save();
        $orden = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnEjecucion)
            ->create(['proceso_id' => $destino->id, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);

        return [$this->taladro->fresh(), $orden, $origen];
    }

    private function datos(string $codigo, int $operacionId): array
    {
        return [
            'codigo_recurso' => $codigo, 'operacion_id' => $operacionId, 'cantidad' => 1,
            'inicio' => CarbonImmutable::parse('2026-12-02 14:00:00', 'UTC'),
            'fin' => CarbonImmutable::parse('2026-12-02 18:00:00', 'UTC'),
            'finalidad' => 'Apoyo temporal a la operación de destino',
            'token_envio' => (string) Str::uuid(),
        ];
    }
}
