<?php

namespace Tests\Feature\Infraestructura;

use App\Enums\EstadoActividad;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Etapa 2 de docs/RELACION_PROYECTOS_ORDENES_TAREAS.md (D1, Alternativa B): una tarea de proyecto se vincula con una
 * actividad vigente de la orden central de su proyecto, opcional mientras sea planificación. Sin control de ejecución
 * por autorización (etapa 3). Las tareas de mantenimiento no se vinculan. SQLite :memory:.
 */
class VinculacionTareasActividadEtapa2Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $auditor;

    private User $ajeno;

    private Proceso $elec;

    private Activo $activo;

    private Proyecto $proyecto;

    private Actividad $actividad;

    private Actividad $otraActividad;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        config(['revision.administrador_gestiona_tareas' => false]);
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create(['nombre' => 'Área A']);
        $otra = Area::factory()->create(['nombre' => 'Área B']);
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $area->id]);
        $hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $otra->id]);
        $tipo = $this->tipo([$this->elec, $hidro]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['name' => 'Laura Supervisora', 'area_id' => $area->id]);
        $area->supervisores()->attach($this->supervisor->id);
        $this->operador = User::factory()->rol('operador')->create(['name' => 'Pedro Operador', 'area_id' => $area->id]);
        $this->auditor = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->supervisor, $this->operador, $this->auditor] as $u) {
            $this->elec->usuarios()->attach($u, ['activo' => true]);
        }
        $this->ajeno = User::factory()->rol('supervisor')->create(['name' => 'Supervisor ajeno', 'area_id' => $otra->id]);
        $otra->supervisores()->attach($this->ajeno->id);
        $hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
        $infra = new InfraestructuraCritica;
        $infra->forceFill(['codigo' => 'INF-A', 'nombre' => 'Planta A', 'area_id' => $area->id, 'criticidad' => 'alta', 'estado' => 'operativa',
            'creado_por_id' => $this->admin->id])->save();
        $this->activo = $this->activo($this->elec, $tipo, ['codigo' => 'PLT-1', 'infraestructura_id' => $infra->id]);

        $this->proyecto = $this->proyecto('Ampliación de red');
        $this->actividad = $this->actividadEn($this->proyecto, ['nombre' => 'Tendido de cableado']);
        $otro = $this->proyecto('Iluminación exterior');
        $this->otraActividad = $this->actividadEn($otro, ['nombre' => 'Montaje de luminarias']);
    }

    private function proyecto(string $nombre): Proyecto
    {
        $this->actingAs($this->supervisor)->post(route('proyectos.store'), [
            'nombre' => $nombre, 'objetivo' => 'Objetivo de '.$nombre.'.', 'alcance' => 'Tendido y pruebas.',
            'modalidad' => 'interna', 'proceso_id' => $this->elec->id, 'subarea_id' => '', 'activo_id' => '', 'supervisor_id' => $this->supervisor->id,
            'coordinador_id' => '', 'prioridad' => 'media', 'fecha_inicio' => '2026-03-10', 'fecha_limite' => '2026-05-30', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        return Proyecto::query()->latest('id')->firstOrFail();
    }

    private function actividadEn(Proyecto $proyecto, array $datos = []): Actividad
    {
        return Actividad::factory()->en($proyecto->operacion, $this->operador)
            ->create($datos + ['fecha_inicio' => '2026-03-10', 'fecha_limite' => '2026-04-30']);
    }

    private function crear(array $datos, ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->supervisor)->from(route('tareas-trabajo.create'))->post(route('tareas-trabajo.store'), $datos + [
            'pertenece_a' => 'proyecto', 'proyecto_id' => $this->proyecto->id, 'descripcion' => 'Tender cable del tablero',
            'responsable_id' => $this->operador->id, 'fecha_prevista' => '2026-03-15',
        ]);
    }

    private function editar(TareaTrabajo $tarea, array $datos, ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->supervisor)->from(route('tareas-trabajo.edit', $tarea))->put(route('tareas-trabajo.update', $tarea), $datos + [
            'descripcion' => $tarea->descripcion, 'fecha_prevista' => $tarea->fecha_prevista->format('Y-m-d'),
        ]);
    }

    private function tareaSinActividad(): TareaTrabajo
    {
        $this->crear([])->assertSessionHasNoErrors();

        return TareaTrabajo::query()->latest('id')->firstOrFail();
    }

    private function eventos(string $accion): int
    {
        return DB::table('eventos_mantenimiento')->where('accion', $accion)->count();
    }

    public function test_crea_tarea_vinculada_a_una_actividad_de_la_orden_central(): void
    {
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.create'))->assertOk()
            ->assertSee('data-tarea-actividad', false)
            ->assertSee('value="'.$this->actividad->id.'" data-proyecto="'.$this->proyecto->id.'"', false);

        $this->crear(['actividad_id' => $this->actividad->id])->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->sole();
        $this->assertSame([$this->proyecto->id, $this->actividad->id, null],
            [(int) $tarea->proyecto_id, (int) $tarea->actividad_id, $tarea->mantenimiento_id]);
        $this->assertSame((int) $this->proyecto->operacion_id, (int) $tarea->actividad->operacion_id);
        $this->assertSame([1, 1], [$this->eventos('tarea.creada'), $this->eventos('tarea.vinculada')]);

        foreach ([route('tareas-trabajo.show', $tarea), route('tareas-trabajo.index', ['alcance' => 'todas']), route('obra-proyecto.show', $this->proyecto)] as $url) {
            $this->actingAs($this->supervisor)->get($url)->assertOk()
                ->assertSee('Actividad '.$this->actividad->codigo.' · Tendido de cableado')->assertDontSee('data-requiere-vinculacion', false);
        }
        // La orden se carga con las columnas que usa ProyectoPolicy: el listado ofrece «Editar» a quien gestiona el proyecto.
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.index', ['alcance' => 'todas']))->assertSee(route('tareas-trabajo.edit', $tarea), false);
    }

    public function test_rechaza_actividades_ajenas_inexistentes_no_vigentes_o_fuera_de_periodo(): void
    {
        $cancelada = $this->actividadEn($this->proyecto, ['estado' => EstadoActividad::Cancelada]);
        $completada = $this->actividadEn($this->proyecto, ['estado' => EstadoActividad::Completada]);
        $generico = 'Selecciona una actividad vigente de la orden central de este proyecto.';

        foreach ([$this->otraActividad->id, 999999, $cancelada->id, $completada->id] as $id) {
            $this->crear(['actividad_id' => $id])->assertSessionHasErrors(['actividad_id' => $generico]);
        }
        $this->crear(['actividad_id' => $this->actividad->id, 'fecha_prevista' => '2026-05-15'])
            ->assertSessionHasErrors(['fecha_prevista' => 'La fecha prevista debe estar dentro del período de la actividad (10/03/2026 – 30/04/2026).']);
        $this->crear(['actividad_id' => 'abc'])->assertSessionHasErrors('actividad_id');
        $this->assertSame(0, TareaTrabajo::query()->count());
        $this->assertSame(0, $this->eventos('tarea.vinculada'));
    }

    public function test_tarea_historica_sin_actividad_se_conserva_y_se_vincula_cambia_o_desvincula_al_editar(): void
    {
        $tarea = $this->tareaSinActividad();
        $this->assertNull($tarea->actividad_id);
        $this->assertTrue($tarea->requiereVinculacion());
        foreach ([route('tareas-trabajo.show', $tarea), route('obra-proyecto.show', $this->proyecto)] as $url) {
            $this->actingAs($this->supervisor)->get($url)->assertOk()->assertSee('Requiere vinculación a una actividad');
        }
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.edit', $tarea))->assertOk()
            ->assertSee('name="actividad_id"', false)->assertSee($this->actividad->codigo)->assertDontSee($this->otraActividad->codigo);

        $segunda = $this->actividadEn($this->proyecto, ['nombre' => 'Pruebas de aislamiento']);
        $this->editar($tarea, ['actividad_id' => $this->actividad->id])->assertSessionHasNoErrors();
        $this->assertSame($this->actividad->id, (int) $tarea->fresh()->actividad_id);
        $this->editar($tarea, ['actividad_id' => $segunda->id])->assertSessionHasNoErrors();
        $this->assertSame($segunda->id, (int) $tarea->fresh()->actividad_id);
        // Sin la clave el vínculo se conserva; vacía, desvincula.
        $this->actingAs($this->supervisor)->put(route('tareas-trabajo.update', $tarea), ['descripcion' => 'Tender cable principal', 'fecha_prevista' => '2026-03-15'])
            ->assertSessionHasNoErrors();
        $this->assertSame($segunda->id, (int) $tarea->fresh()->actividad_id);
        $this->editar($tarea->fresh(), ['actividad_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($tarea->fresh()->actividad_id);

        $this->assertSame([2, 1, 1], [$this->eventos('tarea.vinculada'), $this->eventos('tarea.desvinculada'), $this->eventos('tarea.actualizada')]);
    }

    public function test_cambiar_la_fecha_respeta_el_periodo_de_la_actividad_vinculada(): void
    {
        $this->crear(['actividad_id' => $this->actividad->id])->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->sole();
        $this->editar($tarea, ['fecha_prevista' => '2026-05-20'])->assertSessionHasErrors('fecha_prevista');
        $this->assertSame('2026-03-15', $tarea->fresh()->fecha_prevista->format('Y-m-d'));
        // El vínculo se conserva aunque la actividad concluya; los demás datos se siguen corrigiendo.
        $this->actividad->forceFill(['estado' => EstadoActividad::Completada])->save();
        $this->editar($tarea, ['descripcion' => 'Tender cable del tablero norte', 'actividad_id' => $this->actividad->id])->assertSessionHasNoErrors();
        $this->assertSame([$this->actividad->id, 'Tender cable del tablero norte'], [(int) $tarea->fresh()->actividad_id, $tarea->fresh()->descripcion]);
    }

    public function test_ruta_directa_con_actividad_de_otro_proyecto_no_modifica_la_tarea(): void
    {
        $this->crear(['actividad_id' => $this->actividad->id])->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->sole();
        $this->editar($tarea, ['actividad_id' => $this->otraActividad->id, 'descripcion' => 'Cambio colado'])->assertSessionHasErrors('actividad_id');
        $this->assertSame([$this->actividad->id, 'Tender cable del tablero'], [(int) $tarea->fresh()->actividad_id, $tarea->fresh()->descripcion]);
        $this->assertSame(1, $this->eventos('tarea.vinculada'));
    }

    public function test_permisos_actuales_se_conservan(): void
    {
        $tarea = $this->tareaSinActividad();
        foreach ([$this->operador, $this->auditor, $this->ajeno, $this->admin] as $actor) {
            $this->editar($tarea, ['actividad_id' => $this->actividad->id], $actor)->assertForbidden();
            $this->crear(['actividad_id' => $this->actividad->id], $actor)->assertSessionHasErrors();
        }
        $this->assertNull($tarea->fresh()->actividad_id);
        $this->assertSame(1, TareaTrabajo::query()->count());
    }

    public function test_tareas_de_mantenimiento_no_se_vinculan(): void
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $this->activo->id, 'tipo' => 'preventivo',
            'nombre' => 'Preventivo PLT-1', 'periodicidad' => 'mensual', 'fecha_programada' => '2026-03-02'])->assertSessionHasNoErrors();
        $mantenimiento = Mantenimiento::query()->latest('id')->firstOrFail();
        $this->crear(['pertenece_a' => 'mantenimiento', 'mantenimiento_id' => $mantenimiento->id, 'actividad_id' => $this->actividad->id,
            'fecha_prevista' => '2026-03-05'])->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->sole();
        $this->assertSame([$mantenimiento->id, null, null], [(int) $tarea->mantenimiento_id, $tarea->proyecto_id, $tarea->actividad_id]);

        $this->editar($tarea, ['actividad_id' => $this->actividad->id])->assertSessionHasErrors('actividad_id');
        $this->assertNull($tarea->fresh()->actividad_id);
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.edit', $tarea))->assertOk()->assertDontSee('name="actividad_id"', false);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $mantenimiento))->assertOk()->assertDontSee('Requiere vinculación');
        $this->expectException(\LogicException::class);
        $tarea->forceFill(['actividad_id' => $this->actividad->id])->save();
    }

    public function test_vincular_no_altera_la_huella_ni_las_actividades_m5(): void
    {
        $servicio = app(AutorizacionOrden::class);
        $orden = $this->proyecto->operacion;
        $huella = $servicio->huellaActual($orden);
        $actividad = $this->actividad->fresh()->getAttributes();

        $tarea = $this->tareaSinActividad();
        $this->editar($tarea, ['actividad_id' => $this->actividad->id])->assertSessionHasNoErrors();

        $this->assertSame($huella, $servicio->huellaActual($orden->fresh()));
        $this->assertSame($actividad, $this->actividad->fresh()->getAttributes());
    }

    public function test_listados_cargan_vinculo_y_orden_sin_consultas_por_tarea(): void
    {
        $this->crear(['actividad_id' => $this->actividad->id])->assertSessionHasNoErrors();
        $contar = function (string $url): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->supervisor)->get($url)->assertOk();
            $consultas = collect(DB::getQueryLog())->pluck('query');
            DB::disableQueryLog();

            return [$consultas->filter(fn ($q) => str_contains($q, 'from "actividades"'))->count(),
                $consultas->filter(fn ($q) => str_contains($q, 'from "operaciones"'))->count()];
        };
        $urls = [route('obra-proyecto.show', $this->proyecto), route('tareas-trabajo.index', ['alcance' => 'todas'])];
        $antes = array_map($contar, $urls);
        foreach (range(1, 3) as $i) {
            $this->crear(['descripcion' => 'Tarea extra '.$i, 'actividad_id' => $i === 1 ? '' : $this->actividad->id])->assertSessionHasNoErrors();
        }
        $this->assertSame($antes, array_map($contar, $urls));
    }
}
