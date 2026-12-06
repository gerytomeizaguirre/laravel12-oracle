<?php

namespace Tests\Feature\Infraestructura;

use App\Enums\EstadoTareaTrabajo;
use App\Enums\EstadoTicket;
use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Proceso;
use App\Models\TareaTrabajo;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/** Fase 1, bloque C: avance por tareas, entidad obligatoria y «Tareas por ejecutar». */
class MantenimientosTareasFase1Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $operador2;

    private Proceso $elec;

    private Activo $activo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create(['nombre' => 'Área A']);
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'area_id' => $area->id]);
        $tipo = $this->tipo([$this->elec]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['name' => 'Laura Supervisora', 'area_id' => $area->id]);
        $area->supervisores()->attach($this->supervisor->id);
        $this->operador = User::factory()->rol('operador')->create(['name' => 'Pedro Operador', 'area_id' => $area->id]);
        $this->operador2 = User::factory()->rol('operador')->create(['name' => 'Rosa Operadora', 'area_id' => $area->id]);
        foreach ([$this->supervisor, $this->operador, $this->operador2] as $u) {
            $this->elec->usuarios()->attach($u, ['activo' => true]);
        }
        $infra = new InfraestructuraCritica;
        $infra->forceFill(['codigo' => 'INF-1', 'nombre' => 'Planta', 'area_id' => $area->id, 'criticidad' => 'alta', 'estado' => 'operativa', 'creado_por_id' => $this->admin->id,
            'supervisor_id' => $this->supervisor->id])->save();
        $this->activo = $this->activo($this->elec, $tipo, ['codigo' => 'PLT-1', 'infraestructura_id' => $infra->id]);
    }

    private function mantenimiento(): Mantenimiento
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $this->activo->id, 'tipo' => 'preventivo',
            'nombre' => 'Preventivo de planta', 'periodicidad' => 'mensual', 'fecha_programada' => '2026-03-02', 'responsable_id' => $this->operador->id])
            ->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
    }

    private function tarea(Mantenimiento $m, string $descripcion, string $fecha, ?User $responsable = null): TareaTrabajo
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.tareas.store', $m), ['descripcion' => $descripcion,
            'responsable_id' => ($responsable ?? $this->operador)->id, 'fecha_prevista' => $fecha])->assertSessionHasNoErrors();

        return TareaTrabajo::query()->latest('id')->firstOrFail();
    }

    public function test_c2_avance_por_tareas_excluye_eliminadas_y_no_cierra_el_mantenimiento(): void
    {
        $m = $this->mantenimiento();
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()->assertSee('Sin tareas registradas')->assertDontSee('aria-valuenow', false)
            ->assertSee('el mantenimiento no se considera completado');
        // Paso 2: un mantenimiento cerrado sin tareas no se presenta como «no completado».
        $cerrado = $this->mantenimiento();
        $cerrado->forceFill(['estado' => 'finalizado'])->save();
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $cerrado))->assertOk()->assertSee('Sin tareas registradas')
            ->assertDontSee('no se considera completado');

        $tareas = collect(range(1, 4))->map(fn ($i) => $this->tarea($m, "Tarea {$i}", '2026-03-02'));
        $borrar = $this->tarea($m, 'Tarea duplicada', '2026-03-02');
        $this->actingAs($this->supervisor)->patch(route('mantenimientos.estado', $m), ['estado' => 'aprobado'])->assertSessionHasNoErrors();
        $this->actingAs($this->operador)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        foreach ($tareas->take(3) as $t) {
            $this->actingAs($this->operador)->patch(route('tareas-trabajo.avance', $t), ['estado' => 'completada', 'comentario' => 'Hecho',
                'evidencia' => UploadedFile::fake()->image('foto.jpg')])->assertSessionHasNoErrors();
        }
        $this->actingAs($this->supervisor)->delete(route('tareas-trabajo.destroy', $borrar), ['motivo' => 'Duplicada por error', 'confirmacion' => '1'])->assertSessionHasNoErrors();

        // 3 de 4 vigentes (la eliminada no cuenta como pendiente ni como total).
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()
            ->assertSee('3 de 4 completadas (75 %)')->assertSee('aria-valuenow="75"', false);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.index'))->assertOk()->assertSee('3/4 · 75 %');

        $this->actingAs($this->operador)->patch(route('tareas-trabajo.avance', $tareas->last()), ['estado' => 'completada', 'comentario' => 'Hecho'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertSee('4 de 4 completadas (100 %)');
        // El 100 % no cierra: se envía a revisión y el Supervisor revisa la calidad.
        $this->assertSame('en_ejecucion', $m->fresh()->estado->value);
        $this->actingAs($this->operador)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_revision'])->assertSessionHasNoErrors();
        $this->actingAs($this->operador)->post(route('mantenimientos.revision', $m), ['resultado' => 'conforme', 'lista' => ['tareas', 'evidencias', 'materiales', 'equipo']])->assertForbidden();
        $this->actingAs($this->supervisor)->post(route('mantenimientos.revision', $m), ['resultado' => 'conforme', 'lista' => ['tareas', 'evidencias', 'materiales', 'equipo'],
            'observaciones' => 'Trabajo terminado'])->assertSessionHasNoErrors();
        $this->assertSame('finalizado', $m->fresh()->estado->value);
    }

    public function test_c3_una_tarea_siempre_tiene_una_sola_entidad_principal(): void
    {
        $sola = new TareaTrabajo;
        $sola->forceFill(['descripcion' => 'Suelta', 'responsable_id' => $this->operador->id, 'fecha_prevista' => '2026-03-02',
            'estado' => EstadoTareaTrabajo::Pendiente, 'creado_por_id' => $this->supervisor->id]);
        $this->expectException(\LogicException::class);
        $sola->save();
    }

    public function test_c4_trabajo_de_hoy_por_rol_sin_tareas_ajenas(): void
    {
        $m = $this->mantenimiento();
        $this->tarea($m, 'Revisión de hoy', '2026-03-02');
        $this->tarea($m, 'Revisión atrasada', '2026-02-25');
        $this->tarea($m, 'Revisión próxima', '2026-03-06');
        $this->tarea($m, 'Revisión lejana', '2026-04-20');
        $deRosa = $this->tarea($m, 'Tarea de Rosa', '2026-03-02', $this->operador2);
        $borrada = $this->tarea($m, 'Inspección retirada del plan', '2026-03-02');
        $this->actingAs($this->supervisor)->delete(route('tareas-trabajo.destroy', $borrada), ['motivo' => 'Ya no aplica al plan', 'confirmacion' => '1'])->assertSessionHasNoErrors();

        // Operador: solo lo suyo, en sus grupos, con mantenimiento, responsable y estado; nada eliminado ni de otros.
        $html = $this->contenidoPrincipal($this->actingAs($this->operador)->get(route('trabajo-hoy'))->assertOk());
        foreach (['Revisión de hoy', 'Revisión atrasada', 'Revisión próxima', $m->codigo, 'Responsable: Pedro Operador', 'Estado: Pendiente'] as $texto) {
            $this->assertStringContainsString($texto, $html);
        }
        foreach (['Revisión lejana', 'Tarea de Rosa', 'Inspección retirada del plan', 'Tareas que supervisas'] as $texto) {
            $this->assertStringNotContainsString($texto, $html);
        }

        // Supervisor: sus tareas supervisadas aparte, con responsable y marca de atraso.
        $html = $this->contenidoPrincipal($this->actingAs($this->supervisor)->get(route('trabajo-hoy'))->assertOk());
        $this->assertStringContainsString('Tareas que supervisas', $html);
        $this->assertStringContainsString('Tarea de Rosa', $html);
        $this->assertStringContainsString('Responsable: Rosa Operadora', $html);
        $this->assertStringContainsString('atrasada', $html);
        $this->assertStringNotContainsString('Inspección retirada del plan', $html);
        $this->assertStringNotContainsString('Revisión lejana', $html);

        // Otro supervisor sin mantenimientos: mensaje claro, sin tareas ajenas.
        $otro = User::factory()->rol('supervisor')->create();
        $html = $this->contenidoPrincipal($this->actingAs($otro)->get(route('trabajo-hoy'))->assertOk());
        $this->assertStringContainsString('No tienes tareas ni mantenimientos asignados', $html);
        $this->assertStringNotContainsString($deRosa->descripcion, $html);
        // Paso 2 (pedido del usuario): el Administrador no ejecuta tareas; consulta, sin acciones, el trabajo de su
        // alcance (el mismo que ve en Tareas → «Todas en mi alcance»), en lugar de una página siempre vacía.
        $html = $this->contenidoPrincipal($this->actingAs($this->admin)->get(route('trabajo-hoy'))->assertOk());
        $this->assertStringContainsString('data-trabajo-alcance', $html);
        $this->assertStringContainsString($deRosa->descripcion, $html);
        $this->assertStringNotContainsString('data-abrir-modal', $html);
        $this->assertStringNotContainsString('<form', $html);

        // Al ingresar se llega al Panel de control (el despacho F1.4 ya no se presenta como «trabajo de hoy»).
        auth()->logout();
        $this->post(route('login.store'), ['email' => $this->operador->email, 'password' => 'password'])->assertRedirect(route('dashboard'));
    }

    /** Fase 1 (J): el panel muestra lo esencial con el alcance de cada listado; los indicadores anteriores siguen aparte. */
    public function test_j_panel_de_control_esencial_con_atrasos_e_incidencias_del_alcance(): void
    {
        $m = $this->mantenimiento();
        $this->tarea($m, 'Revisión atrasada del tablero', '2026-02-25');
        $borrada = $this->tarea($m, 'Tarea atrasada retirada', '2026-02-26');
        $this->actingAs($this->supervisor)->delete(route('tareas-trabajo.destroy', $borrada), ['motivo' => 'Ya no aplica al plan', 'confirmacion' => '1'])->assertSessionHasNoErrors();
        $otraArea = Area::factory()->create(['nombre' => 'Área B']);
        $ajeno = $this->proceso(['codigo' => 'AJENO', 'area_id' => $otraArea->id]);
        $infraAjena = (new InfraestructuraCritica)->forceFill(['codigo' => 'INF-AJ', 'nombre' => 'Otra planta', 'area_id' => $otraArea->id,
            'criticidad' => 'alta', 'estado' => 'operativa', 'creado_por_id' => $this->admin->id]);
        $infraAjena->save();
        $ticket = fn (int $infraestructura, string $titulo, User $autor) => tap((new Ticket)->forceFill(['codigo' => 'TCK-'.strtoupper((string) Str::ulid()),
            'token_envio' => (string) Str::uuid(), 'tipo' => 'falla', 'titulo' => $titulo, 'descripcion' => 'Descripción de la falla reportada.',
            'infraestructura_id' => $infraestructura, 'creado_por_id' => $autor->id, 'estado' => EstadoTicket::Registrado, 'version' => 1]))->save();
        $ticket((int) $this->activo->infraestructura_id, 'Breaker disparado en planta', $this->operador);
        $ticket($infraAjena->id, 'Falla de otra área', $this->admin);
        $this->travelTo(CarbonImmutable::create(2026, 3, 5, 9, 0, 0, Zona::ZONA));

        $html = $this->contenidoPrincipal($this->actingAs($this->supervisor)->get(route('dashboard'))->assertOk());
        foreach (['data-contador="infraestructuras"', 'data-contador="activos"', 'data-contador="mant_atrasados"', 'data-contador="tareas_atrasadas"',
            'Atrasos', $m->codigo, 'Revisión atrasada del tablero', 'Incidencias por atender', 'Breaker disparado en planta'] as $texto) {
            $this->assertStringContainsString($texto, $html);
        }
        // Sin tareas eliminadas ni incidencias de otra área, y sin los bloques heredados del panel anterior.
        foreach (['Tarea atrasada retirada', 'Falla de otra área', 'Total accesible', 'Recursos y reservas', 'Situación financiera', 'Órdenes abiertas por fecha límite'] as $texto) {
            $this->assertStringNotContainsString($texto, $html);
        }

        // Operador: sus atrasos, sin datos ajenos; Administrador y Auditor (versión reducida: consulta todo) sin error.
        $this->actingAs($this->operador)->get(route('dashboard'))->assertOk()->assertSee('Revisión atrasada del tablero')->assertDontSee('Falla de otra área');
        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->assertSee('Panel de control');
        $this->actingAs(User::factory()->rol('auditor')->create())->get(route('dashboard'))->assertOk()->assertSee('Revisión atrasada del tablero');
        auth()->logout();
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }
}
