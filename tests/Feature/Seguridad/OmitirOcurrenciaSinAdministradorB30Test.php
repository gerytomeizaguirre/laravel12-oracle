<?php

namespace Tests\Feature\Seguridad;

use App\Actions\Mantenimiento\OmitirOcurrencia;
use App\Actions\Mantenimiento\ProgramarMantenimiento;
use App\Enums\EstadoOcurrencia;
use App\Enums\NivelAplicacion;
use App\Models\Area;
use App\Models\OcurrenciaMantenimiento;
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
 * B-30 en M6 (D-02 §2.4: el Administrador no decide actuaciones de mantenimiento). Omitir una ocurrencia es una
 * decisión operativa del Supervisor del proceso. La definición, activación y suspensión de planes se conserva para el
 * Administrador mientras no exista la decisión expresa que exige la matriz (CIERRE §3.3).
 */
class OmitirOcurrenciaSinAdministradorB30Test extends TestCase
{
    use ContextoCatalogo, RefreshDatabase;

    private const MOTIVO = ['motivo' => 'Equipo fuera de servicio por obra civil.'];

    private User $administrador;

    private User $laura;

    private User $pedro;

    private User $diego;

    private Proceso $elec;

    private CarbonImmutable $hoy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->hoy = CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA);
        $this->travelTo($this->hoy);
        $this->administrador = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $area->id]);
        $tipo = $this->tipo([$this->elec]);
        $this->activo($this->elec, $tipo, ['codigo' => 'TAB-01', 'nombre' => 'Tablero principal']);
        $this->laura = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $area->supervisores()->attach($this->laura->id);
        $this->pedro = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        $this->diego = User::factory()->rol('supervisor')->create();
        Area::factory()->create()->supervisores()->attach($this->diego->id);
        foreach ([$this->laura, $this->pedro, $this->diego] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }
        $plantilla = $this->plantilla('INSP', ['periodicidad' => 'tiempo', 'tiempo_intervalo' => 3, 'tiempo_unidad' => 'meses']);
        $this->regla($plantilla, NivelAplicacion::Proceso, $this->elec);
        $this->plantillaId = $plantilla->id;
    }

    private int $plantillaId;

    /** Ronda 1 (B-30, decisión 5): la definición del plan es del Supervisor del proceso; el Administrador ya no la registra. */
    private function planDelSupervisor(): PlanMantenimiento
    {
        $this->actingAs($this->laura)->post(route('planes.store'), [
            'codigo' => 'PM-TAB-01', 'nombre' => 'Inspección del tablero', 'activo' => '1', 'proceso_id' => $this->elec->id,
            'catalogo_actividad_id' => $this->plantillaId, 'responsable_id' => $this->laura->id, 'periodicidad' => 'tiempo',
            'tiempo_intervalo' => '1', 'tiempo_unidad' => 'meses', 'fecha_inicio' => $this->hoy->addDays(3)->toDateString(),
            'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta', 'plazo_dias' => '5',
        ])->assertSessionHasNoErrors();

        return PlanMantenimiento::query()->where('codigo', 'PM-TAB-01')->sole();
    }

    private function vencida(PlanMantenimiento $plan): OcurrenciaMantenimiento
    {
        $this->travelTo($this->hoy->addDays(10));
        app(ProgramarMantenimiento::class)->ejecutar(CarbonImmutable::now(Operacion::ZONA));

        return OcurrenciaMantenimiento::query()->where('plan_mantenimiento_id', $plan->id)->sole();
    }

    public function test_administrador_no_omite_ocurrencias_ni_gestiona_la_definicion_del_plan(): void
    {
        $plan = $this->planDelSupervisor();
        $this->assertFalse(Gate::forUser($this->administrador)->allows('update', $plan));
        $this->assertFalse(Gate::forUser($this->administrador)->allows('cambiarEstado', $plan));
        $this->assertTrue(Gate::forUser($this->administrador)->allows('view', $plan));
        $ocurrencia = $this->vencida($plan);
        $this->assertSame(EstadoOcurrencia::Vencida, $ocurrencia->estado);
        $fecha = $plan->fresh()->proxima_fecha->toDateString();

        $this->actingAs($this->administrador)->patch(route('planes.ocurrencias.omitir', [$plan, $ocurrencia]), self::MOTIVO)->assertForbidden();
        $this->assertThrows(fn () => app(OmitirOcurrencia::class)->ejecutar($this->administrador, $plan, $ocurrencia, self::MOTIVO['motivo']),
            AuthorizationException::class);
        $this->assertSame([EstadoOcurrencia::Vencida, $fecha], [$ocurrencia->fresh()->estado, $plan->fresh()->proxima_fecha->toDateString()]);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'plan_mantenimiento.ocurrencia_omitida')->count());
        $this->actingAs($this->administrador)->get(route('planes.show', $plan))->assertOk()->assertDontSee('Omitir con motivo');

        // Supervisor de otra área (aunque tenga el proceso asignado) y Operador: rechazados.
        $this->actingAs($this->diego)->patch(route('planes.ocurrencias.omitir', [$plan, $ocurrencia]), self::MOTIVO)->assertForbidden();
        $this->actingAs($this->pedro)->patch(route('planes.ocurrencias.omitir', [$plan, $ocurrencia]), self::MOTIVO)->assertForbidden();

        // El Supervisor del proceso decide la omisión.
        $this->actingAs($this->laura)->get(route('planes.show', $plan))->assertSee('Omitir con motivo');
        $this->actingAs($this->laura)->patch(route('planes.ocurrencias.omitir', [$plan, $ocurrencia]), self::MOTIVO)->assertSessionHasNoErrors();
        $this->assertSame([EstadoOcurrencia::Omitida, $this->laura->id], [$ocurrencia->fresh()->estado, (int) $ocurrencia->fresh()->revisada_por_id]);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'plan_mantenimiento.ocurrencia_omitida')->count());
    }

    public function test_supervisor_con_acceso_revocado_no_omite_aunque_tenga_la_ocurrencia_abierta(): void
    {
        $plan = $this->planDelSupervisor();
        $ocurrencia = $this->vencida($plan);
        $this->elec->usuarios()->updateExistingPivot($this->laura->id, ['activo' => false]);
        $this->actingAs($this->laura)->patch(route('planes.ocurrencias.omitir', [$plan, $ocurrencia]), self::MOTIVO)->assertForbidden();
        $this->assertSame(EstadoOcurrencia::Vencida, $ocurrencia->fresh()->estado);
    }
}
