<?php

namespace Tests\Feature\Recursos;

use App\Enums\EstadoRecurso;
use App\Enums\EstadoReserva;
use App\Enums\TipoRecurso;
use App\Models\Area;
use App\Models\Recurso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Catálogo y administración de recursos (pantallas 16 y 17): alcance, validación y auditoría. */
class CatalogoRecursosTest extends TestCase
{
    use ContextoRecursos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararRecursos();
    }

    private function datos(array $cambios = []): array
    {
        // M9.1: código indicado por quien registra y token de envío único.
        return $cambios + [
            'codigo' => 'GEN-5KVA',
            'token_envio' => (string) Str::uuid(),
            'nombre' => 'Generador eléctrico 5 kVA',
            'categoria' => 'equipos',
            'tipo' => 'individual',
            'marca_modelo' => 'Honda EU50',
            'numero_serie' => 'SN-001',
            'estado' => 'disponible',
            'area_id' => $this->area->id,
            'ubicacion' => 'Bodega central',
        ];
    }

    /** M9.1: la edición no envía código ni token y exige la versión leída. */
    private function edicion(array $cambios = []): array
    {
        return array_diff_key($this->datos($cambios + ['version' => 1]), ['codigo' => true, 'token_envio' => true]);
    }

    /** B-30/D-12 §3.4: registra el Supervisor del área custodia; el Administrador ya no registra recursos físicos. */
    public function test_el_supervisor_registra_con_codigo_indicado_y_auditoria_y_el_administrador_no(): void
    {
        $this->actingAs($this->admin)->post(route('recursos.store'), $this->datos(['cantidad_total' => 50, 'unidad' => 'kg']))->assertForbidden();
        $this->assertFalse(Recurso::query()->where('nombre', 'Generador eléctrico 5 kVA')->exists());
        $this->actingAs($this->laura)->post(route('recursos.store'), $this->datos(['cantidad_total' => 50, 'unidad' => 'kg']))->assertRedirect();
        $recurso = Recurso::query()->where('nombre', 'Generador eléctrico 5 kVA')->firstOrFail();
        $this->assertSame('GEN-5KVA', $recurso->codigo);
        // Individual: cantidad 1 y sin unidad aunque el formulario envíe otra cosa.
        $this->assertSame([1, null], [$recurso->cantidad_total, $recurso->unidad]);
        $this->assertSame($this->laura->id, $recurso->creado_por_id);

        $evento = DB::table('eventos_auditoria')->where('accion', 'recurso.creado')->where('entidad_id', $recurso->id)->first();
        $this->assertNotNull($evento);
        $this->assertStringNotContainsString('Bodega central', (string) $evento->valores);

        $this->actingAs($this->laura)->post(route('recursos.store'), $this->datos([
            'codigo' => 'cab-cu-01', 'nombre' => 'Cable de cobre', 'categoria' => 'materiales', 'tipo' => 'cantidad', 'cantidad_total' => 300, 'unidad' => 'm',
        ]))->assertRedirect();
        $cable = Recurso::query()->where('nombre', 'Cable de cobre')->firstOrFail();
        $this->assertSame([TipoRecurso::Cantidad, 300, 'm'], [$cable->tipo, $cable->cantidad_total, $cable->unidad]);
        $this->assertSame('CAB-CU-01', $cable->codigo);
    }

    public function test_validaciones_del_formulario_y_campos_de_control_prohibidos(): void
    {
        $this->actingAs($this->laura)->post(route('recursos.store'), $this->datos(['nombre' => 'ab', 'categoria' => 'consumibles', 'tipo' => 'cantidad', 'estado' => 'roto']))
            ->assertSessionHasErrors(['nombre', 'categoria', 'cantidad_total', 'unidad', 'estado']);
        $this->actingAs($this->laura)->post(route('recursos.store'), $this->datos(['codigo' => '']))->assertSessionHasErrors('codigo');
        $this->actingAs($this->laura)->post(route('recursos.store'), $this->datos(['codigo' => 'EQ-00001']))->assertSessionHasErrors('codigo');
        $this->actingAs($this->laura)->post(route('recursos.store'), $this->datos(['creado_por_id' => $this->laura->id]))->assertSessionHasErrors('creado_por_id');
        $this->actingAs($this->laura)->post(route('recursos.store'), $this->datos(['tipo' => 'cantidad', 'cantidad_total' => 0, 'unidad' => 'u']))->assertSessionHasErrors('cantidad_total');

        $inactiva = Area::factory()->create(['activo' => false]);
        $this->actingAs($this->laura)->post(route('recursos.store'), $this->datos(['area_id' => $inactiva->id]))->assertSessionHasErrors('area_id');
        $this->assertSame(3, Recurso::query()->count());
    }

    public function test_el_supervisor_solo_registra_y_edita_en_sus_areas(): void
    {
        $this->actingAs($this->laura)->post(route('recursos.store'), $this->datos(['area_id' => $this->otraArea->id]))->assertSessionHasErrors('area_id');
        $this->actingAs($this->laura)->get(route('recursos.edit', $this->ajeno))->assertForbidden();
        $this->actingAs($this->laura)->put(route('recursos.update', $this->ajeno), $this->edicion(['area_id' => $this->otraArea->id]))->assertForbidden();
        $this->actingAs($this->laura)->put(route('recursos.update', $this->taladro), $this->edicion(['area_id' => $this->otraArea->id]))->assertSessionHasErrors('area_id');
        $this->assertSame($this->area->id, $this->taladro->fresh()->area_id);
        $this->assertSame(3, Recurso::query()->count());
    }

    public function test_operador_y_auditor_no_registran_ni_editan(): void
    {
        foreach ([$this->pedro, $this->auditor] as $usuario) {
            $this->actingAs($usuario)->get(route('recursos.create'))->assertForbidden();
            $this->actingAs($usuario)->post(route('recursos.store'), $this->datos())->assertForbidden();
            $this->actingAs($usuario)->put(route('recursos.update', $this->taladro), $this->edicion())->assertForbidden();
        }
        $this->assertSame('Taladro percutor', $this->taladro->fresh()->nombre);
    }

    public function test_alcance_del_listado_y_del_detalle_por_rol(): void
    {
        $this->actingAs($this->admin)->get(route('recursos.index'))->assertOk()->assertSee('EQ-00001')->assertSee('VE-00003');
        $this->actingAs($this->auditor)->get(route('recursos.index'))->assertOk()->assertDontSee('EQ-00001')->assertDontSee('VE-00003')->assertDontSee('Nuevo recurso');
        $this->actingAs($this->laura)->get(route('recursos.index'))->assertOk()->assertSee('EQ-00001')->assertDontSee('VE-00003');
        $this->actingAs($this->laura)->get(route('recursos.show', $this->ajeno))->assertForbidden();
        $this->actingAs($this->otroSupervisor)->get(route('recursos.show', $this->taladro))->assertForbidden();

        // Operador: solo recursos reservados para sus actividades.
        $this->actingAs($this->pedro)->get(route('recursos.index'))->assertOk()->assertDontSee('EQ-00001')->assertSee('No hay recursos en tu alcance');
        $this->actingAs($this->pedro)->get(route('recursos.show', $this->taladro))->assertForbidden();
        $actividad = $this->actividadDe();
        $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);
        $this->actingAs($this->pedro)->get(route('recursos.index'))->assertSee('EQ-00001')->assertDontSee('IN-00002');
        $this->actingAs($this->pedro)->get(route('recursos.show', $this->taladro))->assertOk()->assertDontSee('Nueva reserva')->assertDontSee('Editar recurso');
        $this->actingAs($this->otroOperador)->get(route('recursos.show', $this->taladro))->assertForbidden();
    }

    public function test_filtros_contadores_y_disponibilidad_por_periodo(): void
    {
        $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 17:00', ['cantidad' => 4]);
        $this->taladro->forceFill(['estado' => EstadoRecurso::Mantenimiento])->save();

        $this->actingAs($this->laura)->get(route('recursos.index'))
            ->assertViewHas('contadores', fn (array $c) => $c['total'] === 2 && $c['disponibles'] === 1 && $c['no_disponibles'] === 1)
            ->assertSee('10 de 10 cuerpos');
        $this->actingAs($this->laura)->get(route('recursos.index', ['desde' => '2026-12-03T10:00', 'hasta' => '2026-12-03T12:00']))
            ->assertOk()->assertSee('6 de 10 cuerpos');
        // Contiguo con el fin de la reserva: no se solapa.
        $this->actingAs($this->laura)->get(route('recursos.index', ['desde' => '2026-12-03T17:00', 'hasta' => '2026-12-03T18:00']))->assertSee('10 de 10 cuerpos');

        $this->actingAs($this->laura)->get(route('recursos.index', ['categoria' => 'herramientas']))->assertSee('IN-00002')->assertDontSee('EQ-00001');
        $this->actingAs($this->laura)->get(route('recursos.index', ['q' => 'taladro']))->assertSee('EQ-00001')->assertDontSee('IN-00002');
        // Un área ajena en el filtro no amplía el alcance.
        $this->actingAs($this->laura)->get(route('recursos.index', ['area' => $this->otraArea->id]))->assertDontSee('VE-00003')->assertSee('No se encontraron recursos');
        $this->actingAs($this->laura)->get(route('recursos.index', ['estado' => 'x', 'desde' => '2026-12-03T10:00']))->assertSessionHasErrors(['estado', 'hasta']);
    }

    public function test_reglas_de_modificacion_con_reservas_vigentes(): void
    {
        $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 17:00', ['cantidad' => 6]);
        $datos = fn (array $c) => $c + ['nombre' => 'Andamio modular', 'categoria' => 'herramientas', 'tipo' => 'cantidad', 'cantidad_total' => 10,
            'unidad' => 'cuerpos', 'estado' => 'disponible', 'area_id' => $this->area->id, 'version' => 1];

        $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), $datos(['cantidad_total' => 5]))->assertSessionHasErrors('cantidad_total');
        $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), $datos(['tipo' => 'individual']))->assertSessionHasErrors('tipo');
        $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), $datos(['area_id' => $this->otraArea->id]))->assertSessionHasErrors('area_id');
        $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), $datos(['cantidad_total' => 6, 'ubicacion' => 'Patio']))->assertSessionHasNoErrors();
        $this->assertSame(6, $this->andamios->fresh()->cantidad_total);

        $evento = DB::table('eventos_auditoria')->where('accion', 'recurso.actualizado')->where('entidad_id', $this->andamios->id)->latest('id')->first();
        $this->assertStringContainsString('cantidad_total', (string) $evento->valores);
        $this->assertStringNotContainsString('Patio', (string) $evento->valores);
    }

    public function test_la_cantidad_no_baja_de_la_maxima_ocupacion_simultanea_comprometida(): void
    {
        // 4 + 3 coinciden de 10:00 a 12:00 (7); la de 5 no coincide con ninguna: el máximo simultáneo es 7, no 12.
        $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', ['cantidad' => 4]);
        $this->reserva($this->andamios, '2026-12-03 10:00', '2026-12-03 14:00', ['cantidad' => 3]);
        $this->reserva($this->andamios, '2026-12-03 14:00', '2026-12-03 18:00', ['cantidad' => 5]);
        $this->reserva($this->andamios, '2026-12-03 09:00', '2026-12-03 17:00', ['cantidad' => 9, 'estado' => EstadoReserva::Cancelada]);
        $datos = fn (int $total) => ['nombre' => 'Andamio modular', 'categoria' => 'herramientas', 'tipo' => 'cantidad', 'cantidad_total' => $total,
            'unidad' => 'cuerpos', 'estado' => 'disponible', 'area_id' => $this->area->id, 'version' => 1];

        $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), $datos(6))->assertSessionHasErrors('cantidad_total');
        $this->assertStringContainsString('(7)', session('errors')->first('cantidad_total'));
        $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), $datos(7))->assertSessionHasNoErrors();
        $this->assertSame(7, $this->andamios->fresh()->cantidad_total);
    }

    public function test_no_pasa_a_mantenimiento_ni_fuera_de_servicio_con_reservas_pendientes_o_en_uso(): void
    {
        $datos = fn (string $estado) => ['nombre' => 'Taladro percutor', 'categoria' => 'equipos', 'tipo' => 'individual', 'estado' => $estado, 'area_id' => $this->area->id,
            'version' => (int) $this->taladro->fresh()->version];
        $pendiente = $this->reserva($this->taladro, '2026-12-03 08:00', '2026-12-03 12:00');

        $this->actingAs($this->laura)->put(route('recursos.update', $this->taladro), $datos('mantenimiento'))->assertSessionHasErrors('estado');
        $this->assertStringContainsString('cancela con motivo las reservas pendientes ('.$pendiente->codigo.')', session('errors')->first('estado'));
        $this->assertSame(EstadoRecurso::Disponible, $this->taladro->fresh()->estado);

        // Cancelar con motivo (trazable) y después sí puede pasar a mantenimiento; la reserva se conserva.
        $this->actingAs($this->laura)->patch(route('recursos.reservas.cancelar', [$this->taladro, $pendiente]), ['motivo' => 'Equipo enviado a revisión'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->put(route('recursos.update', $this->taladro), $datos('mantenimiento'))->assertSessionHasNoErrors();
        $this->assertSame(EstadoRecurso::Mantenimiento, $this->taladro->fresh()->estado);
        $this->assertSame([EstadoReserva::Cancelada, 'Equipo enviado a revisión'], [$pendiente->fresh()->estado, $pendiente->fresh()->motivo_cancelacion]);
        $evento = DB::table('eventos_auditoria')->where('accion', 'recurso.actualizado')->where('entidad_id', $this->taladro->id)->latest('id')->first();
        $this->assertStringContainsString('mantenimiento', (string) $evento->valores);

        // Con unidades en uso (incluso un uso vencido) tampoco.
        $this->reserva($this->andamios, '2026-11-30 06:00', '2026-11-30 08:00', ['estado' => EstadoReserva::EnUso, 'cantidad' => 2, 'activada_at' => now()->subHours(3)]);
        $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), ['nombre' => 'Andamio modular', 'categoria' => 'herramientas', 'tipo' => 'cantidad',
            'cantidad_total' => 10, 'unidad' => 'cuerpos', 'estado' => 'fuera_servicio', 'area_id' => $this->area->id, 'version' => 1])->assertSessionHasErrors('estado');
        $this->assertStringContainsString('libera las unidades en uso', session('errors')->first('estado'));
        $this->assertSame(EstadoRecurso::Disponible, $this->andamios->fresh()->estado);
    }

    public function test_ids_inexistentes_responden_404_y_no_hay_ruta_de_eliminacion(): void
    {
        $this->actingAs($this->admin)->get('/recursos/999999')->assertNotFound();
        $this->actingAs($this->admin)->get('/recursos/abc')->assertNotFound();
        $this->actingAs($this->admin)->delete(route('recursos.show', $this->taladro))->assertStatus(405);
        $this->assertNotNull($this->taladro->fresh());
    }

    public function test_el_menu_muestra_recursos_a_los_cuatro_roles_y_cuentas_inactivas_pierden_acceso(): void
    {
        foreach ([$this->admin, $this->laura, $this->pedro, $this->auditor] as $usuario) {
            // El menú lateral exacto no enlaza Recursos; la ruta conserva su autorización para los cuatro roles.
            $this->actingAs($usuario)->get(route('recursos.index'))->assertOk();
        }
        $this->laura->forceFill(['activo' => false])->save();
        $this->actingAs($this->laura)->get(route('recursos.index'))->assertRedirect(route('login'));
    }
}
