<?php

namespace Tests\Feature\Recursos;

use App\Actions\Recursos\SolicitarPrestamoRecurso;
use App\Models\Proceso;
use App\Models\SolicitudPrestamoRecurso;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * B-17 (consolidación): la solicitud de préstamo no revela existencia, estado, capacidad ni disponibilidad de recursos
 * fuera del alcance del Supervisor (RecursoPolicy::view / visiblePara). Todo rechazo sobre un recurso ajeno responde
 * igual que un código inexistente; los recursos del propio alcance conservan sus mensajes específicos.
 */
class PrivacidadSolicitudPrestamoB17Test extends TestCase
{
    use ContextoRecursos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->prepararRecursos();
    }

    private function datos(string $codigo, array $cambios = []): array
    {
        return $cambios + ['codigo_recurso' => $codigo, 'operacion_id' => $this->operacion->id, 'cantidad' => 1,
            'inicio' => CarbonImmutable::parse('2026-12-02 14:00:00', 'UTC'), 'fin' => CarbonImmutable::parse('2026-12-02 18:00:00', 'UTC'),
            'finalidad' => 'Apoyo temporal a la operación de destino', 'token_envio' => (string) Str::uuid()];
    }

    /** @return array<string, list<string>> errores de la solicitud rechazada */
    private function rechazo(array $datos): array
    {
        try {
            app(SolicitarPrestamoRecurso::class)->ejecutar($this->laura, $datos);
        } catch (ValidationException $error) {
            return $error->errors();
        }
        $this->fail('La solicitud debía rechazarse.');
    }

    public function test_rechazos_sobre_recursos_ajenos_son_indistinguibles_de_un_codigo_inexistente(): void
    {
        $inexistente = $this->rechazo($this->datos('NO-EXISTE'));
        $this->assertSame(['codigo_recurso'], array_keys($inexistente));

        // Capacidad individual: cantidad 2.
        $this->assertSame($inexistente, $this->rechazo($this->datos($this->ajeno->codigo, ['cantidad' => 2])));
        // Sin disponibilidad: reserva del área custodio en el mismo período.
        $reserva = $this->reserva($this->ajeno, '2026-12-02 06:00', '2026-12-02 14:00');
        $reserva->forceFill(['operacion_id' => $this->otraOperacion->id])->save();
        $this->assertSame($inexistente, $this->rechazo($this->datos($this->ajeno->codigo)));
        $reserva->delete();
        // Estado técnico del recurso.
        $this->ajeno->forceFill(['estado' => 'mantenimiento'])->save();
        $this->assertSame($inexistente, $this->rechazo($this->datos($this->ajeno->codigo)));
        $this->ajeno->forceFill(['estado' => 'disponible'])->save();
        // Estructura de origen inactiva.
        $inactivo = (new Proceso)->forceFill(['codigo' => 'PR-LOG-INA', 'nombre' => 'Inactivo', 'area_id' => $this->otraArea->id, 'activo' => false]);
        $inactivo->save();
        $this->ajeno->forceFill(['proceso_id' => $inactivo->id])->save();
        $this->assertSame($inexistente, $this->rechazo($this->datos($this->ajeno->codigo)));
        $this->ajeno->forceFill(['proceso_id' => null])->save();

        // El período inválido de la orden se informa igual exista o no el código.
        $fuera = ['inicio' => CarbonImmutable::parse('2027-02-02 14:00:00', 'UTC'), 'fin' => CarbonImmutable::parse('2027-02-02 18:00:00', 'UTC')];
        $this->assertSame($this->rechazo($this->datos('NO-EXISTE', $fuera)), $this->rechazo($this->datos($this->ajeno->codigo, $fuera)));
        $this->assertSame(0, SolicitudPrestamoRecurso::query()->count());

        // HTTP: misma respuesta en la bolsa de errores del formulario.
        $http = fn (string $codigo, int $cantidad) => $this->actingAs($this->laura)->from(route('prestamos.index'))->post(route('prestamos.store'), [
            'codigo_recurso' => $codigo, 'operacion_id' => $this->operacion->id, 'cantidad' => $cantidad, 'inicio' => '2026-12-02T08:00',
            'fin' => '2026-12-02T12:00', 'finalidad' => 'Uso temporal para inspección operativa', 'token_envio' => (string) Str::uuid(),
        ])->assertRedirect(route('prestamos.index'))->assertSessionHasErrors('codigo_recurso', null, 'prestamo');
        $mensaje = fn () => session('errors')->getBag('prestamo')->get('codigo_recurso');
        $http('NO-EXISTE', 1);
        $esperado = $mensaje();
        $http($this->ajeno->codigo, 3);
        $this->assertSame($esperado, $mensaje());
        $this->assertSame([SolicitarPrestamoRecurso::NO_DISPONIBLE], $esperado);
    }

    public function test_recurso_del_propio_alcance_conserva_mensajes_especificos(): void
    {
        $origen = (new Proceso)->forceFill(['codigo' => 'PR-ORIGEN', 'nombre' => 'Origen', 'area_id' => $this->area->id, 'activo' => true]);
        $origen->save();
        $destino = (new Proceso)->forceFill(['codigo' => 'PR-DESTINO', 'nombre' => 'Destino', 'area_id' => $this->area->id, 'activo' => true]);
        $destino->save();
        $this->laura->procesos()->attach([$origen->id => ['activo' => true], $destino->id => ['activo' => true]]);
        $this->taladro->forceFill(['proceso_id' => $origen->id])->save();
        $this->operacion->forceFill(['proceso_id' => $destino->id])->save();

        $this->assertSame(['cantidad'], array_keys($this->rechazo($this->datos($this->taladro->codigo, ['cantidad' => 2]))));
        $this->assertSame(1, app(SolicitarPrestamoRecurso::class)->ejecutar($this->laura, $this->datos($this->taladro->codigo))->cantidad);
    }
}
