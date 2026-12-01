<?php

namespace Tests\Feature\Organizacion;

use App\Actions\Procesos\CambiarEstado;
use App\Actions\Recursos\CrearReserva;
use App\Models\Area;
use App\Models\Proceso;
use App\Models\Subarea;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Recursos\ContextoRecursos;
use Tests\TestCase;

class InactivacionSeguraB12Test extends TestCase
{
    use ContextoRecursos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararRecursos();
    }

    private function proceso(Area $area): Proceso
    {
        $proceso = new Proceso;
        $proceso->forceFill(['codigo' => 'P-B12', 'nombre' => 'Proceso histórico', 'activo' => true, 'area_id' => $area->id])->save();

        return $proceso;
    }

    public function test_area_inactiva_no_habilita_selecciones_y_reactivacion_no_revive_subareas(): void
    {
        $area = Area::factory()->inactiva()->create();
        $proceso = $this->proceso($area);
        $subarea = new Subarea;
        $subarea->forceFill(['proceso_id' => $proceso->id, 'codigo' => 'S-B12', 'nombre' => 'Subárea', 'activo' => false])->save();
        $this->assertSame(0, Proceso::query()->seleccionablesPara($this->admin)->count());
        $this->assertSame(1, Proceso::query()->visiblePara($this->admin)->count());
        $proceso->forceFill(['activo' => false])->save();
        try {
            app(CambiarEstado::class)->ejecutar($this->admin, $proceso, true);
            $this->fail('El proceso no puede reactivarse bajo un área inactiva.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('estado', $e->errors());
        }
        $area->forceFill(['activo' => true])->save();
        app(CambiarEstado::class)->ejecutar($this->admin, $proceso, true, 'Área reactivada para nuevas operaciones.');
        $this->assertFalse($subarea->fresh()->activo);
        $this->assertSame(1, Proceso::query()->seleccionablesPara($this->admin)->count());
    }

    public function test_orden_existente_de_proceso_inactivado_no_admite_reserva_nueva(): void
    {
        $proceso = $this->proceso($this->area);
        $proceso->usuarios()->attach($this->laura, ['activo' => true]);
        $this->operacion->forceFill(['proceso_id' => $proceso->id])->save();
        app(CambiarEstado::class)->ejecutar($this->admin, $proceso, false, 'Proceso inactivado para nuevas reservas.');
        try {
            app(CrearReserva::class)->ejecutar($this->laura, $this->taladro->id, [
                'operacion_id' => $this->operacion->id, 'actividad_id' => null, 'cantidad' => 1,
                'inicio' => CarbonImmutable::parse('2026-12-02 08:00', $this->operacion::ZONA)->utc(),
                'fin' => CarbonImmutable::parse('2026-12-02 10:00', $this->operacion::ZONA)->utc(),
            ]);
            $this->fail('No deben crearse reservas nuevas sobre procesos inactivos.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('operacion_id', $e->errors());
        }
        $this->assertDatabaseCount('reservas_recursos', 0);
        $this->assertTrue($proceso->fresh()->usuarios()->whereKey($this->laura->id)->exists());
    }

    public function test_cambio_de_estado_exige_motivo_y_lo_conserva_en_auditoria(): void
    {
        $proceso = $this->proceso($this->area);
        try {
            app(CambiarEstado::class)->ejecutar($this->admin, $proceso, false);
            $this->fail('La inactivación sin motivo debe rechazarse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('motivo', $e->errors());
        }
        $this->assertTrue($proceso->fresh()->activo);

        $motivo = 'Reorganización del proceso con historial conservado.';
        app(CambiarEstado::class)->ejecutar($this->admin, $proceso, false, $motivo);
        $evento = DB::table('eventos_auditoria')->where('accion', 'proceso.desactivado')->sole();
        $this->assertSame($this->admin->id, $evento->actor_id);
        $this->assertSame($motivo, json_decode($evento->valores, true)['motivo']);
        $this->assertFalse($proceso->fresh()->activo);
    }
}
