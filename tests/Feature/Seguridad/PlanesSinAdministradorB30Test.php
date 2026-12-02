<?php

namespace Tests\Feature\Seguridad;

use App\Actions\Mantenimiento\CambiarEstadoPlan;
use App\Actions\Mantenimiento\GuardarPlanMantenimiento;
use App\Enums\NivelAplicacion;
use App\Models\Area;
use App\Models\CatalogoActividad;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\TestCase;

/**
 * Ronda 1, bloque B (B-30, decisión 5; D-02 §2.4): definir, editar, activar y suspender planes preventivos es una
 * decisión técnica del Supervisor del proceso. El Administrador consulta, sin rama propia ni por ruta ni por acción.
 * Un proceso sin área no tiene gestor hasta que el Administrador le asigna el área en M2; sus planes históricos se
 * conservan sin cambios y siguen consultables. Operador y Auditor no ganan facultades.
 */
class PlanesSinAdministradorB30Test extends TestCase
{
    use ContextoCatalogo, RefreshDatabase;

    private User $administrador;

    private User $laura;

    private User $pedro;

    private User $auditor;

    private User $ajeno;

    private Area $area;

    private Proceso $elec;

    private Proceso $hidro;

    private CatalogoActividad $inspeccion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->administrador = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $otraArea = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $this->hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $otraArea->id]);
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez']);
        $this->area->supervisores()->attach($this->laura->id);
        $this->pedro = User::factory()->rol('operador')->create();
        $this->auditor = User::factory()->rol('auditor')->create();
        $this->ajeno = User::factory()->rol('supervisor')->create(['name' => 'Supervisor ajeno']);
        $otraArea->supervisores()->attach($this->ajeno->id);
        foreach ([$this->laura, $this->pedro, $this->auditor] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }
        $this->hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
        $this->inspeccion = $this->plantilla('INSP', ['periodicidad' => 'tiempo', 'tiempo_intervalo' => 3, 'tiempo_unidad' => 'meses']);
        $this->regla($this->inspeccion, NivelAplicacion::Proceso, $this->elec);
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'codigo' => 'PM-ELEC-01', 'nombre' => 'Inspección trimestral', 'activo' => '1', 'proceso_id' => $this->elec->id,
            'catalogo_actividad_id' => $this->inspeccion->id, 'responsable_id' => $this->pedro->id, 'periodicidad' => 'tiempo',
            'tiempo_intervalo' => '3', 'tiempo_unidad' => 'meses',
            'fecha_inicio' => CarbonImmutable::now(Operacion::ZONA)->addMonth()->day(10)->toDateString(),
        ];
    }

    private function planDeLaura(): PlanMantenimiento
    {
        $this->actingAs($this->laura)->post(route('planes.store'), $this->datos())->assertSessionHasNoErrors();

        return PlanMantenimiento::query()->where('codigo', 'PM-ELEC-01')->sole();
    }

    /** @return array<string, mixed> */
    private function instantanea(PlanMantenimiento $plan): array
    {
        return collect($plan->fresh()->getAttributes())->except(['updated_at'])->all();
    }

    public function test_administrador_no_define_edita_activa_ni_suspende_planes_por_ruta_ni_por_accion(): void
    {
        $this->actingAs($this->administrador)->get(route('planes.create'))->assertForbidden();
        $this->actingAs($this->administrador)->post(route('planes.store'), $this->datos(['codigo' => 'PM-ADM']))->assertForbidden();
        $this->assertThrows(fn () => app(GuardarPlanMantenimiento::class)->ejecutar($this->administrador, $this->datos(['codigo' => 'PM-ADM'])),
            AuthorizationException::class);
        $this->assertFalse(PlanMantenimiento::query()->where('codigo', 'PM-ADM')->exists());

        $plan = $this->planDeLaura();
        $antes = $this->instantanea($plan);
        $eventos = DB::table('eventos_auditoria')->count();
        $this->actingAs($this->administrador)->get(route('planes.edit', $plan))->assertForbidden();
        $this->actingAs($this->administrador)->put(route('planes.update', $plan), $this->datos(['nombre' => 'Cambio de administración']))->assertForbidden();
        $this->actingAs($this->administrador)->patch(route('planes.desactivar', $plan))->assertForbidden();
        $this->assertThrows(fn () => app(CambiarEstadoPlan::class)->ejecutar($this->administrador, $plan, false), AuthorizationException::class);
        $this->assertThrows(fn () => app(GuardarPlanMantenimiento::class)->ejecutar($this->administrador, $this->datos(['nombre' => 'Directo']), $plan),
            AuthorizationException::class);
        $this->assertSame($antes, $this->instantanea($plan));
        $this->assertSame($eventos, DB::table('eventos_auditoria')->count());
        $this->assertFalse(Gate::forUser($this->administrador)->allows('gestionaProceso', $this->elec));

        // Consulta conservada, sin acciones de gestión en la interfaz.
        $this->actingAs($this->administrador)->get(route('planes.index'))->assertOk()->assertSee('PM-ELEC-01')->assertDontSee('+ Nuevo plan');
        $this->actingAs($this->administrador)->get(route('planes.show', $plan))->assertOk()->assertDontSee('Editar plan');

        // La supervisora del proceso suspende y reactiva.
        $this->actingAs($this->laura)->patch(route('planes.desactivar', $plan))->assertSessionHasNoErrors();
        $this->assertFalse((bool) $plan->fresh()->activo);
        $this->actingAs($this->administrador)->patch(route('planes.activar', $plan))->assertForbidden();
        $this->assertFalse((bool) $plan->fresh()->activo);
        $this->actingAs($this->laura)->patch(route('planes.activar', $plan))->assertSessionHasNoErrors();
        $this->assertTrue((bool) $plan->fresh()->activo);
    }

    public function test_operador_auditor_supervisor_ajeno_e_inactivo_no_ganan_facultades(): void
    {
        $plan = $this->planDeLaura();
        foreach ([$this->pedro, $this->auditor, $this->ajeno] as $actor) {
            $this->assertFalse(Gate::forUser($actor)->allows('update', $plan));
            $this->actingAs($actor)->put(route('planes.update', $plan), $this->datos(['nombre' => 'Intento']))->assertForbidden();
        }
        foreach ([$this->pedro, $this->auditor] as $actor) {
            $this->assertFalse(Gate::forUser($actor)->allows('create', PlanMantenimiento::class));
        }
        // El supervisor ajeno solo define planes en su propio proceso (HIDRO), nunca en ELEC.
        $this->assertTrue(Gate::forUser($this->ajeno)->allows('create', PlanMantenimiento::class));
        $this->actingAs($this->ajeno)->post(route('planes.store'), $this->datos(['codigo' => 'PM-AJENO']))->assertSessionHasErrors('proceso_id');
        $this->assertFalse(PlanMantenimiento::query()->where('codigo', 'PM-AJENO')->exists());
        // El Auditor consulta solo dentro de sus procesos asignados; revocado, pierde el acceso.
        $this->actingAs($this->auditor)->get(route('planes.show', $plan))->assertOk()->assertDontSee('Editar plan');
        $this->elec->usuarios()->updateExistingPivot($this->auditor->id, ['activo' => false]);
        $this->actingAs($this->auditor)->get(route('planes.show', $plan))->assertForbidden();
        // Un ID ajeno (proceso de otra área) no se gestiona por conocerlo.
        $this->assertFalse(Gate::forUser($this->laura)->allows('gestionaProceso', $this->hidro));
        // Una supervisora desactivada pierde la gestión.
        $this->laura->forceFill(['activo' => false])->save();
        $this->assertFalse(Gate::forUser($this->laura->fresh())->allows('update', $plan));
    }

    public function test_proceso_sin_area_conserva_sus_planes_historicos_sin_gestor_hasta_asignarle_area_en_m2(): void
    {
        $plan = $this->planDeLaura();
        // Proceso que queda sin área (F1.1 permite el área opcional): no se modifica el plan histórico.
        $this->elec->forceFill(['area_id' => null])->save();
        $antes = $this->instantanea($plan);

        foreach ([$this->administrador, $this->laura] as $actor) {
            $this->assertFalse(Gate::forUser($actor)->allows('update', $plan->fresh()), $actor->rol);
            $this->assertFalse(Gate::forUser($actor)->allows('cambiarEstado', $plan->fresh()), $actor->rol);
            $this->actingAs($actor)->put(route('planes.update', $plan), $this->datos(['nombre' => 'Intento sin área']))->assertForbidden();
            $this->actingAs($actor)->patch(route('planes.desactivar', $plan))->assertForbidden();
        }
        $this->assertSame($antes, $this->instantanea($plan));
        // Sigue consultable para el Administrador y para quien tiene el proceso asignado.
        $this->actingAs($this->administrador)->get(route('planes.show', $plan))->assertOk()->assertSee('PM-ELEC-01');
        $this->actingAs($this->laura)->get(route('planes.show', $plan))->assertOk()->assertDontSee('Editar plan');
        // No se ofrece un proceso sin área para planes nuevos.
        $this->assertFalse(Gate::forUser($this->laura)->allows('create', PlanMantenimiento::class));

        // El Administrador asigna el área en M2 (acto administrativo existente); entonces el Supervisor recupera la gestión
        // y el Administrador sigue sin gestionar.
        $this->elec->forceFill(['area_id' => $this->area->id])->save();
        $this->assertTrue(Gate::forUser($this->laura)->allows('update', $plan->fresh()));
        $this->assertFalse(Gate::forUser($this->administrador)->allows('update', $plan->fresh()));
        $this->assertSame($antes, $this->instantanea($plan));
    }
}
