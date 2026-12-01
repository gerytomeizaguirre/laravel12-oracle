<?php

namespace Tests\Feature\Operaciones;

use App\Enums\EstadoOperacion;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Recorrido de validación de M3 acordado con negocio, de punta a punta por HTTP:
 * crear, cambiar de estado, bloqueo de finalización, reprogramación y restricciones.
 */
class RecorridoValidacionM3Test extends TestCase
{
    use ConAutorizacionTecnica, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private Area $area;

    private Operacion $operacion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->administrador()->create(['name' => 'Carlos Mendoza']);
        $this->supervisor = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez']);
        $this->area = Area::factory()->create(['codigo' => 'AREA-MNT', 'nombre' => 'Mantenimiento']);
        $this->area->supervisores()->attach($this->supervisor->id);
    }

    private function crear(User $actor, string $nombre): Operacion
    {
        $this->actingAs($actor)->post(route('operaciones.store'), [
            'nombre' => $nombre,
            'objetivo' => 'Garantizar la continuidad eléctrica de la planta norte.',
            'area_id' => $this->area->id,
            'supervisor_id' => $this->supervisor->id,
            'prioridad' => 'alta',
            'fecha_inicio' => '2026-12-01',
            'fecha_limite' => '2026-12-20',
            'accion' => 'borrador',
        ])->assertSessionHasNoErrors();

        return Operacion::where('nombre', $nombre)->sole();
    }

    private function pasarA(Operacion $operacion, string $estado, ?string $motivo = null): void
    {
        // M5.3: iniciar la ejecución exige una autorización técnica aprobada sobre el alcance vigente.
        if ($estado === 'en_ejecucion' && $operacion->fresh()->estado === EstadoOperacion::Planificada) {
            $this->autorizarAlcanceVigente($operacion);
        }
        // M5.4: pasar a revisión es solicitar la recepción técnica y exige el trabajo completado.
        if ($estado === 'en_revision') {
            $this->completarTrabajoAutorizado($operacion);
        }
        $this->actingAs($this->supervisor)
            ->patch(route('operaciones.estado', $operacion), array_filter(['estado' => $estado, 'motivo' => $motivo]))
            ->assertRedirect(route('operaciones.show', $operacion))->assertSessionHasNoErrors();
    }

    public function test_1_crear_operacion_en_borrador_con_codigo(): void
    {
        $anio = now(Operacion::ZONA)->year;
        // B-30: el Administrador consulta, pero no crea órdenes por su rol.
        $this->actingAs($this->admin)->post(route('operaciones.store'), ['nombre' => 'Operación del administrador',
            'area_id' => $this->area->id, 'supervisor_id' => $this->supervisor->id, 'accion' => 'borrador'])->assertForbidden();
        foreach (['Supervisor' => $this->supervisor] as $rol => $actor) {
            $operacion = $this->crear($actor, "Operación creada por $rol");
            $this->assertMatchesRegularExpression("/^OP-$anio-\\d{5}$/", $operacion->codigo);
            $this->assertSame(EstadoOperacion::Borrador, $operacion->estado);
            $this->get(route('operaciones.show', $operacion))->assertOk()
                ->assertSee($operacion->codigo)->assertSee('Borrador')->assertSee('Registrada como borrador');
        }
    }

    public function test_2_cambiar_de_estado_hasta_revision_con_historial(): void
    {
        $operacion = $this->crear($this->supervisor, 'Mantenimiento preventivo');
        $this->pasarA($operacion, 'planificada');
        $this->pasarA($operacion, 'en_ejecucion');
        $this->pasarA($operacion, 'en_revision');

        $this->assertSame(EstadoOperacion::EnRevision, $operacion->fresh()->estado);
        $this->get(route('operaciones.show', $operacion))
            ->assertSeeInOrder(['En ejecución → En revisión', 'Planificada → En ejecución', 'Borrador → Planificada', 'Registrada como borrador'])
            ->assertSee('Estado: En ejecución → En revisión');
    }

    public function test_3_finalizar_deshabilitado_en_revision_con_explicacion(): void
    {
        $operacion = $this->crear($this->supervisor, 'Operación en revisión');
        foreach (['planificada', 'en_ejecucion', 'en_revision'] as $estado) {
            $this->pasarA($operacion, $estado);
        }

        $this->get(route('operaciones.show', $operacion))
            ->assertSee('Finalizar operación')->assertSee('disabled', false)
            // Actividades, recepción y reservas se comprueban con datos reales; M7 sigue bloqueando hasta existir.
            ->assertSee('Aún no puede finalizarse')->assertSee('Requiere que un revisor autorizado decida la recepción n.º 1')
            ->assertSee('(M7)')
            ->assertDontSee('value="finalizada"', false);

        // Ni siquiera enviando la petición directamente.
        $this->patch(route('operaciones.estado', $operacion), ['estado' => 'finalizada'])->assertSessionHasErrors('estado');
        $this->assertSame(EstadoOperacion::EnRevision, $operacion->fresh()->estado);
    }

    public function test_4_reprogramar_en_ejecucion_exige_motivo_y_queda_en_historial(): void
    {
        $operacion = $this->crear($this->supervisor, 'Operación a reprogramar');
        $this->pasarA($operacion, 'planificada');
        $this->pasarA($operacion, 'en_ejecucion');
        $datos = [
            'nombre' => $operacion->nombre, 'objetivo' => $operacion->objetivo, 'supervisor_id' => $this->supervisor->id,
            'prioridad' => 'alta', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-28',
        ];

        $this->put(route('operaciones.update', $operacion), $datos)->assertSessionHasErrors('motivo_reprogramacion');
        $this->assertSame('2026-12-20', $operacion->fresh()->fecha_limite->format('Y-m-d'));

        $this->put(route('operaciones.update', $operacion), $datos + ['motivo_reprogramacion' => 'Retraso en la entrega de materiales'])
            ->assertSessionHasNoErrors();
        $this->assertSame('2026-12-28', $operacion->fresh()->fecha_limite->format('Y-m-d'));
        $this->get(route('operaciones.show', $operacion))->assertSee('Reprogramaciones')
            ->assertSee('01/12/2026 – 20/12/2026')->assertSee('01/12/2026 – 28/12/2026')
            ->assertSee('Retraso en la entrega de materiales')->assertSee('Por Laura Gómez');
    }

    public function test_5_restricciones_de_area_y_acceso_por_rol(): void
    {
        $operacion = $this->crear($this->supervisor, 'Operación activa');
        $this->pasarA($operacion, 'planificada');

        // Área con operación activa: no se desactiva.
        $this->actingAs($this->admin)->patch(route('areas.desactivar', $this->area))->assertSessionHasErrors('estado');
        $this->assertTrue($this->area->fresh()->activo);

        // Supervisor de otra área: sin acceso por ID.
        $otro = User::factory()->rol('supervisor')->create();
        Area::factory()->create()->supervisores()->attach($otro->id);
        $this->actingAs($otro)->get(route('operaciones.show', $operacion))->assertForbidden();
        $this->get(route('operaciones.index'))->assertDontSee('Operación activa');

        // Operador del área: sin acceso hasta tener asignaciones (M4).
        $operador = User::factory()->create(['area_id' => $this->area->id]);
        $this->actingAs($operador)->get(route('operaciones.index'))->assertSee('No hay operaciones vinculadas a tus asignaciones');
        $this->get(route('operaciones.show', $operacion))->assertForbidden();

        // Auditor (B-01, D-02): sin asignación no consulta; con asignación vigente al proceso, solo lectura.
        $auditor = User::factory()->rol('auditor')->create();
        $this->actingAs($auditor)->get(route('operaciones.show', $operacion))->assertForbidden();
        $proceso = new Proceso;
        $proceso->forceFill(['codigo' => 'M3-REC', 'nombre' => 'Proceso del recorrido', 'area_id' => $this->area->id, 'activo' => true])->save();
        $operacion->forceFill(['proceso_id' => $proceso->id])->save();
        $proceso->usuarios()->attach($auditor, ['activo' => true]);
        $this->actingAs($auditor)->get(route('operaciones.show', $operacion))->assertOk()
            ->assertDontSee('Editar operación')->assertDontSee('Acciones del ciclo de vida');
        $this->get(route('operaciones.edit', $operacion))->assertForbidden();
        $this->patch(route('operaciones.estado', $operacion), ['estado' => 'cancelada', 'motivo' => 'Intento del auditor'])->assertForbidden();
        $this->assertSame(EstadoOperacion::Planificada, $operacion->fresh()->estado);
    }
}
