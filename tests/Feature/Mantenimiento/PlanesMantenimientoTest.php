<?php

namespace Tests\Feature\Mantenimiento;

use App\Enums\NivelAplicacion;
use App\Models\Activo;
use App\Models\Area;
use App\Models\CatalogoActividad;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use App\Models\VersionCatalogoActividad;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\TestCase;

/**
 * M6.1: administración de planes preventivos por HTTP. Alcance y plantilla compatibles, periodicidades admitidas e
 * inválidas, responsable autorizado, activación, versión fijada, historial y permisos por rol.
 */
class PlanesMantenimientoTest extends TestCase
{
    use ContextoCatalogo, RefreshDatabase;

    private User $administrador;

    private User $laura;

    private User $pedro;

    private User $auditor;

    private User $diego;

    private Area $area;

    private Proceso $elec;

    private Proceso $hidro;

    private Subarea $sala;

    private Activo $tablero;

    private Activo $bomba;

    private CatalogoActividad $inspeccion;

    private CatalogoActividad $termografia;

    private CatalogoActividad $ajena;

    private string $inicio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->administrador = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $this->hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $this->area->id]);
        $this->sala = $this->subarea($this->elec, ['codigo' => 'SALA', 'nombre' => 'Sala eléctrica']);
        $tipo = $this->tipo([$this->elec, $this->hidro]);
        $this->tablero = $this->activo($this->elec, $tipo, ['codigo' => 'TAB-01', 'nombre' => 'Tablero principal', 'subarea_id' => $this->sala->id]);
        $this->bomba = $this->activo($this->hidro, $tipo, ['codigo' => 'BOM-01', 'nombre' => 'Bomba']);

        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez']);
        $this->area->supervisores()->attach($this->laura->id);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz']);
        $this->auditor = User::factory()->rol('auditor')->create();
        $this->diego = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales']);
        foreach ([$this->laura, $this->pedro, $this->auditor] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }

        $this->inspeccion = $this->plantilla('INSP', ['periodicidad' => 'tiempo', 'tiempo_intervalo' => 3, 'tiempo_unidad' => 'meses']);
        $this->regla($this->inspeccion, NivelAplicacion::Proceso, $this->elec);
        $this->termografia = $this->plantilla('TERMO');
        $this->regla($this->termografia, NivelAplicacion::Activo, $this->elec, $this->tablero->id);
        $this->ajena = $this->plantilla('AJENA');
        $this->regla($this->ajena, NivelAplicacion::Proceso, $this->hidro);

        $this->inicio = CarbonImmutable::now(Operacion::ZONA)->addMonth()->day(10)->toDateString();
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'codigo' => 'PM-TAB-01', 'nombre' => 'Inspección trimestral del tablero', 'activo' => '1',
            'proceso_id' => $this->elec->id, 'activo_id' => $this->tablero->id, 'catalogo_actividad_id' => $this->inspeccion->id,
            'responsable_id' => $this->pedro->id, 'periodicidad' => 'tiempo', 'tiempo_intervalo' => '3', 'tiempo_unidad' => 'meses',
            'fecha_inicio' => $this->inicio,
        ];
    }

    private function crear(array $cambios = [], ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('planes.create'))->post(route('planes.store'), $this->datos($cambios));
    }

    private function plan(string $codigo = 'PM-TAB-01'): PlanMantenimiento
    {
        return PlanMantenimiento::query()->where('codigo', $codigo)->sole();
    }

    private function editar(PlanMantenimiento $plan, array $cambios = [], ?User $actor = null): TestResponse
    {
        $datos = array_diff_key($this->datos($cambios), ['codigo' => true, 'activo' => true]);

        return $this->actingAs($actor ?? $this->laura)->from(route('planes.edit', $plan))->put(route('planes.update', $plan), $datos);
    }

    public function test_plan_valido_con_activo_y_plantilla_compatibles(): void
    {
        $this->crear()->assertSessionHasNoErrors()->assertRedirect(route('planes.show', $this->plan()));
        $plan = $this->plan();
        $this->assertTrue($plan->activo);
        // La subárea se toma del activo; la versión vigente queda fijada.
        $this->assertSame([$this->elec->id, $this->sala->id, $this->tablero->id], [(int) $plan->proceso_id, (int) $plan->subarea_id, (int) $plan->activo_id]);
        $this->assertSame((int) $this->inspeccion->versionActual()->value('id'), (int) $plan->version_catalogo_actividad_id);
        $this->assertSame($this->inicio, $plan->proxima_fecha->toDateString());
        $this->assertSame([$this->laura->id, $this->pedro->id], [(int) $plan->creado_por_id, (int) $plan->responsable_id]);

        $siguiente = CarbonImmutable::parse($this->inicio)->addMonthsNoOverflow(3)->format('d/m/Y');
        $this->actingAs($this->laura)->get(route('planes.show', $plan))->assertOk()
            ->assertSee(['PM-TAB-01', 'Cada 3 meses', 'TAB-01 · Tablero principal', 'INSP · versión 1', 'Fechas previstas (solo consulta)', $siguiente, 'Plan registrado'])
            ->assertSee('Nunca concede autorizaciones');
        // La plantilla aplicable solo al activo también es válida con ese activo.
        $this->crear(['codigo' => 'PM-TERMO', 'catalogo_actividad_id' => $this->termografia->id])->assertSessionHasNoErrors();
        // Sin activo, alcance de proceso o de subárea con plantilla de nivel proceso.
        $this->crear(['codigo' => 'PM-SALA', 'activo_id' => null, 'subarea_id' => $this->sala->id])->assertSessionHasNoErrors();
        $this->assertNull($this->plan('PM-SALA')->activo_id);

        $evento = DB::table('eventos_auditoria')->where('accion', 'plan_mantenimiento.creado')->where('entidad_id', $plan->id)->sole();
        $valores = json_decode($evento->valores, true);
        $this->assertSame('tiempo', $valores['periodicidad']['despues']);
        $this->assertStringNotContainsString('Inspección trimestral', (string) $evento->valores);
        // Ninguna orden se genera en M6.1.
        $this->assertSame(0, Operacion::query()->count());
    }

    public function test_periodicidades_por_tiempo_admitidas_con_calendario_real(): void
    {
        foreach (['dias' => [15, 'addDays'], 'semanas' => [2, 'addWeeks'], 'meses' => [1, 'addMonthsNoOverflow'], 'anios' => [1, 'addYearsNoOverflow']] as $unidad => [$n, $metodo]) {
            $codigo = 'PM-'.strtoupper($unidad);
            $this->crear(['codigo' => $codigo, 'tiempo_intervalo' => (string) $n, 'tiempo_unidad' => $unidad])->assertSessionHasNoErrors();
            $esperada = CarbonImmutable::parse($this->inicio)->{$metodo}($n)->format('d/m/Y');
            $this->get(route('planes.show', $this->plan($codigo)))->assertSee($esperada);
        }
        $this->assertSame(4, PlanMantenimiento::query()->where('activo', true)->count());
    }

    public function test_periodicidades_invalidas_o_pendientes_de_decision(): void
    {
        $this->crear(['periodicidad' => 'bajo_demanda'])->assertSessionHasErrors('periodicidad');
        $this->crear(['tiempo_intervalo' => ''])->assertSessionHasErrors('tiempo_intervalo');
        $this->crear(['tiempo_intervalo' => '0'])->assertSessionHasErrors('tiempo_intervalo');
        $this->crear(['tiempo_intervalo' => '121'])->assertSessionHasErrors('tiempo_intervalo');
        $this->crear(['tiempo_unidad' => 'quincenas'])->assertSessionHasErrors('tiempo_unidad');
        $this->crear(['periodicidad' => 'tiempo_y_uso', 'uso_intervalo' => '500', 'uso_unidad' => 'horas_funcionamiento'])->assertSessionHasErrors('combinacion');
        $this->crear(['periodicidad' => 'uso', 'uso_intervalo' => '500', 'uso_unidad' => 'kilometros'])->assertSessionHasErrors('uso_unidad');
        $this->assertSame(0, PlanMantenimiento::query()->count());

        // Fase 4 (D-08): por uso, sin medidor ni lectura inicial aprobada, solo inactivo.
        $uso = ['periodicidad' => 'uso', 'uso_intervalo' => '500', 'uso_unidad' => 'horas_funcionamiento'];
        $this->crear($uso)->assertSessionHasErrors('medidor_id');
        $this->assertStringContainsString('medidor', session('errors')->first('medidor_id'));
        $this->crear($uso + ['activo' => '0'])->assertSessionHasNoErrors();
        $plan = $this->plan();
        $this->assertNull($plan->proxima_fecha);
        $this->assertNull($plan->tiempo_unidad);
        $this->patch(route('planes.activar', $plan))->assertSessionHasErrors('estado');
        $this->assertFalse($plan->fresh()->activo);

        // Mensual desde el día 31: depende de D-08; inactivo sí, activo no.
        $dia31 = CarbonImmutable::now(Operacion::ZONA)->addMonths(2)->endOfMonth()->toDateString();
        while (! str_ends_with($dia31, '-31')) {
            $dia31 = CarbonImmutable::parse($dia31)->addDay()->endOfMonth()->toDateString();
        }
        $this->crear(['codigo' => 'PM-31', 'fecha_inicio' => $dia31])->assertSessionHasErrors('periodicidad');
        $this->assertStringContainsString('D-08', session('errors')->first('periodicidad'));
        $this->crear(['codigo' => 'PM-31', 'fecha_inicio' => $dia31, 'tiempo_unidad' => 'dias', 'tiempo_intervalo' => '30'])->assertSessionHasNoErrors();

        // Inicio en el pasado: la recuperación de omitidos es D-08.
        // Fecha pasada controlada en un día 1–28: los días 29–31 activan antes otra regla (D-08) y el caso dependía del día.
        $pasado = CarbonImmutable::now(Operacion::ZONA)->subDays(3);
        $pasado = ($pasado->day > 28 ? $pasado->day(28) : $pasado)->toDateString();
        $this->crear(['codigo' => 'PM-PASADO', 'fecha_inicio' => $pasado])->assertSessionHasErrors('fecha_inicio');
        // Inactivo sí se guarda, pero ni se activa ni presenta fechas retroactivas como previstas.
        $this->crear(['codigo' => 'PM-PASADO', 'fecha_inicio' => $pasado, 'activo' => '0'])->assertSessionHasNoErrors();
        $this->patch(route('planes.activar', $this->plan('PM-PASADO')))->assertSessionHasErrors('estado');
        $this->get(route('planes.show', $this->plan('PM-PASADO')))->assertSee('La próxima fecha prevista ya pasó')
            ->assertDontSee('Fechas previstas (solo consulta)');
    }

    public function test_proceso_activo_subarea_o_plantilla_incompatibles(): void
    {
        $this->crear(['activo_id' => $this->bomba->id])->assertSessionHasErrors('activo_id');
        $otraSala = $this->subarea($this->hidro);
        $this->crear(['activo_id' => null, 'subarea_id' => $otraSala->id])->assertSessionHasErrors('subarea_id');
        $otraDeElec = $this->subarea($this->elec);
        $this->crear(['subarea_id' => $otraDeElec->id])->assertSessionHasErrors('subarea_id');
        // Plantilla de nivel activo sin ese activo, o de otro proceso.
        $this->crear(['activo_id' => null, 'catalogo_actividad_id' => $this->termografia->id])->assertSessionHasErrors('catalogo_actividad_id');
        $this->crear(['catalogo_actividad_id' => $this->ajena->id])->assertSessionHasErrors('catalogo_actividad_id');
        $this->assertStringContainsString('no es aplicable', session('errors')->first('catalogo_actividad_id'));
        // Proceso no administrado por la supervisora (sin asignación) aunque su área sea la misma.
        $this->crear(['proceso_id' => $this->hidro->id, 'activo_id' => $this->bomba->id, 'catalogo_actividad_id' => $this->ajena->id])->assertSessionHasErrors('proceso_id');
        // Referencias desactivadas no se asignan.
        $this->tablero->forceFill(['activo' => false])->save();
        $this->crear()->assertSessionHasErrors('activo_id');
        $this->inspeccion->forceFill(['activo' => false])->save();
        $this->crear(['activo_id' => null])->assertSessionHasErrors('catalogo_actividad_id');
        $this->assertSame(0, PlanMantenimiento::query()->count());
    }

    public function test_responsable_debe_estar_activo_y_autorizado(): void
    {
        $this->crear(['responsable_id' => $this->diego->id])->assertSessionHasErrors('responsable_id');
        $this->assertStringContainsString('asignación vigente al proceso', session('errors')->first('responsable_id'));
        $this->crear(['responsable_id' => $this->auditor->id])->assertSessionHasErrors('responsable_id');
        $this->crear(['responsable_id' => $this->administrador->id])->assertSessionHasErrors('responsable_id');
        $this->pedro->forceFill(['activo' => false])->save();
        $this->crear()->assertSessionHasErrors('responsable_id');
        $this->pedro->forceFill(['activo' => true])->save();
        $this->elec->usuarios()->updateExistingPivot($this->pedro->id, ['activo' => false]);
        $this->crear()->assertSessionHasErrors('responsable_id');
        $this->crear(['responsable_id' => $this->laura->id])->assertSessionHasNoErrors();
    }

    public function test_plan_inactivo_activacion_y_referencias_desactivadas(): void
    {
        $this->crear(['activo' => '0'])->assertSessionHasNoErrors();
        $plan = $this->plan();
        $this->assertFalse($plan->activo);
        $this->patch(route('planes.activar', $plan))->assertSessionHasNoErrors();
        $this->assertTrue($plan->fresh()->activo);
        $this->patch(route('planes.desactivar', $plan))->assertSessionHasNoErrors();
        $this->assertFalse($plan->fresh()->activo);

        // Activo inhabilitado después: no se puede reactivar el plan.
        $this->tablero->forceFill(['activo' => false])->save();
        $this->patch(route('planes.activar', $plan))->assertSessionHasErrors('estado');
        $this->assertStringContainsString('El activo está inhabilitado', session('errors')->first('estado'));
        $this->tablero->forceFill(['activo' => true])->save();
        $this->patch(route('planes.activar', $plan))->assertSessionHasNoErrors();

        // Plan activo cuya plantilla se desactiva: se conserva y la ficha avisa de que no podrá programarse.
        $this->inspeccion->forceFill(['activo' => false])->save();
        $this->get(route('planes.show', $plan))->assertSee('El plan está activo, pero no podrá programarse')->assertSee('La plantilla del catálogo está inactiva.');
        // Guardarlo activo con una referencia no vigente no es posible; desactivado sí conserva la referencia histórica.
        $this->editar($plan, ['nombre' => 'Nombre corregido'])->assertSessionHasErrors('catalogo_actividad_id');
        $this->patch(route('planes.desactivar', $plan))->assertSessionHasNoErrors();
        $this->editar($plan, ['nombre' => 'Nombre corregido'])->assertSessionHasNoErrors();
        $this->assertSame([(int) $this->inspeccion->id, 'Nombre corregido'], [(int) $plan->fresh()->catalogo_actividad_id, $plan->fresh()->nombre]);

        $this->assertSame(['plan_mantenimiento.creado', 'plan_mantenimiento.activado', 'plan_mantenimiento.desactivado', 'plan_mantenimiento.activado',
            'plan_mantenimiento.desactivado', 'plan_mantenimiento.actualizado'],
            DB::table('eventos_auditoria')->where('entidad_tipo', 'plan_mantenimiento')->orderBy('id')->pluck('accion')->all());
    }

    public function test_cambios_de_periodicidad_version_fijada_y_ordenes_existentes(): void
    {
        $orden = Operacion::factory()->en($this->area, $this->laura)->create(['proceso_id' => $this->elec->id, 'activo_id' => $this->tablero->id]);
        $antesOrden = DB::table('operaciones')->where('id', $orden->id)->first();
        $this->crear()->assertSessionHasNoErrors();
        $plan = $this->plan();
        $version1 = (int) $plan->version_catalogo_actividad_id;

        $nuevaFecha = CarbonImmutable::parse($this->inicio)->addDays(5)->toDateString();
        $this->editar($plan, ['tiempo_intervalo' => '6', 'fecha_inicio' => $nuevaFecha])->assertSessionHasNoErrors();
        $plan->refresh();
        $this->assertSame([6, $nuevaFecha, $nuevaFecha], [$plan->tiempo_intervalo, $plan->fecha_inicio->toDateString(), $plan->proxima_fecha->toDateString()]);
        $evento = DB::table('eventos_auditoria')->where('accion', 'plan_mantenimiento.actualizado')->sole();
        $this->assertSame(['antes' => 3, 'despues' => 6], json_decode($evento->valores, true)['tiempo_intervalo']);
        $this->get(route('planes.show', $plan))->assertSee('Intervalo: 3 → 6');

        // La plantilla publica la versión 2: el plan conserva la 1 hasta pedir la vigente.
        $v2 = new VersionCatalogoActividad;
        $v2->forceFill(['catalogo_actividad_id' => $this->inspeccion->id, 'numero' => 2, 'nombre' => 'Inspección ampliada',
            'periodicidad' => 'tiempo', 'tiempo_intervalo' => 1, 'tiempo_unidad' => 'meses', 'evidencia_requerida' => false])->save();
        $this->editar($plan, ['tiempo_intervalo' => '6', 'fecha_inicio' => $nuevaFecha, 'nombre' => 'Renombrado'])->assertSessionHasNoErrors();
        $this->assertSame($version1, (int) $plan->fresh()->version_catalogo_actividad_id);
        $this->get(route('planes.show', $plan))->assertSee('La plantilla publicó la versión 2');
        $this->editar($plan, ['tiempo_intervalo' => '6', 'fecha_inicio' => $nuevaFecha, 'actualizar_version' => '1'])->assertSessionHasNoErrors();
        $this->assertSame((int) $v2->id, (int) $plan->fresh()->version_catalogo_actividad_id);
        $this->assertTrue(VersionCatalogoActividad::query()->whereKey($version1)->exists());

        // Campos permanentes o calculados no se aceptan del formulario.
        $this->actingAs($this->laura)->put(route('planes.update', $plan), $this->datos(['codigo' => 'OTRO', 'activo' => null]))->assertSessionHasErrors('codigo');
        $this->assertSame('PM-TAB-01', $plan->fresh()->codigo);
        $this->editar($plan, ['proxima_fecha' => '2030-01-01'])->assertSessionHasErrors('proxima_fecha');
        $this->editar($plan, ['version_catalogo_actividad_id' => $version1])->assertSessionHasErrors('version_catalogo_actividad_id');

        // Las órdenes existentes no cambian al editar planes.
        $this->assertEquals($antesOrden, DB::table('operaciones')->where('id', $orden->id)->first());
    }

    public function test_permisos_por_rol_y_acceso_por_url(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $plan = $this->plan();

        foreach ([$this->pedro, $this->auditor] as $lector) {
            $this->actingAs($lector)->get(route('planes.index'))->assertOk()->assertSee('PM-TAB-01')->assertDontSee('+ Nuevo plan');
            $this->actingAs($lector)->get(route('planes.show', $plan))->assertOk()->assertDontSee('Editar plan');
            $this->actingAs($lector)->get(route('planes.create'))->assertForbidden();
            $this->crear(['codigo' => 'PM-X'], $lector)->assertForbidden();
            $this->editar($plan, ['nombre' => 'Intento'], $lector)->assertForbidden();
            $this->actingAs($lector)->patch(route('planes.desactivar', $plan))->assertForbidden();
        }
        $this->actingAs($this->auditor)->get(route('planes.show', $plan))->assertSee('Historial de cambios');
        $this->actingAs($this->pedro)->get(route('planes.show', $plan))->assertDontSee('Historial de cambios');

        // Supervisor sin asignación: no ve el plan ni lo alcanza por URL.
        $this->actingAs($this->diego)->get(route('planes.index'))->assertOk()->assertDontSee('PM-TAB-01');
        $this->actingAs($this->diego)->get(route('planes.show', $plan))->assertForbidden();
        $this->editar($plan, ['nombre' => 'Intento'], $this->diego)->assertForbidden();
        // Asignado al proceso pero sin tener a cargo su área: consulta, no administra.
        $this->elec->usuarios()->attach($this->diego, ['activo' => true]);
        $this->actingAs($this->diego)->get(route('planes.show', $plan))->assertOk()->assertDontSee('Editar plan');
        $this->editar($plan, ['nombre' => 'Intento'], $this->diego)->assertForbidden();
        // Asignación revocada: la supervisora pierde el acceso.
        $this->elec->usuarios()->updateExistingPivot($this->laura->id, ['activo' => false]);
        $this->actingAs($this->laura)->get(route('planes.show', $plan))->assertForbidden();

        // B-30 (decisión 5): el Administrador consulta todos los planes, pero no los define, edita, activa ni suspende.
        $nombre = $plan->fresh()->nombre;
        $this->editar($plan, ['nombre' => 'Editado por administración'], $this->administrador)->assertForbidden();
        $this->actingAs($this->administrador)->get(route('planes.edit', $plan))->assertForbidden();
        $this->actingAs($this->administrador)->get(route('planes.create'))->assertForbidden();
        $this->crear(['codigo' => 'PM-ADM'], $this->administrador)->assertForbidden();
        $this->actingAs($this->administrador)->patch(route('planes.desactivar', $plan))->assertForbidden();
        $this->actingAs($this->administrador)->patch(route('planes.activar', $plan))->assertForbidden();
        $this->actingAs($this->administrador)->get(route('planes.index'))->assertSee('Planes preventivos')->assertSee('PM-TAB-01')->assertDontSee('+ Nuevo plan');
        $this->actingAs($this->administrador)->get(route('planes.show', $plan))->assertOk()->assertDontSee('Editar plan');
        $this->assertSame($nombre, $plan->fresh()->nombre);
        $this->assertFalse(PlanMantenimiento::query()->where('codigo', 'PM-ADM')->exists());
        // No existe eliminación de planes.
        $this->actingAs($this->administrador)->delete(route('planes.show', $plan))->assertStatus(405);
        $this->assertTrue(PlanMantenimiento::query()->whereKey($plan->id)->exists());
    }

    public function test_filtros_del_listado(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $this->crear(['codigo' => 'PM-SALA', 'activo_id' => null, 'subarea_id' => $this->sala->id, 'activo' => '0'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura);
        $this->get(route('planes.index', ['estado' => 'inactivo']))->assertSee('PM-SALA')->assertDontSee('PM-TAB-01');
        $this->get(route('planes.index', ['activo_id' => $this->tablero->id]))->assertSee('PM-TAB-01')->assertDontSee('PM-SALA');
        $this->get(route('planes.index', ['proceso_id' => $this->elec->id, 'q' => 'SALA']))->assertSee('PM-SALA')->assertDontSee('PM-TAB-01');
        $this->get(route('planes.index', ['estado' => 'cualquiera']))->assertSessionHasErrors('estado');
    }

    public function test_la_migracion_no_se_revierte_con_planes_registrados(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $migracion = require database_path('migrations/2026_12_30_000001_crear_planes_mantenimiento.php');
        $this->expectException(\RuntimeException::class);
        $migracion->down();
    }
}
