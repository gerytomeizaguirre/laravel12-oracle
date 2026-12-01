<?php

namespace Tests\Feature\Recursos;

use App\Actions\Activos\GuardarActivo;
use App\Actions\Recursos\ActualizarRecurso;
use App\Actions\Recursos\CambiarEstadoReserva;
use App\Actions\Recursos\CrearReserva;
use App\Actions\Recursos\InactivarRecurso;
use App\Enums\EstadoRecurso;
use App\Enums\EstadoReserva;
use App\Enums\EstadoTecnico;
use App\Models\Activo;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\Subarea;
use App\Models\TipoActivo;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * M9.1: convivencia del catálogo con las reservas del M5 preliminar. Ninguna modificación estructural,
 * cambio de estado o inactivación deja reservas fuera de capacidad o de alcance, ni las cancela o libera
 * sola; el activo M3 inhabilitado o no operativo no admite reservas nuevas ni entregas. Reloj: 30/11/2026
 * 10:00 locales (ContextoRecursos).
 */
class ReservasHeredadasM91Test extends TestCase
{
    use ContextoActivos, ContextoRecursos, RefreshDatabase;

    private Proceso $hidro;

    private Proceso $electrico;

    private Subarea $bombeo;

    private TipoActivo $tipoBomba;

    private Activo $bomba;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararRecursos();
        $this->hidro = $this->proceso(['codigo' => 'HIDRO', 'area_id' => $this->area->id]);
        $this->electrico = $this->proceso(['codigo' => 'ELEC', 'area_id' => $this->area->id]);
        $this->hidro->usuarios()->attach($this->laura->id, ['activo' => true]);
        $this->bombeo = $this->subarea($this->hidro, ['codigo' => 'BOMB']);
        $this->tipoBomba = $this->tipo([$this->hidro, $this->electrico]);
        $this->bomba = $this->activo($this->hidro, $this->tipoBomba, ['codigo' => 'ACT-BOMBA', 'subarea_id' => $this->bombeo->id]);
    }

    private function edicion(Recurso $recurso, array $cambios = []): array
    {
        $recurso->refresh();

        return $cambios + [
            'nombre' => $recurso->nombre, 'categoria' => $recurso->categoria->value, 'tipo' => $recurso->tipo->value,
            'cantidad_total' => $recurso->cantidad_total, 'unidad' => $recurso->unidad, 'estado' => $recurso->estado->value,
            'area_id' => $recurso->area_id, 'proceso_id' => $recurso->proceso_id, 'subarea_id' => $recurso->subarea_id,
            'activo_id' => $recurso->activo_id, 'version' => $recurso->version,
        ];
    }

    /**
     * Campos con error de una llamada directa a la acción (sin HTTP); [] si se acepta.
     *
     * B-30: la supervisora del área custodia edita el recurso; el traslado a otra área custodia es administración
     * del registro (D-12: el Administrador asigna custodia), así que esos casos los ejecuta el Administrador.
     */
    private function editar(Recurso $recurso, array $cambios): array
    {
        $actor = array_key_exists('area_id', $cambios) && (int) $cambios['area_id'] !== (int) $recurso->fresh()->area_id ? $this->admin : $this->laura;
        try {
            app(ActualizarRecurso::class)->ejecutar($actor, $recurso, $this->edicion($recurso, $cambios));
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }

        return [];
    }

    private function inactivar(Recurso $recurso): array
    {
        try {
            app(InactivarRecurso::class)->ejecutar($this->laura, $recurso, (int) $recurso->fresh()->version, 'Retiro del inventario operativo');
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }

        return [];
    }

    private function estadosReservas(Recurso $recurso): array
    {
        return $recurso->reservas()->orderBy('id')->get()->map(fn (Reserva $r) => $r->estado->value)->all();
    }

    /** Escenarios de compromiso sobre un recurso por cantidad (10 cuerpos). */
    private function escenario(string $caso): Recurso
    {
        $recurso = Recurso::factory()->en($this->area)->porCantidad(10, 'cuerpos')->create(['codigo' => 'ESC-'.strtoupper($caso)]);
        match ($caso) {
            'futura' => $this->reserva($recurso, '2026-12-03 08:00', '2026-12-03 12:00', ['cantidad' => 6]),
            'vigente' => $this->reserva($recurso, '2026-11-30 08:00', '2026-11-30 12:00', ['cantidad' => 6]),
            'en_uso' => $this->reserva($recurso, '2026-11-30 08:00', '2026-11-30 12:00', ['cantidad' => 6, 'estado' => EstadoReserva::EnUso,
                'activada_por_id' => $this->laura->id, 'activada_at' => now()->subHour()]),
            'uso_vencido' => $this->reserva($recurso, '2026-11-29 08:00', '2026-11-29 12:00', ['cantidad' => 6, 'estado' => EstadoReserva::EnUso,
                'activada_por_id' => $this->laura->id, 'activada_at' => now()->subDay()]),
            'vencida_sin_entrega' => $this->reserva($recurso, '2026-11-29 08:00', '2026-11-29 12:00', ['cantidad' => 6]),
            'liberada' => $this->reserva($recurso, '2026-11-29 08:00', '2026-11-29 12:00', ['cantidad' => 6, 'estado' => EstadoReserva::Liberada,
                'activada_por_id' => $this->laura->id, 'activada_at' => now()->subDay(), 'liberada_por_id' => $this->laura->id, 'liberada_at' => now()->subHours(20)]),
            'cancelada' => $this->reserva($recurso, '2026-12-03 08:00', '2026-12-03 12:00', ['cantidad' => 6, 'estado' => EstadoReserva::Cancelada,
                'cancelada_por_id' => $this->laura->id, 'cancelada_at' => now()->subHour(), 'motivo_cancelacion' => 'Cambio de plan']),
        };

        return $recurso;
    }

    // Cambios de capacidad y estructura

    public function test_individual_con_reserva_futura_bloquea_cambios_estructurales_pero_no_el_nombre(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-03 08:00', '2026-12-03 12:00');
        $this->assertSame(['tipo'], $this->editar($this->taladro, ['tipo' => 'cantidad', 'cantidad_total' => 5, 'unidad' => 'unidades']));
        $this->assertSame(['area_id'], $this->editar($this->taladro, ['area_id' => $this->otraArea->id]));
        $this->assertSame(['proceso_id'], $this->editar($this->taladro, ['proceso_id' => $this->hidro->id]));
        $this->assertSame([], $this->editar($this->taladro, ['nombre' => 'Taladro percutor revisado', 'descripcion' => 'Nueva descripción']));
        $this->assertSame(['Taladro percutor revisado', EstadoReserva::Reservada], [$this->taladro->fresh()->nombre, $reserva->fresh()->estado]);

        // Con proceso ya asignado, vincular un activo también es estructural.
        $conProceso = Recurso::factory()->en($this->area)->create(['codigo' => 'IND-HID', 'proceso_id' => $this->hidro->id]);
        $this->reserva($conProceso, '2026-12-03 08:00', '2026-12-03 12:00');
        $this->assertSame(['activo_id'], $this->editar($conProceso, ['activo_id' => $this->bomba->id]));
        $this->assertNull($conProceso->fresh()->activo_id);
    }

    public function test_individual_entregado_sin_liberar_no_se_inactiva_ni_sale_de_servicio(): void
    {
        $uso = $this->reserva($this->taladro, '2026-11-30 08:00', '2026-11-30 12:00', ['estado' => EstadoReserva::EnUso,
            'activada_por_id' => $this->laura->id, 'activada_at' => now()->subHour()]);
        $this->assertSame(['motivo'], $this->inactivar($this->taladro));
        $this->assertSame(['estado'], $this->editar($this->taladro, ['estado' => 'mantenimiento']));
        $this->assertSame(['estado'], $this->editar($this->taladro, ['estado' => 'fuera_servicio']));
        $this->assertSame([], $this->editar($this->taladro, ['nombre' => 'Taladro en obra']));
        $this->assertSame([EstadoRecurso::Disponible, EstadoReserva::EnUso], [$this->taladro->fresh()->estado, $uso->fresh()->estado]);
    }

    public function test_reservas_simultaneas_y_en_periodos_distintos_limitan_la_reduccion_de_capacidad(): void
    {
        // Simultáneas: 4 + 3 coinciden de 10:00 a 12:00 → máximo 7.
        $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', ['cantidad' => 4]);
        $this->reserva($this->andamios, '2026-12-03 10:00', '2026-12-03 14:00', ['cantidad' => 3]);
        $this->assertSame(['cantidad_total'], $this->editar($this->andamios, ['cantidad_total' => 6]));
        $this->assertSame([], $this->editar($this->andamios, ['cantidad_total' => 7]));

        // Períodos distintos (contiguos o separados) no se suman: el máximo es 5.
        $otro = Recurso::factory()->en($this->area)->porCantidad(10, 'cuerpos')->create(['codigo' => 'AND-PER']);
        $this->reserva($otro, '2026-12-03 08:00', '2026-12-03 12:00', ['cantidad' => 4]);
        $this->reserva($otro, '2026-12-03 12:00', '2026-12-03 16:00', ['cantidad' => 5]);
        $this->assertSame(['cantidad_total'], $this->editar($otro, ['cantidad_total' => 4]));
        $this->assertSame([], $this->editar($otro, ['cantidad_total' => 5]));
        $this->assertSame(['reservada', 'reservada'], $this->estadosReservas($otro));
    }

    public function test_la_modalidad_no_cambia_con_reservas_historicas_y_el_contexto_no_cambia_con_vigentes(): void
    {
        $historico = $this->escenario('liberada');
        $this->assertSame(['tipo'], $this->editar($historico, ['tipo' => 'individual', 'cantidad_total' => 1, 'unidad' => null]));
        // Sin compromisos vigentes, el contexto sí puede cambiar; la reserva histórica se conserva intacta.
        $this->assertSame([], $this->editar($historico, ['area_id' => $this->otraArea->id]));
        $this->assertSame(['liberada'], $this->estadosReservas($historico));

        $vigente = $this->escenario('futura');
        $this->assertSame(['area_id'], $this->editar($vigente, ['area_id' => $this->otraArea->id]));
        $this->assertSame(['proceso_id'], $this->editar($vigente, ['proceso_id' => $this->hidro->id]));
    }

    // Estados e inactivación con cada clase de compromiso

    public function test_mantenimiento_y_fuera_de_servicio_por_clase_de_compromiso(): void
    {
        // Un período terminado sin entrega ya no puede entregarse, pero sigue vigente hasta cancelarse con motivo:
        // también bloquea la salida de servicio (bloqueo conservador; el flujo completo es RF-076 / M9.3).
        $bloquea = ['futura' => true, 'vigente' => true, 'en_uso' => true, 'uso_vencido' => true,
            'vencida_sin_entrega' => true, 'liberada' => false, 'cancelada' => false];
        foreach ($bloquea as $caso => $bloqueado) {
            $recurso = $this->escenario($caso);
            $antes = $this->estadosReservas($recurso);
            foreach (['mantenimiento', 'fuera_servicio'] as $estado) {
                $this->assertSame($bloqueado ? ['estado'] : [], $this->editar($recurso, ['estado' => $estado]), "$caso → $estado");
            }
            $this->assertSame($antes, $this->estadosReservas($recurso), "$caso: ninguna reserva cambia sola");
            $this->assertSame($bloqueado ? EstadoRecurso::Disponible : EstadoRecurso::FueraServicio, $recurso->fresh()->estado, $caso);
        }
    }

    public function test_inactivacion_y_capacidad_por_clase_de_compromiso_sin_liberar_ni_cancelar_reservas(): void
    {
        foreach (['futura' => [true, true], 'vigente' => [true, true], 'en_uso' => [true, true], 'uso_vencido' => [true, true],
            'vencida_sin_entrega' => [true, false], 'liberada' => [false, false], 'cancelada' => [false, false]] as $caso => [$bloqueaInactivar, $bloqueaCapacidad]) {
            $recurso = $this->escenario($caso);
            $antes = $this->estadosReservas($recurso);
            $this->assertSame($bloqueaCapacidad ? ['cantidad_total'] : [], $this->editar($recurso, ['cantidad_total' => 5]), "$caso: capacidad");
            $this->assertSame($bloqueaInactivar ? ['motivo'] : [], $this->inactivar($recurso), "$caso: inactivación");
            $this->assertSame($antes, $this->estadosReservas($recurso), "$caso: ninguna reserva cambia sola");
            $this->assertSame($bloqueaInactivar ? EstadoRecurso::Disponible : EstadoRecurso::Inactivo, $recurso->fresh()->estado, $caso);
        }
    }

    public function test_un_uso_vencido_sin_liberar_sigue_ocupando_capacidad_futura(): void
    {
        $recurso = $this->escenario('uso_vencido');
        $this->assertSame(['cantidad'], $this->reservarDirecto($recurso, 5, '2026-12-10T08:00', '2026-12-10T12:00'));
        $this->assertSame([], $this->reservarDirecto($recurso, 4, '2026-12-10T08:00', '2026-12-10T12:00'));
    }

    // Activo M3 inhabilitado o no operativo

    private function reservarDirecto(Recurso $recurso, int $cantidad, string $inicio, string $fin): array
    {
        $utc = fn (string $local) => CarbonImmutable::createFromFormat('Y-m-d\TH:i', $local, Operacion::ZONA)->utc();
        try {
            app(CrearReserva::class)->ejecutar($this->laura, $recurso->id, ['operacion_id' => $this->operacion->id, 'actividad_id' => null,
                'cantidad' => $cantidad, 'inicio' => $utc($inicio), 'fin' => $utc($fin)]);
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }

        return [];
    }

    public function test_un_activo_m3_inhabilitado_o_no_operativo_impide_reservar_y_entregar_pero_no_cancelar(): void
    {
        $this->operacion->forceFill(['proceso_id' => $this->hidro->id])->save();
        $recurso = Recurso::factory()->en($this->area)->create(['codigo' => 'BOM-REC', 'proceso_id' => $this->hidro->id,
            'subarea_id' => $this->bombeo->id, 'activo_id' => $this->bomba->id]);
        $pendiente = $this->reserva($recurso, '2026-11-30 08:00', '2026-11-30 12:00');

        foreach ([['estado_tecnico' => EstadoTecnico::Averiado], ['estado_tecnico' => EstadoTecnico::EnMantenimiento],
            ['estado_tecnico' => EstadoTecnico::FueraDeServicio], ['activo' => false]] as $estado) {
            $this->bomba->forceFill($estado + ['estado_tecnico' => EstadoTecnico::Operativo, 'activo' => true])->save();
            $this->assertSame(['recurso'], $this->reservarDirecto($recurso, 1, '2026-12-05T08:00', '2026-12-05T12:00'), json_encode($estado));
            $this->actingAs($this->laura)->post(route('recursos.reservas.store', $recurso), $this->datosReserva(['inicio' => '2026-12-05T08:00', 'fin' => '2026-12-05T12:00']))
                ->assertSessionHasErrors('recurso', null, 'reserva');
            try {
                app(CambiarEstadoReserva::class)->activar($this->laura, $pendiente);
                $this->fail('La entrega debía rechazarse.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('ACT-BOMBA', $e->errors()['estado'][0]);
            }
            $this->assertSame(EstadoReserva::Reservada, $pendiente->fresh()->estado);
            $this->actingAs($this->laura)->get(route('recursos.show', $recurso))->assertOk()->assertSee('no admite reservas ni entregas');
            $this->actingAs($this->laura)->get(route('recursos.index'))->assertSee('activo M3 no operativo o inhabilitado')
                ->assertViewHas('contadores', fn (array $c) => $c['disponibles'] === 2);
        }
        // Cancelar sigue permitido (no se ocultan ni se liberan compromisos automáticamente).
        app(CambiarEstadoReserva::class)->cancelar($this->laura, $pendiente, 'Bomba averiada en revisión');
        $this->assertSame(EstadoReserva::Cancelada, $pendiente->fresh()->estado);

        // Con el activo operativo y habilitado, se vuelve a reservar.
        $this->bomba->forceFill(['estado_tecnico' => EstadoTecnico::Operativo, 'activo' => true])->save();
        $this->assertSame([], $this->reservarDirecto($recurso, 1, '2026-12-05T08:00', '2026-12-05T12:00'));
    }

    public function test_un_activo_representado_por_un_recurso_no_cambia_de_proceso_ni_de_subarea(): void
    {
        Recurso::factory()->en($this->area)->create(['codigo' => 'BOM-REC', 'proceso_id' => $this->hidro->id,
            'subarea_id' => $this->bombeo->id, 'activo_id' => $this->bomba->id]);
        // Edición: código y habilitación no se envían (se gestionan aparte en M3).
        $datos = fn (array $c) => array_diff_key($c + $this->datosActivo($this->hidro, $this->tipoBomba, ['subarea_id' => $this->bombeo->id]), ['codigo' => 1, 'activo' => 1]);
        $guardar = function (array $c) use ($datos): array {
            try {
                app(GuardarActivo::class)->ejecutar($this->admin, $datos($c), $this->bomba);
            } catch (ValidationException $e) {
                return array_keys($e->errors());
            }

            return [];
        };
        $this->assertSame(['proceso_id'], $guardar(['proceso_id' => $this->electrico->id, 'subarea_id' => null]));
        $this->assertSame(['subarea_id'], $guardar(['subarea_id' => null]));
        $this->assertSame([], $guardar(['nombre' => 'Bomba principal revisada', 'estado_tecnico' => 'averiado']));
        $fresca = $this->bomba->fresh();
        $this->assertSame([$this->hidro->id, $this->bombeo->id, 'Bomba principal revisada'], [$fresca->proceso_id, $fresca->subarea_id, $fresca->nombre]);
    }
}
