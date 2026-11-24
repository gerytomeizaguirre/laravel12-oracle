<?php

namespace Tests\Feature\Actividades;

use App\Enums\EstadoActividad;
use App\Enums\EstadoTarea;
use App\Models\Actividad;
use App\Models\Evidencia;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Recorrido de la lista de validación manual de M4, en el mismo orden. Cada prueba repite los
 * pasos anteriores por HTTP, como lo haría una persona en el navegador.
 */
class RecorridoValidacionM4Test extends TestCase
{
    use ContextoActividades, RefreshDatabase;

    private Actividad $act;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Evidencia::DISCO);
        $this->prepararContexto(); // Operación en ejecución del 01/12 al 31/12/2026.
    }

    private function datosEdicion(array $cambios = []): array
    {
        return $cambios + [
            'nombre' => $this->act->nombre, 'descripcion' => $this->act->descripcion, 'responsable_id' => $this->pedro->id,
            'prioridad' => $this->act->prioridad->value,
            'fecha_inicio' => $this->act->fecha_inicio->format('Y-m-d'), 'fecha_limite' => $this->act->fecha_limite->format('Y-m-d'),
        ];
    }

    private function editar(array $cambios)
    {
        $this->act->refresh();

        return $this->actingAs($this->laura)->from(route('actividades.edit', $this->act))
            ->put(route('actividades.update', $this->act), $this->datosEdicion($cambios));
    }

    private function pdf(): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-prueba-');
        file_put_contents($ruta, "%PDF-1.4\n".str_repeat('0', 4096)."\n%%EOF");
        $this->beforeApplicationDestroyed(fn () => @unlink($ruta));

        return new UploadedFile($ruta, 'Acta de calibración.pdf', null, null, true);
    }

    // 1. Crear una actividad con varias tareas.
    private function paso1(): void
    {
        $this->actingAs($this->laura)->get(route('actividades.create', ['operacion' => $this->operacion->id]))->assertOk();
        $this->post(route('actividades.store'), $this->datosActividad([
            'nombre' => 'Calibración de sensores de presión', 'fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-15',
            'tareas' => "Bloqueo de línea\nPurga del sistema\nCalibración con bomba patrón",
        ]))->assertSessionHasNoErrors();
        $this->act = Actividad::sole();
    }

    // 2. Reprogramar en pendiente sin motivo, con las tareas dentro del período.
    private function paso2(): void
    {
        // Las tareas iniciales ocupan 05/12–15/12: se amplía el período sin dejarlas fuera.
        $this->editar(['fecha_inicio' => '2026-12-04', 'fecha_limite' => '2026-12-18'])->assertSessionHasNoErrors();
    }

    // 4. El operador responsable inicia la actividad (el 3 solo consulta).
    private function paso4(): void
    {
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $this->act), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
    }

    // 5. Reprogramar en ejecución: sin motivo se rechaza; con motivo se acepta.
    private function paso5(): void
    {
        $this->editar(['fecha_limite' => '2026-12-20'])->assertSessionHasErrors('motivo_reprogramacion');
        $this->editar(['fecha_limite' => '2026-12-20', 'motivo_reprogramacion' => 'Retraso en la entrega de la bomba patrón'])->assertSessionHasNoErrors();
    }

    // 7. Evidencia privada adjuntada por el operador.
    private function paso7(): Evidencia
    {
        $this->actingAs($this->pedro)->post(route('actividades.evidencias.store', $this->act), ['archivo' => $this->pdf()])->assertSessionHasNoErrors();

        return $this->act->evidencias()->sole();
    }

    // 8. Completar todas las tareas y la actividad.
    private function paso8(): void
    {
        $this->actingAs($this->pedro);
        foreach ($this->act->tareas()->orderBy('orden')->get() as $tarea) {
            $this->patch(route('actividades.tareas.completar', [$this->act, $tarea]))->assertSessionHasNoErrors();
        }
        $this->patch(route('actividades.estado', $this->act), ['estado' => 'completada'])->assertSessionHasNoErrors();
    }

    public function test_1_crear_actividad_con_tareas_en_operacion_en_ejecucion(): void
    {
        $this->paso1();

        $this->assertMatchesRegularExpression('/^ACT-2026-\d{5}$/', $this->act->codigo);
        $this->assertSame([EstadoActividad::Pendiente, $this->pedro->id, $this->operacion->id], [$this->act->estado, $this->act->responsable_id, $this->act->operacion_id]);
        $this->assertSame(['Bloqueo de línea', 'Purga del sistema', 'Calibración con bomba patrón'], $this->act->tareas()->orderBy('orden')->pluck('titulo')->all());
        $this->get(route('actividades.show', $this->act))->assertOk()
            ->assertSee($this->act->codigo)->assertSee('0 de 3 tareas completadas')->assertSee('Purga del sistema');
    }

    public function test_2_reprogramacion_en_pendiente_sin_motivo(): void
    {
        $this->paso1();
        $this->paso2();

        $this->act->refresh();
        $this->assertSame(['2026-12-04', '2026-12-18'], [$this->act->fecha_inicio->format('Y-m-d'), $this->act->fecha_limite->format('Y-m-d')]);
        $cambio = $this->act->reprogramaciones()->sole();
        $this->assertSame([EstadoActividad::Pendiente, null, $this->laura->id], [$cambio->estado, $cambio->motivo, $cambio->user_id]);
        // Las tareas conservan sus fechas: no se mueven solas.
        $this->assertSame([['2026-12-05', '2026-12-15']], $this->act->tareas()->toBase()->distinct()->get(['fecha_inicio', 'fecha_limite'])
            ->map(fn ($t) => [$t->fecha_inicio, $t->fecha_limite])->all());
        $this->get(route('actividades.show', $this->act))->assertSee('Reprogramaciones')->assertSee('04/12/2026 – 18/12/2026');
    }

    public function test_3_el_operador_responsable_consulta_la_actividad_y_su_operacion(): void
    {
        $this->paso1();

        $this->actingAs($this->pedro)->get(route('actividades.index'))->assertOk()->assertSee($this->act->codigo);
        $this->get(route('actividades.show', $this->act))->assertOk()->assertSee('Calibración de sensores de presión');
        $this->get(route('operaciones.show', $this->operacion))->assertOk()->assertSee($this->operacion->codigo)->assertSee($this->act->codigo);

        // Otro operador, incluso de la misma área, no la ve aunque conozca las URL.
        $companero = User::factory()->create(['area_id' => $this->area->id]);
        $this->actingAs($companero)->get(route('actividades.show', $this->act))->assertForbidden();
        $this->get(route('operaciones.show', $this->operacion))->assertForbidden();
        // El índice incluye un código de ejemplo en el buscador; se comprueba por nombre y enlace.
        $this->get(route('actividades.index'))->assertOk()->assertDontSee('Calibración de sensores de presión')
            ->assertDontSee(route('actividades.show', $this->act).'"', false);
    }

    public function test_4_el_operador_responsable_inicia_la_actividad(): void
    {
        $this->paso1();
        $this->actingAs($this->otroOperador)->patch(route('actividades.estado', $this->act), ['estado' => 'en_ejecucion'])->assertForbidden();
        $this->paso4();

        $this->assertSame(EstadoActividad::EnEjecucion, $this->act->fresh()->estado);
        $this->get(route('actividades.show', $this->act))->assertSee('Pendiente → En ejecución');
    }

    public function test_5_reprogramacion_en_ejecucion_exige_motivo(): void
    {
        $this->paso1();
        $this->paso2();
        $this->paso4();

        $this->editar(['fecha_limite' => '2026-12-20'])->assertSessionHasErrors('motivo_reprogramacion');
        $this->editar(['fecha_limite' => '2026-12-20', 'motivo_reprogramacion' => 'abc'])->assertSessionHasErrors('motivo_reprogramacion');
        $this->assertSame('2026-12-18', $this->act->fresh()->fecha_limite->format('Y-m-d'));
        $this->assertSame(1, $this->act->reprogramaciones()->count());

        $this->editar(['fecha_limite' => '2026-12-20', 'motivo_reprogramacion' => 'Retraso en la entrega de la bomba patrón'])->assertSessionHasNoErrors();
        $cambio = $this->act->reprogramaciones()->latest('id')->first();
        $this->assertSame([EstadoActividad::EnEjecucion, 'Retraso en la entrega de la bomba patrón', '2026-12-18', '2026-12-20'],
            [$cambio->estado, $cambio->motivo, $cambio->fecha_limite_anterior->format('Y-m-d'), $cambio->fecha_limite_nueva->format('Y-m-d')]);
        $this->assertStringNotContainsString('bomba patrón', DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE));
        $this->get(route('actividades.show', $this->act))->assertSee('Retraso en la entrega de la bomba patrón')->assertSee('Con la actividad en ejecución');
    }

    public function test_6_no_se_puede_excluir_una_tarea_del_nuevo_periodo(): void
    {
        $this->paso1();
        $this->paso2();
        $this->paso4();

        // Las tareas terminan el 15/12: un límite del 14/12 las dejaría fuera.
        $this->editar(['fecha_limite' => '2026-12-14', 'motivo_reprogramacion' => 'Adelanto solicitado'])->assertSessionHasErrors('fecha_limite');
        $this->assertStringContainsString('Bloqueo de línea', session('errors')->first('fecha_limite'));
        $this->editar(['fecha_inicio' => '2026-12-06', 'motivo_reprogramacion' => 'Inicio más tarde'])->assertSessionHasErrors('fecha_limite');
        // Fuera del período de la operación también se rechaza.
        $this->editar(['fecha_limite' => '2027-01-05', 'motivo_reprogramacion' => 'Ampliación excesiva'])->assertSessionHasErrors('fecha_limite');

        $this->act->refresh();
        $this->assertSame(['2026-12-04', '2026-12-18'], [$this->act->fecha_inicio->format('Y-m-d'), $this->act->fecha_limite->format('Y-m-d')]);
        $this->assertSame(1, $this->act->reprogramaciones()->count());
    }

    public function test_7_evidencias_privadas_con_descarga_autorizada(): void
    {
        $this->paso1();
        $this->paso4();
        $evidencia = $this->paso7();
        $url = route('actividades.evidencias.show', [$this->act, $evidencia]);

        Storage::disk(Evidencia::DISCO)->assertExists($evidencia->ruta);
        $this->assertStringStartsWith('evidencias/actividades/'.$this->act->id.'/', $evidencia->ruta);
        $this->get(route('actividades.show', $this->act))->assertSee('Acta de calibración.pdf')->assertDontSee($evidencia->ruta);
        // Nombre ASCII de respaldo y nombre UTF-8 (filename*) que muestran los navegadores actuales.
        $disposicion = (string) $this->get($url)->assertOk()->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment;', $disposicion);
        $this->assertStringContainsString('filename=', $disposicion);
        $this->assertStringContainsString("filename*=utf-8''".rawurlencode('Acta de calibración.pdf'), $disposicion);

        $companero = User::factory()->create(['area_id' => $this->area->id]);
        foreach ([$companero, $this->otroOperador, $this->otroSupervisor] as $sinPermiso) {
            $this->actingAs($sinPermiso)->get($url)->assertForbidden();
        }
        auth()->logout();
        $this->get($url)->assertRedirect(route('login'));
    }

    public function test_8_completar_tareas_aumenta_el_progreso_y_completa_la_actividad(): void
    {
        $this->paso1();
        $this->paso4();
        $this->actingAs($this->pedro);
        $tareas = $this->act->tareas()->orderBy('orden')->get();

        $this->patch(route('actividades.estado', $this->act), ['estado' => 'completada'])->assertSessionHasErrors('estado');
        $progreso = [];
        foreach ($tareas as $tarea) {
            $this->patch(route('actividades.tareas.completar', [$this->act, $tarea]))->assertSessionHasNoErrors();
            $progreso[] = $this->act->fresh()->avance();
        }
        $this->assertSame([33, 66, 100], $progreso);
        $this->get(route('actividades.show', $this->act))->assertSee('3 de 3 tareas completadas');

        $this->patch(route('actividades.estado', $this->act), ['estado' => 'completada'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoActividad::Completada, $this->act->fresh()->estado);
        $this->assertSame(3, $this->act->tareas()->where('estado', EstadoTarea::Completada->value)->count());
    }

    public function test_9_una_actividad_completada_no_se_reabre_ni_se_edita(): void
    {
        $this->paso1();
        $this->paso4();
        $this->paso8();

        foreach ([$this->pedro, $this->laura, $this->admin] as $actor) {
            $this->actingAs($actor);
            $this->get(route('actividades.edit', $this->act))->assertForbidden();
            $this->put(route('actividades.update', $this->act), $this->datosEdicion(['nombre' => 'Otro nombre', 'motivo_reprogramacion' => 'Motivo suficiente']))->assertForbidden();
            foreach (['en_ejecucion', 'pendiente', 'cancelada'] as $destino) {
                $r = $this->from(route('actividades.show', $this->act))->patch(route('actividades.estado', $this->act), ['estado' => $destino, 'motivo' => 'Intento de reapertura']);
                $this->assertTrue($r->isForbidden() || session('errors')?->has('estado'));
            }
        }
        $this->actingAs($this->laura)->get(route('actividades.show', $this->act))
            ->assertSee('no admite cambios')->assertDontSee('Editar actividad');
        $this->assertSame([EstadoActividad::Completada, 'Calibración de sensores de presión'], [$this->act->fresh()->estado, $this->act->fresh()->nombre]);
    }

    public function test_10_el_detalle_de_la_operacion_muestra_el_avance_calculado(): void
    {
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertSee('0 %');

        $this->paso1();
        $this->paso4();
        $tareas = $this->act->tareas()->orderBy('orden')->get();
        $this->actingAs($this->pedro)->patch(route('actividades.tareas.completar', [$this->act, $tareas[0]]));

        // Una segunda actividad sin tareas con 50 % manual: (33 + 50) / 2 = 41,5 → 41 %.
        $segunda = $this->actividad(EstadoActividad::EnEjecucion, ['avance_manual' => 50]);
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))
            ->assertSee('41 %')->assertSee('Media de 2 actividades vigentes')
            ->assertSee($this->act->codigo)->assertSee($segunda->codigo);

        // Una actividad cancelada deja de contar: queda solo la primera (33 %).
        $this->patch(route('actividades.estado', $segunda), ['estado' => 'cancelada', 'motivo' => 'Duplicada con la primera'])->assertSessionHasNoErrors();
        $this->get(route('operaciones.show', $this->operacion))->assertSee('33 %')->assertSee('Media de 1 actividad vigente');
        $this->assertSame(33, $this->operacion->fresh()->avance());
    }
}
