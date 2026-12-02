<?php

namespace Tests\Feature\Operaciones;

use App\Actions\Operaciones\CrearOperacion;
use App\Enums\EstadoOperacion;
use App\Enums\Prioridad;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GestionOperacionesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Area $area;

    private User $laura;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->administrador()->create(['name' => 'Carlos Admin']);
        $this->area = Area::factory()->create(['codigo' => 'AREA-MNT', 'nombre' => 'Mantenimiento']);
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez']);
        $this->area->supervisores()->attach($this->laura->id);
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'nombre' => 'Mantenimiento preventivo de tableros',
            'objetivo' => 'Garantizar la continuidad eléctrica de la planta norte.',
            'descripcion' => 'Maniobra de bloqueo, inspección termográfica y reapriete.',
            'area_id' => $this->area->id,
            'supervisor_id' => $this->laura->id,
            'prioridad' => 'alta',
            'fecha_inicio' => '2026-12-01',
            'fecha_limite' => '2026-12-20',
            'accion' => 'borrador',
        ];
    }

    private function eventos(string $accion): Collection
    {
        return DB::table('eventos_auditoria')->where('accion', $accion)->get();
    }

    // ---- Alta ----

    /** B-30: crear órdenes es operativo; el Administrador queda rechazado y la Supervisora del área crea. */
    public function test_supervisor_crea_borrador_con_codigo_generado_y_auditoria_y_el_administrador_no(): void
    {
        $this->actingAs($this->admin)->get(route('operaciones.create'))->assertForbidden();
        $this->post(route('operaciones.store'), $this->datos())->assertForbidden();
        $this->assertSame(0, Operacion::count());

        $formulario = $this->actingAs($this->laura)->get(route('operaciones.create'))->assertOk()
            ->assertSee('Crear nueva operación')->assertSee('AREA-MNT · Mantenimiento')->assertSee('Laura Gómez');
        // El formulario no pide presupuesto (el menú lateral sí enlaza Finanzas → Presupuestos).
        $this->assertStringNotContainsStringIgnoringCase('presupuesto', $this->contenidoPrincipal($formulario));

        $respuesta = $this->post(route('operaciones.store'), $this->datos());
        $operacion = Operacion::sole();
        $respuesta->assertRedirect(route('operaciones.show', $operacion))->assertSessionHasNoErrors();

        $this->assertMatchesRegularExpression('/^OP-\d{4}-\d{5}$/', $operacion->codigo);
        $this->assertSame(sprintf('OP-%d-%05d', now(Operacion::ZONA)->year, $operacion->id), $operacion->codigo);
        $this->assertSame([EstadoOperacion::Borrador, Prioridad::Alta, $this->area->id, $this->laura->id, $this->laura->id],
            [$operacion->estado, $operacion->prioridad, $operacion->area_id, $operacion->supervisor_id, $operacion->creado_por_id]);
        $this->assertSame(['2026-12-01', '2026-12-20'], [$operacion->getRawOriginal('fecha_inicio'), $operacion->getRawOriginal('fecha_limite')]);
        $this->assertSame(1, $operacion->transiciones()->count());

        $evento = $this->eventos('operacion.creada')->sole();
        $this->assertSame(['operacion', $operacion->id, $this->laura->id, null], [$evento->entidad_tipo, $evento->entidad_id, $evento->actor_id, $evento->user_id]);
        $valores = json_decode($evento->valores, true);
        $this->assertSame(['codigo', 'area_id', 'supervisor_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado'], array_keys($valores));
        $this->assertSame('borrador', $valores['estado']['despues']);
        // Los textos libres nunca se copian a la bitácora.
        $bitacora = DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('planta norte', $bitacora);
        $this->assertStringNotContainsString('termográfica', $bitacora);

        $this->get(route('operaciones.show', $operacion))->assertOk()
            ->assertSee($operacion->codigo)->assertSee('Borrador')->assertSee('Laura Gómez')
            ->assertSee('Registrada como borrador')->assertSee('Operación registrada')->assertSee('Supervisor: Laura Gómez')
            ->assertSee('Planificar')->assertSee('Cancelar operación');
    }

    public function test_supervisor_crea_y_planifica_en_su_area(): void
    {
        $this->actingAs($this->laura)->post(route('operaciones.store'), $this->datos(['accion' => 'planificar']))
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($s) => str_contains($s, 'planificada'));
        $operacion = Operacion::sole();
        $this->assertSame(EstadoOperacion::Planificada, $operacion->estado);
        $this->assertSame(2, $operacion->transiciones()->count());
        $this->assertCount(1, $this->eventos('operacion.creada'));
        $this->assertCount(1, $this->eventos('operacion.estado_cambiado'));
    }

    public function test_supervisor_no_crea_en_areas_que_no_supervisa(): void
    {
        $otra = Area::factory()->create(['codigo' => 'AREA-LOG']);
        $diego = User::factory()->rol('supervisor')->create();
        $otra->supervisores()->attach($diego->id);

        $this->actingAs($this->laura)->get(route('operaciones.create'))->assertDontSee('AREA-LOG');
        $this->post(route('operaciones.store'), $this->datos(['area_id' => $otra->id, 'supervisor_id' => $diego->id]))
            ->assertSessionHasErrors('area_id');
        $this->assertSame(0, Operacion::count());
    }

    public function test_el_supervisor_debe_estar_asignado_al_area_y_activo(): void
    {
        $ajeno = User::factory()->rol('supervisor')->create();
        $inactivo = User::factory()->rol('supervisor')->inactivo()->create();
        $this->area->supervisores()->attach($inactivo->id);
        $operador = User::factory()->create();
        $this->actingAs($this->laura);

        $this->post(route('operaciones.store'), $this->datos(['supervisor_id' => $ajeno->id]))->assertSessionHasErrors('supervisor_id');
        $this->post(route('operaciones.store'), $this->datos(['supervisor_id' => $inactivo->id]))->assertSessionHasErrors('supervisor_id');
        $this->post(route('operaciones.store'), $this->datos(['supervisor_id' => $operador->id]))->assertSessionHasErrors('supervisor_id');
        $this->post(route('operaciones.store'), $this->datos(['supervisor_id' => $this->admin->id]))->assertSessionHasErrors('supervisor_id');
        $this->assertSame(0, Operacion::count());
    }

    public function test_solo_areas_activas(): void
    {
        $inactiva = Area::factory()->inactiva()->create(['codigo' => 'AREA-OLD']);
        $inactiva->supervisores()->attach($this->laura->id);
        $this->actingAs($this->laura)->get(route('operaciones.create'))->assertDontSee('AREA-OLD');
        $this->post(route('operaciones.store'), $this->datos(['area_id' => $inactiva->id]))->assertSessionHasErrors('area_id');
        $this->post(route('operaciones.store'), $this->datos(['area_id' => 999999]))->assertSessionHasErrors('area_id');
        $this->assertSame(0, Operacion::count());
    }

    public function test_validaciones_de_campos_fechas_y_campos_protegidos(): void
    {
        $this->actingAs($this->laura);
        $this->post(route('operaciones.store'), $this->datos(['nombre' => '', 'objetivo' => 'corto', 'descripcion' => str_repeat('x', 5001)]))
            ->assertSessionHasErrors(['nombre', 'objetivo', 'descripcion']);
        $this->post(route('operaciones.store'), $this->datos(['prioridad' => 'p0']))->assertSessionHasErrors('prioridad');
        $this->post(route('operaciones.store'), $this->datos(['fecha_limite' => '2026-11-30']))->assertSessionHasErrors('fecha_limite');
        $this->assertStringContainsString('igual o posterior', session('errors')->first('fecha_limite'));
        $this->post(route('operaciones.store'), $this->datos(['fecha_inicio' => '01/12/2026']))->assertSessionHasErrors('fecha_inicio');
        $this->post(route('operaciones.store'), $this->datos(['fecha_inicio' => '2026-02-30']))->assertSessionHasErrors('fecha_inicio');
        $this->post(route('operaciones.store'), $this->datos(['accion' => 'finalizar']))->assertSessionHasErrors('accion');
        $this->post(route('operaciones.store'), $this->datos(['codigo' => 'OP-1', 'estado' => 'finalizada', 'creado_por_id' => 1, 'presupuesto' => 5000]))
            ->assertSessionHasErrors(['codigo', 'estado', 'creado_por_id', 'presupuesto']);
        $this->assertSame(0, Operacion::count());

        // Mismo día de inicio y límite es válido.
        $this->post(route('operaciones.store'), $this->datos(['fecha_limite' => '2026-12-01']))->assertSessionHasNoErrors();
    }

    public function test_la_accion_revalida_relaciones_dentro_de_la_transaccion(): void
    {
        // Carrera: el supervisor a cargo deja de estar asignado al área entre la validación y el guardado. Quien crea es otra
        // supervisora del área (B-30: el Administrador ya no crea órdenes).
        $marta = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach($marta->id);
        $this->area->supervisores()->detach($this->laura->id);
        try {
            app(CrearOperacion::class)->ejecutar($marta, array_diff_key($this->datos(), ['accion' => 1]));
            $this->fail('Se esperaba la revalidación del supervisor.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('supervisor_id', $e->errors());
        }
        $this->assertSame(0, Operacion::count());
        $this->assertSame(0, DB::table('operacion_transiciones')->count());
        $this->assertCount(0, $this->eventos('operacion.creada'));
    }

    public function test_los_codigos_son_unicos_y_consecutivos_por_identificador(): void
    {
        $this->actingAs($this->laura);
        $this->post(route('operaciones.store'), $this->datos());
        $this->post(route('operaciones.store'), $this->datos(['nombre' => 'Segunda operación']));
        $codigos = Operacion::orderBy('id')->pluck('codigo')->all();
        $this->assertCount(2, array_unique($codigos));
    }

    // ---- Edición ----

    public function test_edita_datos_y_cambia_supervisor_con_auditoria(): void
    {
        $diego = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales']);
        $this->area->supervisores()->attach($diego->id);
        $operacion = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnEjecucion)
            ->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-10', 'prioridad' => Prioridad::Media]);

        $this->actingAs($this->laura)->get(route('operaciones.edit', $operacion))->assertOk()
            ->assertSee('El área ya no puede cambiarse')->assertSee('Diego Morales');
        $this->put(route('operaciones.update', $operacion), [
            'nombre' => 'Nombre actualizado', 'objetivo' => $operacion->objetivo, 'descripcion' => '',
            'supervisor_id' => $diego->id, 'prioridad' => 'critica', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-15',
            'motivo_reprogramacion' => 'Ampliación del alcance acordada',
        ])->assertRedirect(route('operaciones.show', $operacion))->assertSessionHasNoErrors();

        $operacion->refresh();
        $this->assertSame(['Nombre actualizado', $diego->id, Prioridad::Critica, '2026-12-15', EstadoOperacion::EnEjecucion],
            [$operacion->nombre, $operacion->supervisor_id, $operacion->prioridad, $operacion->fecha_limite->format('Y-m-d'), $operacion->estado]);

        $evento = $this->eventos('operacion.actualizada')->sole();
        $this->assertEqualsCanonicalizing(['nombre', 'supervisor_id', 'prioridad', 'fecha_limite'], json_decode($evento->campos, true));
        $this->assertSame([
            'supervisor_id' => ['antes' => $this->laura->id, 'despues' => $diego->id],
            'prioridad' => ['antes' => 'media', 'despues' => 'critica'],
            'fecha_limite' => ['antes' => '2026-12-10', 'despues' => '2026-12-15'],
        ], json_decode($evento->valores, true));

        $this->actingAs($this->admin)->get(route('operaciones.show', $operacion))
            ->assertSee('Supervisor: Laura Gómez → Diego Morales')->assertSee('Prioridad: Media → Crítica')
            ->assertSee('Fecha límite: 10/12/2026 → 15/12/2026')->assertSee('Campos: nombre');
    }

    public function test_el_area_solo_cambia_en_borrador(): void
    {
        $otra = Area::factory()->create(['codigo' => 'AREA-LOG']);
        $otra->supervisores()->attach($this->laura->id);
        $base = fn (Operacion $o) => [
            'nombre' => $o->nombre, 'objetivo' => $o->objetivo, 'supervisor_id' => $this->laura->id, 'prioridad' => 'media',
            'fecha_inicio' => $o->fecha_inicio->format('Y-m-d'), 'fecha_limite' => $o->fecha_limite->format('Y-m-d'), 'area_id' => $otra->id,
        ];

        $borrador = Operacion::factory()->en($this->area, $this->laura)->create();
        $this->actingAs($this->laura)->put(route('operaciones.update', $borrador), $base($borrador))->assertSessionHasNoErrors();
        $this->assertSame($otra->id, $borrador->fresh()->area_id);
        $this->assertSame(['antes' => $this->area->id, 'despues' => $otra->id], json_decode($this->eventos('operacion.actualizada')->sole()->valores, true)['area_id']);

        $planificada = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)->create();
        $this->put(route('operaciones.update', $planificada), $base($planificada))->assertSessionHasErrors('area_id');
        $this->assertSame($this->area->id, $planificada->fresh()->area_id);
    }

    public function test_cambio_de_supervisor_exige_que_supervise_el_area(): void
    {
        $ajeno = User::factory()->rol('supervisor')->create();
        $operacion = Operacion::factory()->en($this->area, $this->laura)->create();
        $this->actingAs($this->laura)->put(route('operaciones.update', $operacion), [
            'nombre' => $operacion->nombre, 'objetivo' => $operacion->objetivo, 'supervisor_id' => $ajeno->id, 'prioridad' => 'media',
            'fecha_inicio' => $operacion->fecha_inicio->format('Y-m-d'), 'fecha_limite' => $operacion->fecha_limite->format('Y-m-d'),
        ])->assertSessionHasErrors('supervisor_id');
        $this->assertSame($this->laura->id, $operacion->fresh()->supervisor_id);
    }

    public function test_operaciones_terminales_no_admiten_edicion(): void
    {
        foreach ([EstadoOperacion::Finalizada, EstadoOperacion::Cancelada] as $estado) {
            $operacion = Operacion::factory()->en($this->area, $this->laura)->estado($estado)->create();
            $this->actingAs($this->laura)->get(route('operaciones.edit', $operacion))->assertForbidden();
            $this->put(route('operaciones.update', $operacion), ['nombre' => 'X'])->assertForbidden();
            $this->get(route('operaciones.show', $operacion))->assertOk()->assertDontSee('Editar operación')->assertSee('no admite edición ordinaria');
        }
    }

    public function test_el_estado_y_el_codigo_no_se_modifican_desde_la_edicion(): void
    {
        $operacion = Operacion::factory()->en($this->area, $this->laura)->create();
        $this->actingAs($this->laura)->put(route('operaciones.update', $operacion), [
            'nombre' => 'X nombre', 'objetivo' => $operacion->objetivo, 'supervisor_id' => $this->laura->id, 'prioridad' => 'media',
            'fecha_inicio' => $operacion->fecha_inicio->format('Y-m-d'), 'fecha_limite' => $operacion->fecha_limite->format('Y-m-d'),
            'estado' => 'finalizada', 'codigo' => 'OP-HACK',
        ])->assertSessionHasErrors(['estado', 'codigo']);
        $this->assertSame([EstadoOperacion::Borrador, $operacion->codigo], [$operacion->fresh()->estado, $operacion->fresh()->codigo]);
    }

    public function test_guardar_sin_cambios_no_genera_auditoria(): void
    {
        $operacion = Operacion::factory()->en($this->area, $this->laura)->create(['descripcion' => null]);
        $this->actingAs($this->laura)->put(route('operaciones.update', $operacion), [
            'nombre' => $operacion->nombre, 'objetivo' => $operacion->objetivo, 'supervisor_id' => $this->laura->id, 'prioridad' => 'media',
            'fecha_inicio' => $operacion->fecha_inicio->format('Y-m-d'), 'fecha_limite' => $operacion->fecha_limite->format('Y-m-d'),
        ])->assertSessionHasNoErrors();
        $this->assertCount(0, $this->eventos('operacion.actualizada'));
    }

    // ---- Listado ----

    public function test_busqueda_filtros_y_orden(): void
    {
        $diego = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales']);
        $logistica = Area::factory()->create(['codigo' => 'AREA-LOG', 'nombre' => 'Logística']);
        $a = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnEjecucion)
            ->create(['nombre' => 'Revisión de tableros', 'prioridad' => Prioridad::Baja, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-05']);
        $b = Operacion::factory()->en($logistica, $diego)->estado(EstadoOperacion::Planificada)
            ->create(['nombre' => 'Inventario de almacén', 'prioridad' => Prioridad::Critica, 'fecha_inicio' => '2027-01-10', 'fecha_limite' => '2027-01-20']);

        $this->actingAs($this->admin);
        $this->get(route('operaciones.index', ['q' => 'tableros']))->assertSee('Revisión de tableros')->assertDontSee('Inventario de almacén');
        $this->get(route('operaciones.index', ['q' => mb_strtolower($b->codigo)]))->assertSee('Inventario de almacén')->assertDontSee('Revisión de tableros');
        $this->get(route('operaciones.index', ['estado' => 'en_ejecucion']))->assertSee('Revisión de tableros')->assertDontSee('Inventario de almacén');
        $this->get(route('operaciones.index', ['prioridad' => 'critica']))->assertSee('Inventario de almacén')->assertDontSee('Revisión de tableros');
        $this->get(route('operaciones.index', ['area' => $logistica->id]))->assertSee('Inventario de almacén')->assertDontSee('Revisión de tableros');
        $this->get(route('operaciones.index', ['supervisor' => $this->laura->id]))->assertSee('Revisión de tableros')->assertDontSee('Inventario de almacén');
        $this->get(route('operaciones.index', ['desde' => '2026-12-04', 'hasta' => '2026-12-31']))->assertSee('Revisión de tableros')->assertDontSee('Inventario de almacén');
        $this->get(route('operaciones.index', ['desde' => '2026-12-06']))->assertSee('Inventario de almacén')->assertDontSee('Revisión de tableros');
        $this->get(route('operaciones.index', ['q' => '%']))->assertSee('No se encontraron operaciones');

        $this->get(route('operaciones.index', ['orden' => 'prioridad']))
            ->assertViewHas('operaciones', fn ($p) => $p->pluck('id')->all() === [$b->id, $a->id]);
        $this->get(route('operaciones.index', ['orden' => 'fecha_limite']))
            ->assertViewHas('operaciones', fn ($p) => $p->pluck('id')->all() === [$a->id, $b->id]);
    }

    public function test_atraso_calculado_y_contadores(): void
    {
        $vencida = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnEjecucion)
            ->create(['nombre' => 'Operación vencida', 'fecha_inicio' => now(Operacion::ZONA)->subDays(10)->toDateString(), 'fecha_limite' => now(Operacion::ZONA)->subDays(2)->toDateString()]);
        Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Finalizada)
            ->create(['nombre' => 'Finalizada antigua', 'fecha_inicio' => '2025-01-01', 'fecha_limite' => '2025-01-02']);
        Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)
            ->create(['nombre' => 'Vence hoy', 'fecha_limite' => now(Operacion::ZONA)->toDateString(), 'fecha_inicio' => now(Operacion::ZONA)->toDateString()]);

        $this->actingAs($this->admin)->get(route('operaciones.index'))
            ->assertSee('Atrasada 2 días')
            ->assertViewHas('contadores', ['total' => 3, 'planificadas' => 1, 'en_ejecucion' => 1, 'atrasadas' => 1, 'finalizadas' => 1]);
        $this->get(route('operaciones.index', ['atrasadas' => 1]))
            ->assertSee('Operación vencida')->assertDontSee('Finalizada antigua')->assertDontSee('Vence hoy');
        $this->get(route('operaciones.show', $vencida))->assertSee('2 días de atraso');
    }

    public function test_filtros_no_permitidos_se_rechazan(): void
    {
        $this->actingAs($this->admin);
        $this->get(route('operaciones.index', ['estado' => 'pausada']))->assertRedirect(route('operaciones.index'))->assertSessionHasErrors('estado');
        $this->get(route('operaciones.index', ['orden' => 'presupuesto']))->assertSessionHasErrors('orden');
        $this->get(route('operaciones.index', ['prioridad' => 'p1']))->assertSessionHasErrors('prioridad');
        $this->get(route('operaciones.index', ['area' => 'x']))->assertSessionHasErrors('area');
        $this->get(route('operaciones.index', ['desde' => '2026-12-10', 'hasta' => '2026-12-01']))->assertSessionHasErrors('hasta');
    }

    public function test_paginacion_de_quince_en_quince(): void
    {
        Operacion::factory()->count(16)->en($this->area, $this->laura)->create();
        $this->actingAs($this->admin)->get(route('operaciones.index'))->assertSee('Mostrando 1–15 de 16 operaciones');
        $this->get(route('operaciones.index', ['page' => 2, 'estado' => 'borrador']))->assertSee('Mostrando 16–16 de 16 operaciones')->assertSee('estado=borrador', false);
    }

    public function test_estado_vacio_para_quien_puede_crear(): void
    {
        $this->actingAs($this->laura)->get(route('operaciones.index'))->assertOk()
            ->assertSee('No hay operaciones en tu alcance')->assertSee('Registra la primera operación');
        // B-30: el Administrador consulta, pero no se le ofrece registrar órdenes.
        $this->actingAs($this->admin)->get(route('operaciones.index'))->assertOk()->assertDontSee('Registra la primera operación');
    }
}
