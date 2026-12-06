<?php

namespace Tests\Feature\Mantenimiento;

use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\RevisionMantenimiento;
use App\Models\TareaTrabajo;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Versión reducida, etapa 3: ciclo Planificado → Aprobado → En ejecución → En revisión → Cerrado, revisión de calidad
 * con lista de verificación, reapertura de tareas y siguiente ocurrencia del preventivo.
 */
class CicloMantenimientoTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private const LISTA = ['tareas', 'evidencias', 'materiales', 'equipo'];

    private User $supervisor;

    private User $operador;

    private User $ajeno;

    private User $operador2;

    private User $operadorAjeno;

    private User $auditor;

    private Activo $activo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Operacion::ZONA));
        $admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $otra = Area::factory()->create();
        $elec = $this->proceso(['codigo' => 'ELEC', 'area_id' => $area->id]);
        $hidro = $this->proceso(['codigo' => 'HIDRO', 'area_id' => $otra->id]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $area->supervisores()->attach($this->supervisor->id);
        $this->operador = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        $this->ajeno = User::factory()->rol('supervisor')->create(['area_id' => $otra->id]);
        $otra->supervisores()->attach($this->ajeno->id);
        $this->auditor = User::factory()->rol('auditor')->create();
        $this->operador2 = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        $this->operadorAjeno = User::factory()->rol('operador')->create(['area_id' => $otra->id]);
        $elec->usuarios()->attach($this->operador2, ['activo' => true]);
        $hidro->usuarios()->attach($this->operadorAjeno, ['activo' => true]);
        $elec->usuarios()->attach($this->supervisor, ['activo' => true]);
        $elec->usuarios()->attach($this->operador, ['activo' => true]);
        $hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
        $infra = new InfraestructuraCritica;
        $infra->forceFill(['codigo' => 'DC-1', 'nombre' => 'Centro de datos', 'area_id' => $area->id, 'criticidad' => 'alta', 'estado' => 'operativa',
            'creado_por_id' => $admin->id])->save();
        $this->activo = $this->activo($elec, $this->tipo([$elec]), ['codigo' => 'UPS-1', 'infraestructura_id' => $infra->id]);
    }

    private function preventivo(string $periodicidad = 'mensual', ?string $fin = null): Mantenimiento
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $this->activo->id, 'tipo' => 'preventivo',
            'nombre' => 'Revisión del UPS', 'periodicidad' => $periodicidad, 'fecha_programada' => '2026-03-10', 'fecha_fin_programacion' => $fin,
            'responsable_id' => $this->operador->id])->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
    }

    private function tarea(Mantenimiento $m, string $descripcion, string $fecha): TareaTrabajo
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.tareas.store', $m), ['descripcion' => $descripcion,
            'responsable_id' => $this->operador->id, 'fecha_prevista' => $fecha])->assertSessionHasNoErrors();

        return TareaTrabajo::query()->latest('id')->firstOrFail();
    }

    private function estado(User $actor, Mantenimiento $m, string $estado, array $extra = [])
    {
        return $this->actingAs($actor)->patch(route('mantenimientos.estado', $m), ['estado' => $estado] + $extra);
    }

    private function avanzar(TareaTrabajo $t, string $estado)
    {
        return $this->actingAs($this->operador)->patch(route('tareas-trabajo.avance', $t), ['estado' => $estado, 'comentario' => 'Avance']);
    }

    public function test_ciclo_completo_del_preventivo_con_revision_no_conforme_y_siguiente_ocurrencia(): void
    {
        $m = $this->preventivo();
        $t1 = $this->tarea($m, 'Medir baterías', '2026-03-10');
        $t2 = $this->tarea($m, 'Limpiar filtros', '2026-03-11');
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()->assertSee('Planificado');

        // Planificado: sin avance; solo el Supervisor aprueba.
        $this->avanzar($t1, 'en_progreso')->assertSessionHasErrorsIn('avance'.$t1->id, 'estado');
        $this->estado($this->operador, $m, 'aprobado')->assertSessionHasErrors('estado');
        $this->estado($this->ajeno, $m, 'aprobado')->assertForbidden();
        $this->estado($this->supervisor, $m, 'en_ejecucion')->assertSessionHasErrors('estado');
        $this->estado($this->supervisor, $m, 'aprobado')->assertSessionHasNoErrors();
        $m->refresh();
        $this->assertSame(['aprobado', $this->supervisor->id], [$m->estado->value, $m->aprobado_por_id]);

        // El primer avance de una tarea lo pone en ejecución.
        $this->avanzar($t1, 'completada')->assertSessionHasNoErrors();
        $this->assertSame('en_ejecucion', $m->fresh()->estado->value);
        $this->assertNotNull($m->fresh()->iniciado_at);
        $this->estado($this->operador, $m, 'en_revision')->assertSessionHasErrors('estado');
        $this->avanzar($t2, 'completada')->assertSessionHasNoErrors();
        $this->estado($this->operador, $m, 'finalizado', ['comentario' => 'Listo'])->assertSessionHasErrors('estado');
        $this->estado($this->operador, $m, 'en_revision')->assertSessionHasNoErrors();
        $this->assertSame('en_revision', $m->fresh()->estado->value);

        // En revisión: el operador no registra avance ni revisa; el Supervisor ajeno tampoco.
        $this->avanzar($t1, 'en_progreso')->assertSessionHasErrorsIn('avance'.$t1->id, 'estado');
        $this->actingAs($this->operador)->post(route('mantenimientos.revision', $m), ['resultado' => 'conforme', 'lista' => self::LISTA])->assertForbidden();
        $this->actingAs($this->ajeno)->post(route('mantenimientos.revision', $m), ['resultado' => 'conforme', 'lista' => self::LISTA])->assertForbidden();
        $this->actingAs($this->auditor)->post(route('mantenimientos.revision', $m), ['resultado' => 'conforme', 'lista' => self::LISTA])->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()->assertSee('data-formulario-revision', false);

        // No conforme: exige observaciones y una tarea; reabre la elegida y vuelve a ejecución.
        $this->actingAs($this->supervisor)->post(route('mantenimientos.revision', $m), ['resultado' => 'no_conforme', 'reabrir' => [$t2->id]])
            ->assertSessionHasErrors('observaciones');
        $this->actingAs($this->supervisor)->post(route('mantenimientos.revision', $m), ['resultado' => 'no_conforme', 'observaciones' => 'Filtros sucios'])
            ->assertSessionHasErrors('reabrir');
        $this->actingAs($this->supervisor)->post(route('mantenimientos.revision', $m), ['resultado' => 'no_conforme', 'lista' => ['tareas'],
            'observaciones' => 'Filtros sin limpiar del todo', 'reabrir' => [$t2->id]])->assertSessionHasNoErrors();
        $this->assertSame(['en_ejecucion', 'completada', 'reabierta'], [$m->fresh()->estado->value, $t1->fresh()->estado->value, $t2->fresh()->estado->value]);
        $this->assertNull($t2->fresh()->completada_at);
        $this->assertNotNull($t2->fresh()->reabierta_at);
        $this->assertSame(1, RevisionMantenimiento::query()->where('conforme', false)->count());

        // La reapertura no se elige a mano; la tarea reabierta se completa de nuevo.
        $this->avanzar($t1, 'reabierta')->assertSessionHasErrors();
        $this->avanzar($t2, 'completada')->assertSessionHasNoErrors();
        $this->estado($this->operador, $m, 'en_revision')->assertSessionHasNoErrors();

        // Conforme exige toda la lista; cierra y programa la siguiente ocurrencia con sus tareas desplazadas.
        $this->actingAs($this->supervisor)->post(route('mantenimientos.revision', $m), ['resultado' => 'conforme', 'lista' => ['tareas', 'equipo']])
            ->assertSessionHasErrors('lista');
        $this->actingAs($this->supervisor)->post(route('mantenimientos.revision', $m), ['resultado' => 'conforme', 'lista' => self::LISTA])
            ->assertSessionHasNoErrors();
        $m->refresh();
        $this->assertSame('finalizado', $m->estado->value);
        $this->assertSame('Cerrado', $m->estado->etiqueta());
        $this->assertNotNull($m->finalizado_at);
        $siguiente = $m->siguiente;
        $this->assertNotNull($siguiente);
        $this->assertSame(['programado', '2026-04-10', $m->id], [$siguiente->estado->value, $siguiente->fecha_programada->toDateString(), $siguiente->mantenimiento_origen_id]);
        $this->assertSame([['Medir baterías', '2026-04-10', 'pendiente'], ['Limpiar filtros', '2026-04-11', 'pendiente']],
            $siguiente->tareas()->orderBy('id')->get()->map(fn ($t) => [$t->descripcion, $t->fecha_prevista->toDateString(), $t->estado->value])->all());
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()
            ->assertSee('data-siguiente-ocurrencia', false)->assertSee($siguiente->codigo)->assertSee('Conforme')->assertSee('No conforme');
        $this->actingAs($this->auditor)->get(route('mantenimientos.show', $siguiente))->assertOk()->assertSee($m->codigo);

        // Cerrado: sin más revisiones ni transiciones.
        $this->actingAs($this->supervisor)->post(route('mantenimientos.revision', $m), ['resultado' => 'conforme', 'lista' => self::LISTA])
            ->assertSessionHasErrors('revision');
        $this->estado($this->supervisor, $m, 'cancelado', ['comentario' => 'Tarde']);
        $this->assertSame('finalizado', $m->fresh()->estado->value);
        $this->assertSame(2, Mantenimiento::query()->count());
    }

    public function test_sin_siguiente_ocurrencia_para_unica_o_fuera_del_fin_de_programacion(): void
    {
        foreach ([['unica', null], ['trimestral', '2026-05-31']] as [$periodicidad, $fin]) {
            $m = $this->preventivo($periodicidad, $fin);
            $this->estado($this->supervisor, $m, 'aprobado')->assertSessionHasNoErrors();
            $this->estado($this->operador, $m, 'en_ejecucion')->assertSessionHasNoErrors();
            $this->estado($this->operador, $m, 'en_revision')->assertSessionHasNoErrors();
            $this->actingAs($this->supervisor)->post(route('mantenimientos.revision', $m), ['resultado' => 'conforme', 'lista' => self::LISTA])->assertSessionHasNoErrors();
            $this->assertNull($m->fresh()->siguiente);
        }
    }

    public function test_cancelar_exige_supervisor_y_motivo(): void
    {
        $m = $this->preventivo();
        $this->estado($this->supervisor, $m, 'aprobado')->assertSessionHasNoErrors();
        $this->estado($this->operador, $m, 'cancelado', ['comentario' => 'No hace falta'])->assertSessionHasErrors('estado');
        $this->estado($this->supervisor, $m, 'cancelado')->assertSessionHasErrors('comentario');
        $this->estado($this->supervisor, $m, 'cancelado', ['comentario' => 'Equipo dado de baja'])->assertSessionHasNoErrors();
        $this->assertSame('cancelado', $m->fresh()->estado->value);
        $this->assertNull($m->fresh()->siguiente);
    }

    public function test_tarea_con_varios_operadores(): void
    {
        $m = $this->preventivo('unica');
        $t = $this->tarea($m, 'Cambio de baterías', '2026-03-03');
        $this->estado($this->supervisor, $m, 'aprobado')->assertSessionHasNoErrors();
        // Sin asignar, el segundo operador no ve ni ejecuta.
        $this->actingAs($this->operador2)->get(route('tareas-trabajo.show', $t))->assertForbidden();
        $this->actingAs($this->operador2)->patch(route('tareas-trabajo.avance', $t), ['estado' => 'en_progreso'])->assertForbidden();

        // Solo quien gestiona asigna; un operador de otra infraestructura o proceso no es apto.
        $this->actingAs($this->operador)->put(route('tareas-trabajo.operadores', $t), ['operadores' => [$this->operador2->id]])->assertForbidden();
        $this->actingAs($this->supervisor)->put(route('tareas-trabajo.operadores', $t), ['operadores' => [$this->operadorAjeno->id]])
            ->assertSessionHasErrorsIn('operadores'.$t->id, 'responsable_id');
        $this->actingAs($this->supervisor)->put(route('tareas-trabajo.operadores', $t), ['operadores' => [$this->operador2->id, $this->operador->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame([$this->operador2->id], $t->fresh()->operadores->pluck('id')->all()); // el responsable no se duplica
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()->assertSee('Con '.$this->operador2->name);

        // El segundo operador ve la tarea y el mantenimiento, la avanza y envía a revisión.
        $this->actingAs($this->operador2)->get(route('tareas-trabajo.index', ['alcance' => 'mias']))->assertOk()->assertSee('Cambio de baterías');
        $this->actingAs($this->operador2)->get(route('trabajo-hoy'))->assertOk()->assertSee('Cambio de baterías');
        $this->actingAs($this->operador2)->get(route('mantenimientos.show', $m))->assertOk();
        $this->actingAs($this->operador2)->patch(route('tareas-trabajo.avance', $t), ['estado' => 'completada', 'comentario' => 'Hecho'])->assertSessionHasNoErrors();
        $this->estado($this->operador2, $m, 'en_revision')->assertSessionHasNoErrors();

        // Retirarlo revoca el acceso.
        $this->actingAs($this->supervisor)->put(route('tareas-trabajo.operadores', $t), ['operadores' => []])->assertSessionHasNoErrors();
        $this->assertSame(0, $t->fresh()->operadores()->count());
        $this->actingAs($this->operador2)->get(route('tareas-trabajo.show', $t))->assertForbidden();
    }
}
