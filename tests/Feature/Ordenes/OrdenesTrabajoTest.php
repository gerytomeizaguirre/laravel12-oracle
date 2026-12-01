<?php

namespace Tests\Feature\Ordenes;

use App\Enums\EstadoOperacion;
use App\Enums\NivelAplicacion;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use App\Models\VersionCatalogoActividad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\TestCase;

/** M5.1: `operaciones` como órdenes de trabajo con contexto proceso → subárea → activo y actividades ligadas al catálogo. */
class OrdenesTrabajoTest extends TestCase
{
    use ContextoActividades, ContextoCatalogo, RefreshDatabase;

    private Proceso $proceso;

    private Subarea $subarea;

    private Activo $equipo;

    private Activo $equipoSinSubarea;

    private Proceso $ajeno;

    private Subarea $subareaAjena;

    private Activo $equipoAjeno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararContexto(EstadoOperacion::Borrador);
        $this->proceso = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos']);
        $this->subarea = $this->subarea($this->proceso, ['codigo' => 'TAB', 'nombre' => 'Tableros']);
        $tipo = $this->tipo([$this->proceso], ['codigo' => 'GEN']);
        $this->equipo = $this->activo($this->proceso, $tipo, ['codigo' => 'GEN-001', 'subarea_id' => $this->subarea->id]);
        $this->equipoSinSubarea = $this->activo($this->proceso, $tipo, ['codigo' => 'GEN-002']);
        $this->ajeno = $this->proceso(['codigo' => 'SECRETO', 'nombre' => 'Proceso secreto']);
        $this->subareaAjena = $this->subarea($this->ajeno, ['codigo' => 'SUB-SECRETA', 'nombre' => 'Subárea secreta']);
        $this->equipoAjeno = $this->activo($this->ajeno, $this->tipo([$this->ajeno]), ['codigo' => 'ACT-SECRETO', 'nombre' => 'Equipo secreto']);
        $this->proceso->usuarios()->attach($this->laura, ['activo' => true]);
        // M5.2: en órdenes con proceso, el responsable de cada actividad debe tener asignado ese proceso.
        $this->proceso->usuarios()->attach($this->pedro, ['activo' => true]);
    }

    private function datosOrden(array $cambios = []): array
    {
        return $cambios + [
            'nombre' => 'Correctivo del generador principal', 'objetivo' => 'Restablecer el suministro eléctrico de respaldo.',
            'area_id' => $this->area->id, 'supervisor_id' => $this->laura->id, 'prioridad' => 'alta',
            'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-20', 'accion' => 'borrador',
        ];
    }

    private function crear(User $actor, array $cambios = [])
    {
        return $this->actingAs($actor)->post(route('operaciones.store'), $this->datosOrden($cambios));
    }

    private function ultima(): Operacion
    {
        return Operacion::query()->latest('id')->firstOrFail();
    }

    private function contexto(Operacion $orden): array
    {
        $orden->refresh();

        return [$orden->proceso_id, $orden->subarea_id, $orden->activo_id];
    }

    public function test_orden_con_proceso_subarea_y_activo_coherentes(): void
    {
        // B-30 (D-02 §2.4): el Administrador no crea órdenes por su rol; la supervisora sí.
        $this->crear($this->admin, ['proceso_id' => $this->proceso->id, 'subarea_id' => $this->subarea->id, 'activo_id' => $this->equipo->id])->assertForbidden();
        foreach ([$this->laura] as $actor) {
            $this->crear($actor, ['proceso_id' => $this->proceso->id, 'subarea_id' => $this->subarea->id, 'activo_id' => $this->equipo->id])
                ->assertSessionHasNoErrors()->assertRedirect();
            $orden = $this->ultima();
            $this->assertSame([$this->proceso->id, $this->subarea->id, $this->equipo->id], $this->contexto($orden));
            $this->assertTrue($orden->proceso->is($this->proceso) && $orden->subarea->is($this->subarea) && $orden->activo->is($this->equipo));
            $this->assertTrue($this->proceso->operaciones()->whereKey($orden->id)->exists() && $this->equipo->operaciones()->whereKey($orden->id)->exists());
        }
        // La auditoría registra solo los IDs del contexto, nunca nombres.
        $evento = DB::table('eventos_auditoria')->where('accion', 'operacion.creada')->latest('id')->first();
        $this->assertStringContainsString('"activo_id"', $evento->valores);
        $this->assertStringNotContainsString('Servicios eléctricos', $evento->valores.$evento->campos);

        // Un activo con subárea aporta su subárea aunque no se indique; un equipo averiado admite órdenes.
        $this->equipo->forceFill(['estado_tecnico' => 'averiado'])->save();
        $this->crear($this->laura, ['proceso_id' => $this->proceso->id, 'activo_id' => $this->equipo->id])->assertSessionHasNoErrors();
        $this->assertSame([$this->proceso->id, $this->subarea->id, $this->equipo->id], $this->contexto($this->ultima()));
    }

    public function test_orden_con_proceso_sin_subarea_ni_activo_y_orden_sin_contexto(): void
    {
        $this->crear($this->laura, ['proceso_id' => $this->proceso->id])->assertSessionHasNoErrors();
        $this->assertSame([$this->proceso->id, null, null], $this->contexto($this->ultima()));
        $this->crear($this->laura, ['proceso_id' => $this->proceso->id, 'activo_id' => $this->equipoSinSubarea->id])->assertSessionHasNoErrors();
        $this->assertSame([$this->proceso->id, null, $this->equipoSinSubarea->id], $this->contexto($this->ultima()));
        $this->crear($this->laura, ['proceso_id' => $this->proceso->id, 'subarea_id' => $this->subarea->id])->assertSessionHasNoErrors();
        $this->assertSame([$this->proceso->id, $this->subarea->id, null], $this->contexto($this->ultima()));
        // Compatibilidad: el formulario actual no envía contexto y sigue creando órdenes válidas.
        $this->crear($this->laura)->assertSessionHasNoErrors();
        $this->assertSame([null, null, null], $this->contexto($this->ultima()));
        $this->crear($this->laura, ['proceso_id' => '', 'subarea_id' => '', 'activo_id' => ''])->assertSessionHasNoErrors();
        $this->assertSame([null, null, null], $this->contexto($this->ultima()));
    }

    public function test_rechaza_relaciones_cruzadas_entre_procesos_y_elementos_no_vigentes(): void
    {
        $sinSubarea = $this->equipoSinSubarea;
        $casos = [
            'subárea de otro proceso' => [['proceso_id' => $this->proceso->id, 'subarea_id' => $this->subareaAjena->id], 'subarea_id'],
            'activo de otro proceso' => [['proceso_id' => $this->proceso->id, 'activo_id' => $this->equipoAjeno->id], 'activo_id'],
            'activo de otra subárea' => [['proceso_id' => $this->proceso->id, 'subarea_id' => $this->subarea->id, 'activo_id' => $sinSubarea->id], 'activo_id'],
            'subárea sin proceso' => [['subarea_id' => $this->subarea->id], 'proceso_id'],
            'activo sin proceso' => [['activo_id' => $this->equipo->id], 'proceso_id'],
            'proceso inexistente' => [['proceso_id' => 99999], 'proceso_id'],
            'activo inexistente' => [['proceso_id' => $this->proceso->id, 'activo_id' => 99999], 'activo_id'],
            'proceso sin asignación' => [['proceso_id' => $this->ajeno->id], 'proceso_id'],
            'proceso ajeno con su activo' => [['proceso_id' => $this->ajeno->id, 'activo_id' => $this->equipoAjeno->id], 'proceso_id'],
            'identificador no entero' => [['proceso_id' => 'ELEC'], 'proceso_id'],
        ];
        $antes = Operacion::query()->count();
        foreach ($casos as $caso => [$datos, $campo]) {
            $respuesta = $this->crear($this->laura, $datos)->assertSessionHasErrors($campo);
            // Sin revelar nombres de elementos fuera del alcance.
            $this->assertStringNotContainsString('secret', mb_strtolower(implode(' ', session('errors')->all())), $caso);
        }
        // Elementos desactivados no se asignan de nuevo.
        $this->subarea->forceFill(['activo' => false])->save();
        $this->crear($this->laura, ['proceso_id' => $this->proceso->id, 'subarea_id' => $this->subarea->id])->assertSessionHasErrors('subarea_id');
        $this->subarea->forceFill(['activo' => true])->save();
        $sinSubarea->forceFill(['activo' => false])->save();
        $this->crear($this->laura, ['proceso_id' => $this->proceso->id, 'activo_id' => $sinSubarea->id])->assertSessionHasErrors('activo_id');
        $this->proceso->forceFill(['activo' => false])->save();
        $this->crear($this->laura, ['proceso_id' => $this->proceso->id])->assertSessionHasErrors('proceso_id');
        // Asignación revocada.
        $this->proceso->forceFill(['activo' => true])->save();
        $this->proceso->usuarios()->updateExistingPivot($this->laura->id, ['activo' => false]);
        $this->crear($this->laura, ['proceso_id' => $this->proceso->id])->assertSessionHasErrors('proceso_id');
        $this->assertSame($antes, Operacion::query()->count());
    }

    public function test_editar_conserva_el_contexto_y_solo_lo_cambia_en_borrador(): void
    {
        $this->crear($this->laura, ['proceso_id' => $this->proceso->id, 'activo_id' => $this->equipo->id]);
        $orden = $this->ultima();
        $editar = fn (array $cambios = [], ?User $actor = null) => $this->actingAs($actor ?? $this->laura)
            ->put(route('operaciones.update', $orden), array_diff_key($this->datosOrden($cambios + ['nombre' => 'Correctivo actualizado']), ['accion' => true]));

        // El formulario actual no envía contexto: se conserva, incluso si el activo se desactivó después (historia).
        $this->equipo->forceFill(['activo' => false])->save();
        $editar()->assertSessionHasNoErrors();
        $this->assertSame([$this->proceso->id, $this->subarea->id, $this->equipo->id], $this->contexto($orden));
        $this->equipo->forceFill(['activo' => true])->save();

        // En borrador puede cambiarse o retirarse; un cambio cruzado se rechaza sin tocar lo guardado.
        $editar(['proceso_id' => $this->proceso->id, 'activo_id' => $this->equipoAjeno->id])->assertSessionHasErrors('activo_id');
        $this->assertSame([$this->proceso->id, $this->subarea->id, $this->equipo->id], $this->contexto($orden));
        $editar(['proceso_id' => $this->proceso->id, 'subarea_id' => '', 'activo_id' => ''])->assertSessionHasNoErrors();
        $this->assertSame([$this->proceso->id, null, null], $this->contexto($orden));
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'operacion.actualizada', 'entidad_tipo' => 'operacion', 'entidad_id' => $orden->id]);

        // Fuera de borrador, un contexto ya fijado no cambia…
        $orden->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        $editar(['proceso_id' => $this->proceso->id, 'subarea_id' => $this->subarea->id])->assertSessionHasErrors('proceso_id');
        $editar(['proceso_id' => $this->proceso->id])->assertSessionHasNoErrors(); // mismo contexto: sin cambios
        $this->assertSame([$this->proceso->id, null, null], $this->contexto($orden));

        // …pero una orden anterior sin contexto puede recibirlo mientras no esté terminada.
        $anterior = $this->operacion;
        $anterior->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->actingAs($this->laura)->put(route('operaciones.update', $anterior), [
            'nombre' => $anterior->nombre, 'objetivo' => $anterior->objetivo, 'supervisor_id' => $this->laura->id, 'prioridad' => $anterior->prioridad->value,
            'fecha_inicio' => $anterior->fecha_inicio->format('Y-m-d'), 'fecha_limite' => $anterior->fecha_limite->format('Y-m-d'),
            'proceso_id' => $this->proceso->id, 'subarea_id' => $this->subarea->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame([$this->proceso->id, $this->subarea->id, null], $this->contexto($anterior));
    }

    public function test_un_activo_con_ordenes_no_se_mueve_a_otro_proceso(): void
    {
        $this->crear($this->laura, ['proceso_id' => $this->proceso->id, 'activo_id' => $this->equipoSinSubarea->id]);
        $otro = $this->proceso(['codigo' => 'AGUA']);
        $tipo = $this->equipoSinSubarea->tipo;
        $tipo->procesos()->attach($otro->id, ['activo' => true]);
        // Código y habilitación son fijos en la edición (F1.2): no se envían.
        $datos = array_diff_key($this->datosActivo($this->proceso, $tipo, ['nombre' => 'Generador auxiliar']), ['codigo' => true, 'activo' => true]);

        $this->actingAs($this->admin)->put(route('activos.update', $this->equipoSinSubarea), ['proceso_id' => $otro->id] + $datos)
            ->assertSessionHasErrors(['proceso_id' => 'Este activo está asociado a 1 orden de trabajo en su proceso actual y no puede moverse a otro proceso.']);
        $this->assertSame($this->proceso->id, (int) $this->equipoSinSubarea->fresh()->proceso_id);
        // Dentro del mismo proceso sigue siendo editable.
        $this->put(route('activos.update', $this->equipoSinSubarea), $datos + ['ubicacion' => 'Sala 2'])->assertSessionHasNoErrors();
    }

    public function test_actividad_conserva_plantilla_y_version_aunque_el_catalogo_cambie(): void
    {
        $plantilla = $this->plantilla('INSP-VIS', ['nombre' => 'Inspección visual']);
        $this->regla($plantilla, NivelAplicacion::Subarea, $this->proceso, $this->subarea->id);
        $noAplicable = $this->plantilla('LIMP');
        $this->regla($noAplicable, NivelAplicacion::Proceso, $this->ajeno);
        $this->operacion->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->actingAs($this->laura);

        // Sin proceso en la orden, el catálogo no aplica; la actividad libre sigue funcionando.
        $this->post(route('actividades.store'), $this->datosActividad(['catalogo_actividad_id' => $plantilla->id]))->assertSessionHasErrors('catalogo_actividad_id');
        $this->post(route('actividades.store'), $this->datosActividad())->assertSessionHasNoErrors();
        $this->assertNull(Actividad::query()->latest('id')->first()->catalogo_actividad_id);

        $this->operacion->forceFill(['proceso_id' => $this->proceso->id, 'subarea_id' => $this->subarea->id, 'activo_id' => $this->equipo->id])->save();
        $v1 = $plantilla->versionActual;
        $this->post(route('actividades.store'), $this->datosActividad(['catalogo_actividad_id' => $plantilla->id, 'version_catalogo_actividad_id' => $v1->id]))
            ->assertSessionHasErrors('version_catalogo_actividad_id');
        $this->post(route('actividades.store'), $this->datosActividad(['catalogo_actividad_id' => $noAplicable->id]))->assertSessionHasErrors('catalogo_actividad_id');
        $this->post(route('actividades.store'), $this->datosActividad(['catalogo_actividad_id' => 99999]))->assertSessionHasErrors('catalogo_actividad_id');
        $this->post(route('actividades.store'), $this->datosActividad(['catalogo_actividad_id' => $plantilla->id]))->assertSessionHasNoErrors();
        $actividad = Actividad::query()->latest('id')->first();
        $this->assertSame([$plantilla->id, $v1->id], [(int) $actividad->catalogo_actividad_id, (int) $actividad->version_catalogo_actividad_id]);
        $this->assertTrue($actividad->plantillaCatalogo->is($plantilla) && $actividad->versionCatalogo->is($v1));
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'actividad.creada', 'entidad_tipo' => 'actividad', 'entidad_id' => $actividad->id]);

        // Publicar la versión 2 no altera la actividad ni la versión 1.
        $instantaneaV1 = [$v1->fresh()->toArray(), $v1->criterios()->get()->toArray()];
        $this->actingAs($this->admin)->put(route('catalogo.update', $plantilla), $this->datosEdicion($plantilla, ['nombre' => 'Inspección visual ampliada']))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, $plantilla->versionActual()->value('numero'));
        $this->assertSame($v1->id, (int) $actividad->fresh()->version_catalogo_actividad_id);
        $this->assertEquals($instantaneaV1, [$v1->fresh()->toArray(), $v1->criterios()->get()->toArray()]);
        $this->assertSame('Inspección visual', $actividad->fresh()->versionCatalogo->nombre);

        // Las versiones y sus criterios no se modifican ni se borran por Eloquent; la base impide borrarlas.
        foreach ([fn () => $v1->forceFill(['nombre' => 'Alterado'])->save(), fn () => $v1->delete(),
            fn () => $actividad->fresh()->forceFill(['version_catalogo_actividad_id' => $plantilla->versionActual()->value('id')])->save(),
            fn () => $actividad->fresh()->forceFill(['catalogo_actividad_id' => null, 'version_catalogo_actividad_id' => null])->save(),
            fn () => $v1->criterios()->first()->forceFill(['descripcion' => 'Alterado'])->save(), fn () => $v1->criterios()->first()->delete()] as $accion) {
            try {
                $accion();
                $this->fail('La versión del catálogo debía ser inmutable');
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('Inspección visual', VersionCatalogoActividad::query()->find($v1->id)->nombre);

        // Una nueva actividad toma la versión vigente (2); la plantilla no se cambia al editar la actividad.
        $this->actingAs($this->laura)->post(route('actividades.store'), $this->datosActividad(['catalogo_actividad_id' => $plantilla->id]));
        $this->assertSame(2, Actividad::query()->latest('id')->first()->versionCatalogo->numero);
        $this->put(route('actividades.update', $actividad), array_diff_key($this->datosActividad(['catalogo_actividad_id' => $noAplicable->id]), ['operacion_id' => true]))
            ->assertSessionHasErrors('catalogo_actividad_id');
        $this->assertSame($plantilla->id, (int) $actividad->fresh()->catalogo_actividad_id);

        // Plantilla inactiva: no se ofrece para actividades nuevas.
        $plantilla->forceFill(['activo' => false])->save();
        $this->post(route('actividades.store'), $this->datosActividad(['catalogo_actividad_id' => $plantilla->id]))->assertSessionHasErrors('catalogo_actividad_id');
        // Con actividades del catálogo, la orden ya no cambia de contexto (aun en borrador).
        $this->operacion->forceFill(['estado' => EstadoOperacion::Borrador])->save();
        $this->put(route('operaciones.update', $this->operacion), [
            'nombre' => $this->operacion->nombre, 'objetivo' => $this->operacion->objetivo, 'supervisor_id' => $this->laura->id, 'prioridad' => 'alta',
            'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31', 'proceso_id' => $this->proceso->id,
        ])->assertSessionHasErrors('proceso_id');
    }

    public function test_el_contexto_no_amplia_la_visibilidad_de_las_ordenes(): void
    {
        $this->crear($this->laura, ['proceso_id' => $this->proceso->id]);
        $orden = $this->ultima();
        // Asignado al proceso, pero de otra área: el proceso nunca amplía el alcance por área (M5.2 lo restringe).
        $this->proceso->usuarios()->attach($this->otroSupervisor, ['activo' => true]);
        $this->actingAs($this->otroSupervisor)->get(route('operaciones.show', $orden))->assertForbidden();
        $this->actingAs($this->otroSupervisor)->get(route('operaciones.index'))->assertDontSee($orden->codigo);
        // Auditor (B-01, D-02): solo con asignación explícita al proceso de la orden.
        $this->actingAs($this->auditor)->get(route('operaciones.show', $orden))->assertForbidden();
        $this->proceso->usuarios()->attach($this->auditor, ['activo' => true]);
        $this->actingAs($this->auditor)->get(route('operaciones.show', $orden))->assertOk();
    }
}
