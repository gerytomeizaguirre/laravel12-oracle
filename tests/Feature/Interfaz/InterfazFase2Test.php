<?php

namespace Tests\Feature\Interfaz;

use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Notifications\AvisoInterno;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/** Fase 2: panel de control (gráficos por alcance y agenda personal), campana y accesos de la nueva interfaz. */
class InterfazFase2Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisorA;

    private User $supervisorB;

    private User $operador;

    private User $operador2;

    private Activo $activoA;

    private Activo $activoB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2026, 3, 4, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        [$this->supervisorA, $this->operador, $this->operador2, $this->activoA] = $this->area('A', 'alta');
        [$this->supervisorB, , , $this->activoB] = $this->area('B', 'baja');
    }

    /** @return array{0: User, 1: User, 2: User, 3: Activo} */
    private function area(string $sufijo, string $criticidad): array
    {
        $area = Area::factory()->create(['nombre' => 'Área '.$sufijo]);
        $proceso = $this->proceso(['codigo' => 'PRC-'.$sufijo, 'area_id' => $area->id]);
        $tipo = $this->tipo([$proceso]);
        $sup = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $area->supervisores()->attach($sup->id);
        $op = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        $op2 = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        foreach ([$sup, $op, $op2] as $u) {
            $proceso->usuarios()->attach($u, ['activo' => true]);
        }
        $infra = new InfraestructuraCritica;
        $infra->forceFill(['codigo' => 'INF-'.$sufijo, 'nombre' => 'Planta '.$sufijo, 'area_id' => $area->id, 'criticidad' => $criticidad,
            'estado' => 'operativa', 'creado_por_id' => $this->admin->id])->save();

        return [$sup, $op, $op2, $this->activo($proceso, $tipo, ['codigo' => 'ACT-'.$sufijo, 'infraestructura_id' => $infra->id])];
    }

    private function mantenimiento(User $supervisor, Activo $activo, string $tipo, User $responsable): Mantenimiento
    {
        $this->actingAs($supervisor)->post(route('mantenimientos.store'), ['activo_id' => $activo->id, 'tipo' => $tipo,
            'nombre' => 'Trabajo '.$tipo, 'periodicidad' => 'unica', 'fecha_programada' => '2026-03-04', 'responsable_id' => $responsable->id])
            ->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
    }

    private function tarea(User $supervisor, Mantenimiento $m, string $fecha, User $responsable): TareaTrabajo
    {
        $this->actingAs($supervisor)->post(route('mantenimientos.tareas.store', $m), ['descripcion' => 'Tarea del '.$fecha,
            'responsable_id' => $responsable->id, 'fecha_prevista' => $fecha])->assertSessionHasNoErrors();

        return TareaTrabajo::query()->latest('id')->firstOrFail();
    }

    /** Extrae el valor de una barra de un gráfico del panel. */
    private function barra(string $html, string $grafico, string $clave): ?int
    {
        if (! preg_match('/data-grafico="'.$grafico.'".*?<\/figure>/s', $html, $fig)) {
            return null;
        }
        if (! preg_match('/data-barra="'.$clave.'".*?tabular-nums text-slate-900">([0-9.]+)</s', $fig[0], $m)) {
            return 0;
        }

        return (int) str_replace('.', '', $m[1]);
    }

    public function test_graficos_del_panel_usan_el_alcance_de_cada_rol(): void
    {
        $mA = $this->mantenimiento($this->supervisorA, $this->activoA, 'preventivo', $this->operador);
        $this->mantenimiento($this->supervisorA, $this->activoA, 'correctivo', $this->operador2);
        $mB = $this->mantenimiento($this->supervisorB, $this->activoB, 'preventivo', $this->supervisorB);
        $this->mantenimiento($this->supervisorB, $this->activoB, 'predictivo', $this->supervisorB);
        $this->mantenimiento($this->supervisorB, $this->activoB, 'predictivo', $this->supervisorB);
        $this->tarea($this->supervisorA, $mA, '2026-03-02', $this->operador);   // atrasada propia
        $this->tarea($this->supervisorA, $mA, '2026-03-04', $this->operador);   // hoy propia
        $this->tarea($this->supervisorA, $mA, '2026-03-06', $this->operador2);  // ajena al operador
        $this->tarea($this->supervisorB, $mB, '2026-03-01', $this->supervisorB);

        // Supervisor A: solo su área (2 programados, 1 preventivo y 1 correctivo, ningún predictivo de B).
        $html = $this->actingAs($this->supervisorA)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertSame(2, $this->barra($html, 'estados', 'programado'));
        $this->assertSame(1, $this->barra($html, 'tipos', 'preventivo'));
        $this->assertSame(0, $this->barra($html, 'tipos', 'predictivo'));
        $this->assertSame(1, $this->barra($html, 'tareas', 'atrasadas'));
        $this->assertSame(1, $this->barra($html, 'criticidad', 'alta'));
        $this->assertSame(0, $this->barra($html, 'criticidad', 'baja'));
        $this->assertStringContainsString('data-agenda-personal', $html);

        // Supervisor B no ve cifras de A.
        $html = $this->actingAs($this->supervisorB)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertSame(3, $this->barra($html, 'estados', 'programado'));
        $this->assertSame(2, $this->barra($html, 'tipos', 'predictivo'));
        $this->assertSame(0, $this->barra($html, 'tipos', 'correctivo'));
        $this->assertSame(0, $this->barra($html, 'criticidad', 'alta'));

        // Operador: sus propias tareas (1 atrasada, 1 a tiempo; la de su compañera no cuenta) y su agenda.
        $html = $this->actingAs($this->operador)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertSame(1, $this->barra($html, 'tareas', 'atrasadas'));
        $this->assertSame(1, $this->barra($html, 'tareas', 'al_dia'));
        $this->assertStringContainsString('Tus tareas', $html);
        $this->assertMatchesRegularExpression('/data-agenda-personal.*?<strong class="text-slate-900">1<\/strong> tarea para hoy/s', $html);

        // Administrador: todo su alcance, sin agenda personal (no ejecuta tareas).
        $html = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertSame(5, $this->barra($html, 'estados', 'programado'));
        $this->assertStringNotContainsString('data-agenda-personal', $html);

        // Auditor (versión reducida): consulta todas las infraestructuras, como el Administrador.
        $html = $this->actingAs(User::factory()->rol('auditor')->create())->get(route('dashboard'))->assertOk()->getContent();
        $this->assertSame(5, $this->barra($html, 'estados', 'programado'));
    }

    public function test_campana_muestra_solo_avisos_propios_con_marcar_como_leida(): void
    {
        $this->operador->notify(new AvisoInterno('ticket.asignado', 'fase2-propio', 'Ticket asignado', 'Aviso propio del operador', 'ticket', 999));
        $this->operador2->notify(new AvisoInterno('ticket.asignado', 'fase2-ajeno', 'Ticket asignado', 'Aviso de otra persona', 'ticket', 998));
        $aviso = $this->operador->notifications()->firstOrFail();

        $html = $this->actingAs($this->operador)->get(route('trabajo-hoy'))->assertOk()->getContent();
        $this->assertStringContainsString('Aviso propio del operador', $html);
        $this->assertStringNotContainsString('Aviso de otra persona', $html);
        $this->assertStringContainsString('Notificaciones: 1 sin leer', $html);
        $this->assertStringContainsString(route('notificaciones.leer', $aviso->id), $html);
        $this->assertStringContainsString('Ver todas', $html);

        $this->actingAs($this->operador)->from(route('trabajo-hoy'))->patch(route('notificaciones.leer', $aviso->id))->assertRedirect(route('trabajo-hoy'));
        $html = $this->actingAs($this->operador)->get(route('trabajo-hoy'))->getContent();
        $this->assertStringContainsString('Notificaciones: ninguna sin leer', $html);
        $this->assertStringNotContainsString(route('notificaciones.leer', $aviso->id), $html);
        // Un aviso ajeno no se puede marcar por conocer su identificador.
        $ajeno = $this->operador2->notifications()->firstOrFail();
        $this->actingAs($this->operador)->patch(route('notificaciones.leer', $ajeno->id))->assertNotFound();
        $this->assertNull($ajeno->fresh()->read_at);
    }

    public function test_menu_con_iconos_conserva_opciones_por_rol_y_ubicacion(): void
    {
        $html = $this->actingAs($this->operador)->get(route('tareas-trabajo.index'))->assertOk()->getContent();
        preg_match('/<nav aria-label="Navegación principal".*?<\/nav>/s', $html, $nav);
        $this->assertStringNotContainsString('Usuarios', $nav[0]);
        $this->assertStringNotContainsString('Presupuestos', $nav[0]);
        $this->assertMatchesRegularExpression('/aria-current="page"\s+class="menu-enlace"><svg[^>]*aria-hidden="true"/', $nav[0]);
        $this->assertStringContainsString('data-menu-abrir aria-controls="menu-lateral"', $html);
        // Ubicación contextual: grupo y apartado.
        $this->assertMatchesRegularExpression('/<nav aria-label="Ubicación".*?Organización.*?Tareas/s', $html);
    }

    public function test_agenda_personal_ordena_atrasadas_hoy_y_proximas_sin_datos_ajenos(): void
    {
        $m = $this->mantenimiento($this->supervisorA, $this->activoA, 'preventivo', $this->operador);
        $this->tarea($this->supervisorA, $m, '2026-03-02', $this->operador);
        $this->tarea($this->supervisorA, $m, '2026-03-04', $this->operador);
        $this->tarea($this->supervisorA, $m, '2026-03-07', $this->operador);
        $this->tarea($this->supervisorA, $m, '2026-03-04', $this->operador2);

        $html = $this->actingAs($this->operador)->get(route('trabajo-hoy'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="seccion-atrasadas".*Tarea del 2026-03-02.*id="seccion-hoy".*Tarea del 2026-03-04.*id="seccion-proximas".*Tarea del 2026-03-07/s', $html);
        $this->assertSame(1, substr_count($html, 'Tarea del 2026-03-04'));
        $this->assertStringContainsString('data-tarea-momento="atrasada"', $html);
        $this->assertStringContainsString('Registrar avance', $html);
    }

    public function test_ficha_de_mantenimiento_muestra_la_situacion_sin_cambiar_el_cierre(): void
    {
        $m = $this->mantenimiento($this->supervisorA, $this->activoA, 'preventivo', $this->operador);
        $t = $this->tarea($this->supervisorA, $m, '2026-03-04', $this->operador);
        $this->actingAs($this->supervisorA)->get(route('mantenimientos.show', $m))->assertOk()
            ->assertSee('data-situacion-mantenimiento="programado"', false)->assertSee('aria-current="step"', false);

        $this->actingAs($this->supervisorA)->patch(route('mantenimientos.estado', $m), ['estado' => 'aprobado'])->assertSessionHasNoErrors();
        $this->actingAs($this->operador)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->actingAs($this->operador)->patch(route('tareas-trabajo.avance', $t), ['estado' => 'completada', 'comentario' => 'Hecho'])->assertSessionHasNoErrors();
        // Tareas completas: se informa, pero el mantenimiento sigue en ejecución hasta que se envía a revisión.
        $this->actingAs($this->supervisorA)->get(route('mantenimientos.show', $m))->assertOk()
            ->assertSee('data-situacion-mantenimiento="en_ejecucion-tareas-completas"', false)
            ->assertSee('Envía el mantenimiento a revisión');
        $this->assertSame('en_ejecucion', $m->fresh()->estado->value);
    }

    public function test_desactivar_area_desde_modal_conserva_validacion_y_reabre_con_error(): void
    {
        $area = Area::factory()->create(['nombre' => 'Área sin integrantes']);
        $html = $this->actingAs($this->admin)->get(route('areas.show', $area))->assertOk()->getContent();
        $this->assertStringContainsString('data-abrir-modal="modal-desactivar-area-'.$area->id.'"', $html);
        $this->assertStringNotContainsString('data-abrir-al-cargar', $html);

        $this->actingAs($this->admin)->from(route('areas.show', $area))
            ->patch(route('areas.desactivar', $area), ['motivo' => 'corto', 'area_estado' => $area->id])->assertSessionHasErrors('motivo');
        $this->assertTrue($area->fresh()->activo);
        $this->actingAs($this->admin)->withSession(['_old_input' => ['motivo' => 'corto', 'area_estado' => (string) $area->id],
            'errors' => (new ViewErrorBag)->put('default', new MessageBag(['motivo' => 'Motivo demasiado corto.']))])
            ->get(route('areas.show', $area))->assertOk()->assertSee('data-abrir-al-cargar', false)->assertSee('Motivo demasiado corto.');
        // Un Supervisor no ve la acción en su propia área.
        $propia = $this->activoA->proceso->area;
        $this->actingAs($this->supervisorA)->get(route('areas.show', $propia))->assertOk()->assertDontSee('modal-desactivar-area-'.$propia->id);
    }
}
