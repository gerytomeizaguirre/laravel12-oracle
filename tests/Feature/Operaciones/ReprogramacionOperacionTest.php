<?php

namespace Tests\Feature\Operaciones;

use App\Enums\EstadoOperacion;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ReprogramacionOperacionTest extends TestCase
{
    use RefreshDatabase;

    private User $laura;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = Area::factory()->create();
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez']);
    }

    private function operacion(EstadoOperacion $estado): Operacion
    {
        return Operacion::factory()->en($this->area, $this->laura)->estado($estado)
            ->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-10']);
    }

    private function guardar(Operacion $operacion, array $cambios): TestResponse
    {
        return $this->actingAs($this->laura)->put(route('operaciones.update', $operacion), $cambios + [
            'nombre' => $operacion->nombre, 'objetivo' => $operacion->objetivo, 'supervisor_id' => $this->laura->id,
            'prioridad' => $operacion->prioridad->value, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-10',
        ]);
    }

    public function test_en_ejecucion_y_en_revision_reprogramar_exige_motivo(): void
    {
        foreach ([EstadoOperacion::EnEjecucion, EstadoOperacion::EnRevision] as $estado) {
            $operacion = $this->operacion($estado);

            $this->guardar($operacion, ['fecha_limite' => '2026-12-20'])->assertSessionHasErrors('motivo_reprogramacion');
            $this->guardar($operacion, ['fecha_limite' => '2026-12-20', 'motivo_reprogramacion' => '   abc  '])->assertSessionHasErrors('motivo_reprogramacion');
            $this->guardar($operacion, ['fecha_inicio' => '2026-12-02', 'motivo_reprogramacion' => ''])->assertSessionHasErrors('motivo_reprogramacion');

            // Rechazado sin escrituras parciales: ni fechas, ni otros campos, ni historial, ni auditoría.
            $this->guardar($operacion, ['fecha_limite' => '2026-12-20', 'nombre' => 'Otro nombre'])->assertSessionHasErrors('motivo_reprogramacion');
            $this->assertSame(['2026-12-10', $operacion->nombre], [$operacion->fresh()->fecha_limite->format('Y-m-d'), $operacion->fresh()->nombre]);
            $this->assertSame(0, $operacion->reprogramaciones()->count());
        }
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'operacion.actualizada')->count());
    }

    public function test_reprogramacion_con_motivo_queda_en_historial_y_auditoria_sin_texto_libre(): void
    {
        $operacion = $this->operacion(EstadoOperacion::EnEjecucion);

        $this->actingAs($this->laura)->get(route('operaciones.edit', $operacion))->assertSee('Motivo de la reprogramación');
        $this->guardar($operacion, ['fecha_inicio' => '2026-12-03', 'fecha_limite' => '2026-12-24', 'motivo_reprogramacion' => 'Retraso del proveedor de transformadores'])
            ->assertRedirect(route('operaciones.show', $operacion))->assertSessionHasNoErrors();

        $cambio = $operacion->reprogramaciones()->sole();
        $this->assertSame(
            ['en_ejecucion', '2026-12-01', '2026-12-10', '2026-12-03', '2026-12-24', 'Retraso del proveedor de transformadores', $this->laura->id],
            [$cambio->estado->value, $cambio->getRawOriginal('fecha_inicio_anterior'), $cambio->getRawOriginal('fecha_limite_anterior'),
                $cambio->getRawOriginal('fecha_inicio_nueva'), $cambio->getRawOriginal('fecha_limite_nueva'), $cambio->motivo, $cambio->user_id]
        );
        $this->assertNotNull($cambio->created_at);

        $evento = DB::table('eventos_auditoria')->where('accion', 'operacion.actualizada')->sole();
        $this->assertSame([
            'fecha_inicio' => ['antes' => '2026-12-01', 'despues' => '2026-12-03'],
            'fecha_limite' => ['antes' => '2026-12-10', 'despues' => '2026-12-24'],
        ], json_decode($evento->valores, true));
        $this->assertStringNotContainsString('proveedor', DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE));

        $this->get(route('operaciones.show', $operacion))->assertSee('Reprogramaciones')
            ->assertSee('01/12/2026 – 10/12/2026')->assertSee('03/12/2026 – 24/12/2026')
            ->assertSee('Retraso del proveedor de transformadores')->assertSee('Con la operación en ejecución');
    }

    public function test_en_borrador_y_planificada_no_se_exige_motivo_pero_se_registra_el_cambio(): void
    {
        foreach ([EstadoOperacion::Borrador, EstadoOperacion::Planificada] as $estado) {
            $operacion = $this->operacion($estado);
            $this->actingAs($this->laura)->get(route('operaciones.edit', $operacion))->assertDontSee('Motivo de la reprogramación');
            $this->guardar($operacion, ['fecha_limite' => '2026-12-15'])->assertSessionHasNoErrors();

            $this->assertSame('2026-12-15', $operacion->fresh()->fecha_limite->format('Y-m-d'));
            $cambio = $operacion->reprogramaciones()->sole();
            $this->assertSame([$estado, null], [$cambio->estado, $cambio->motivo]);
        }
    }

    public function test_sin_cambio_de_fechas_no_se_exige_motivo_ni_se_registra_reprogramacion(): void
    {
        $operacion = $this->operacion(EstadoOperacion::EnRevision);
        $this->guardar($operacion, ['nombre' => 'Nombre corregido', 'motivo_reprogramacion' => 'No corresponde'])->assertSessionHasNoErrors();
        $this->assertSame('Nombre corregido', $operacion->fresh()->nombre);
        $this->assertSame(0, $operacion->reprogramaciones()->count());
    }

    public function test_la_reprogramacion_mantiene_la_validacion_de_fechas(): void
    {
        $operacion = $this->operacion(EstadoOperacion::EnEjecucion);
        $this->guardar($operacion, ['fecha_limite' => '2026-11-30', 'motivo_reprogramacion' => 'Motivo suficiente'])->assertSessionHasErrors('fecha_limite');
        $this->guardar($operacion, ['fecha_limite' => '2026-12-20', 'motivo_reprogramacion' => str_repeat('x', 1001)])->assertSessionHasErrors('motivo_reprogramacion');
        $this->assertSame(0, $operacion->reprogramaciones()->count());
    }

    public function test_el_area_sigue_fija_fuera_de_borrador_aunque_se_reprograme(): void
    {
        $otra = Area::factory()->create();
        $otra->supervisores()->attach($this->laura->id);
        $operacion = $this->operacion(EstadoOperacion::EnEjecucion);
        $this->guardar($operacion, ['area_id' => $otra->id, 'fecha_limite' => '2026-12-20', 'motivo_reprogramacion' => 'Motivo suficiente'])
            ->assertSessionHasErrors('area_id');
        $this->assertSame([$this->area->id, '2026-12-10'], [$operacion->fresh()->area_id, $operacion->fresh()->fecha_limite->format('Y-m-d')]);
        $this->assertSame(0, $operacion->reprogramaciones()->count());
    }
}
