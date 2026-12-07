<?php

namespace Tests\Feature\Mantenimientos;

use App\Enums\EstadoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Ajustes del asesor (puntos 18 a 23): encargado Supervisor, aprobado al crearse, sin fechas pasadas, solo el operador
 * asignado registra el avance, el Operador no cancela y ve las tareas del mes.
 */
class ReglasMantenimientoAsesorTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    public function test_reglas_de_mantenimiento_y_tareas(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2027, 3, 3, 9, 0, 0, Zona::ZONA));
        $admin = User::factory()->administrador()->create();
        $supervisor = $this->crearSupervisor(['name' => 'Supervisora']);
        $otroSupervisor = $this->crearSupervisor();
        $infra = $this->crearInfraestructura($supervisor, [], $otroSupervisor);
        $operador = $this->crearOperador($infra, ['name' => 'Operador Uno']);
        $otroOperador = $this->crearOperador($infra);
        $activo = $this->crearActivo($infra);
        $datos = ['activo_id' => $activo->id, 'tipo' => 'preventivo', 'nombre' => 'Limpieza de filtros', 'periodicidad' => 'unica',
            'fecha_programada' => '2027-03-20'];

        // 21: no se programan fechas pasadas. 19: el encargado es un Supervisor de la infraestructura, nunca un operador.
        $this->actingAs($supervisor)->post(route('mantenimientos.store'), ['fecha_programada' => '2027-03-02'] + $datos)->assertSessionHasErrors('fecha_programada');
        $this->actingAs($supervisor)->post(route('mantenimientos.store'), ['responsable_id' => $operador->id] + $datos)->assertSessionHasErrors('responsable_id');
        $this->actingAs($supervisor)->post(route('mantenimientos.store'), $datos)->assertSessionHasNoErrors();
        $m = Mantenimiento::query()->sole();
        // 20: lo que programa el Supervisor queda aprobado de una vez, con él como encargado.
        $this->assertSame([EstadoMantenimiento::Aprobado, $supervisor->id], [$m->estado, (int) $m->responsable_id]);
        $this->actingAs($supervisor)->post(route('mantenimientos.store'), ['responsable_id' => $otroSupervisor->id, 'nombre' => 'Otro'] + $datos)->assertSessionHasNoErrors();

        // 18: la tarea es de un operador; un Supervisor no puede ser su responsable. Fechas pasadas, no.
        $tarea = ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $m->id, 'descripcion' => 'Cambiar filtros', 'fecha_prevista' => '2027-03-25'];
        $this->actingAs($supervisor)->post(route('tareas-trabajo.store'), ['responsable_id' => $supervisor->id] + $tarea)->assertSessionHasErrors('responsable_id');
        $this->actingAs($supervisor)->post(route('tareas-trabajo.store'), ['responsable_id' => $operador->id, 'fecha_prevista' => '2027-03-01'] + $tarea)
            ->assertSessionHasErrors('fecha_prevista');
        $this->actingAs($supervisor)->post(route('tareas-trabajo.store'), ['responsable_id' => $operador->id] + $tarea)->assertSessionHasNoErrors();
        $t = TareaTrabajo::query()->sole();

        // 23: el operador la ve ya (resto del mes) y puede adelantarla. 18: solo él registra el avance.
        $this->actingAs($operador)->get(route('trabajo-hoy'))->assertOk()->assertSee('Cambiar filtros');
        $avance = ['estado' => 'en_progreso', 'comentario' => 'Empecé antes de la fecha sugerida.'];
        foreach ([$otroOperador, $supervisor] as $ajeno) {
            $this->actingAs($ajeno)->patch(route('tareas-trabajo.avance', $t), $avance)->assertForbidden();
            $this->assertSame('pendiente', $t->fresh()->estado->value);
        }
        $this->actingAs($operador)->patch(route('tareas-trabajo.avance', $t), $avance)->assertSessionHasNoErrors();
        $this->assertSame('en_progreso', $t->fresh()->estado->value);

        // 22: el Operador no cancela; el Supervisor o el Administrador sí.
        $cancelar = ['estado' => 'cancelado', 'comentario' => 'Ya no se necesita.'];
        $this->actingAs($operador)->patch(route('mantenimientos.estado', $m), $cancelar)->assertForbidden();
        $this->assertNotSame(EstadoMantenimiento::Cancelado, $m->fresh()->estado);
        $segundo = Mantenimiento::query()->where('nombre', 'Otro')->sole();
        $this->actingAs($admin)->patch(route('mantenimientos.estado', $segundo), $cancelar)->assertSessionHasNoErrors();
        $this->assertSame(EstadoMantenimiento::Cancelado, $segundo->fresh()->estado);
        $this->actingAs($supervisor)->patch(route('mantenimientos.estado', $m), $cancelar)->assertSessionHasNoErrors();
        $this->assertSame(EstadoMantenimiento::Cancelado, $m->fresh()->estado);
    }

    /** Pedido del usuario: un preventivo quincenal creado hoy muestra su siguiente fecha del mes en «Por ejecutar». */
    public function test_por_ejecutar_anticipa_las_proximas_fechas_del_mes(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 12, 7, 9, 0, 0, Zona::ZONA));
        $supervisor = $this->crearSupervisor();
        $otro = $this->crearSupervisor();
        $infra = $this->crearInfraestructura($supervisor, [], $otro);
        $operador = $this->crearOperador($infra);
        $ajeno = $this->crearOperador($this->crearInfraestructura());
        $this->actingAs($supervisor)->post(route('mantenimientos.store'), ['activo_id' => $this->crearActivo($infra)->id, 'tipo' => 'preventivo',
            'nombre' => 'Limpieza quincenal', 'periodicidad' => 'quincenal', 'fecha_programada' => '2026-12-07'])->assertSessionHasNoErrors();
        $m = Mantenimiento::query()->sole();
        $this->actingAs($supervisor)->post(route('tareas-trabajo.store'), ['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $m->id,
            'descripcion' => 'Limpiar filtros', 'responsable_id' => $operador->id, 'fecha_prevista' => '2026-12-07'])->assertSessionHasNoErrors();

        foreach ([$operador, $supervisor, $otro] as $u) {
            $this->actingAs($u)->get(route('trabajo-hoy'))->assertOk()->assertSee('data-proximas-ocurrencias', false)->assertSee('21/12/2026')->assertDontSee('04/01/2027');
        }
        // El segundo Supervisor también ve las tareas de su equipo.
        $this->actingAs($otro)->get(route('trabajo-hoy'))->assertSee('data-tareas-supervisadas', false)->assertSee('Limpiar filtros');
        $this->actingAs($ajeno)->get(route('trabajo-hoy'))->assertOk()->assertDontSee('data-proximas-ocurrencias', false);
    }
}
