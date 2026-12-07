<?php

namespace Tests\Feature\Organizacion;

use App\Actions\Mantenimientos\GestionMantenimientos;
use App\Actions\Organizacion\GestionOrganizacion;
use App\Actions\Organizacion\GestionSustituciones;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Versión reducida (docs/SIGO_VERSION_REDUCIDA.md §3–§5): Supervisor titular por infraestructura, infraestructuras de
 * cada operador (puede trabajar en varias; las asigna el Administrador), Supervisor financiero exclusivo y sustitución
 * temporal, con el alcance resultante de cada cuenta.
 */
class OrganizacionInfraestructuraTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $carlos;

    private User $diana;

    private User $pedro;

    private User $maria;

    private User $auditor;

    private InfraestructuraCritica $datos;

    private InfraestructuraCritica $energia;

    private AlcanceInfraestructura $alcance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        [$this->laura, $this->carlos, $this->diana] = User::factory()->rol('supervisor')->count(3)->create()->all();
        $this->auditor = User::factory()->rol('auditor')->create();
        $this->datos = $this->infraestructura('CD-01');
        $this->energia = $this->infraestructura('ELE-01');
        $this->pedro = User::factory()->rol('operador')->create();
        $this->maria = User::factory()->rol('operador')->create();
        $this->alcance = app(AlcanceInfraestructura::class);
        $org = app(GestionOrganizacion::class);
        $org->designarSupervisor($this->admin, $this->datos, $this->laura->id);
        $org->designarSupervisor($this->admin, $this->energia, $this->carlos->id);
        $org->asignarInfraestructuras($this->admin, $this->pedro, [$this->datos->id]);
        $org->asignarInfraestructuras($this->admin, $this->maria, [$this->energia->id]);
        $this->pedro->refresh();
        $this->maria->refresh();
    }

    private function infraestructura(string $codigo): InfraestructuraCritica
    {
        $i = new InfraestructuraCritica;
        $i->forceFill(['codigo' => $codigo, 'nombre' => 'Infraestructura '.$codigo, 'criticidad' => 'alta', 'estado' => 'operativa'])->save();

        return $i;
    }

    private function mantenimientoEn(InfraestructuraCritica $infraestructura, User $supervisor): Mantenimiento
    {
        $activo = $this->crearActivo($infraestructura);
        $m = new Mantenimiento;
        $m->forceFill(['activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'Reparar UPS', 'fecha_programada' => '2027-03-02',
            'supervisor_id' => $supervisor->id, 'creado_por_id' => $supervisor->id, 'estado' => 'programado'])->save();

        return $m;
    }

    private function falla(callable $accion, string $clave): void
    {
        try {
            $accion();
            $this->fail("Se esperaba un error en {$clave}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($clave, $e->errors(), json_encode($e->errors(), JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_alcance_por_rol_sobre_las_infraestructuras(): void
    {
        $this->assertSame([$this->datos->id], $this->alcance->gestionadas($this->laura));
        $this->assertSame([$this->energia->id], $this->alcance->gestionadas($this->carlos));
        $this->assertSame([], $this->alcance->gestionadas($this->diana));
        $this->assertSame([$this->datos->id], $this->alcance->deTrabajo($this->pedro));
        $this->assertSame([$this->datos->id], $this->alcance->visibles($this->pedro));
        $this->assertNull($this->alcance->visibles($this->admin));
        $this->assertNull($this->alcance->visibles($this->auditor));
        $this->assertFalse($this->alcance->puedeVer($this->laura, $this->energia));
        $this->assertSame([], $this->alcance->gestionadas($this->admin), 'El Administrador no gestiona infraestructuras.');

        $this->laura->forceFill(['activo' => false])->save();
        $this->assertSame([], $this->alcance->gestionadas($this->laura->fresh()));
        $this->assertSame(2, DB::table('eventos_auditoria')->where('accion', 'infraestructura.responsable_designado')->count());
        $this->assertSame(2, DB::table('eventos_auditoria')->where('accion', 'usuario.infraestructuras_asignadas')->count());
    }

    public function test_designaciones_solo_del_administrador_y_con_reglas(): void
    {
        $org = app(GestionOrganizacion::class);
        $this->expectExceptionOnce(fn () => $org->designarSupervisor($this->laura, $this->energia, $this->laura->id), AuthorizationException::class);
        $this->falla(fn () => $org->designarSupervisor($this->admin, $this->energia, $this->pedro->id), 'supervisor_id');
        $this->falla(fn () => $org->asignarInfraestructuras($this->admin, $this->laura, [$this->datos->id]), 'infraestructuras');
        $this->falla(fn () => $org->asignarInfraestructuras($this->admin, $this->pedro, [999]), 'infraestructuras');
        $this->expectExceptionOnce(fn () => $org->asignarInfraestructuras($this->laura, $this->pedro, [$this->energia->id]), AuthorizationException::class);

        // Supervisor financiero: exclusivo; no puede ser titular ni sustituto, ni designarse como responsable.
        $this->falla(fn () => $org->designarFinanciero($this->admin, $this->laura, true), 'user_id');
        $org->designarFinanciero($this->admin, $this->diana, true);
        $this->assertTrue($this->diana->fresh()->esSupervisorFinanciero());
        $this->assertNull($this->alcance->visibles($this->diana->fresh()), 'El financiero consulta todas las infraestructuras.');
        $this->assertSame([], $this->alcance->gestionadas($this->diana->fresh()));
        $this->falla(fn () => $org->designarSupervisor($this->admin, $this->energia, $this->diana->id), 'supervisor_id');
        $this->falla(fn () => app(GestionSustituciones::class)->designar($this->admin, $this->datos, $this->diana->id, '2027-03-02 08:00', '2027-03-09 18:00', 'Vacaciones del titular'), 'sustituto_id');
        $org->designarFinanciero($this->admin, $this->diana, false);
        $this->assertFalse($this->diana->fresh()->esSupervisorFinanciero());
        $this->assertSame(2, DB::table('eventos_auditoria')->where('accion', 'like', 'usuario.financiero_%')->count());
    }

    public function test_sustitucion_temporal_pasa_las_facultades_y_vence_sola(): void
    {
        $gestion = app(GestionSustituciones::class);
        $this->falla(fn () => $gestion->designar($this->admin, $this->datos, $this->laura->id, '2027-03-02 08:00', '2027-03-09 18:00', 'Vacaciones'), 'sustituto_id');
        $this->falla(fn () => $gestion->designar($this->admin, $this->datos, $this->diana->id, '2027-03-09 18:00', '2027-03-02 08:00', 'Vacaciones'), 'fin');
        $s = $gestion->designar($this->admin, $this->datos, $this->diana->id, '2027-03-02 08:00', '2027-03-09 18:00', 'Vacaciones del titular');
        $this->falla(fn () => $gestion->designar($this->admin, $this->datos, $this->carlos->id, '2027-03-05 08:00', '2027-03-12 18:00', 'Otra'), 'inicio');
        $this->assertSame('Programada', $s->estado());
        $this->assertSame([$this->datos->id], $this->alcance->gestionadas($this->laura));

        $this->travelTo(CarbonImmutable::create(2027, 3, 3, 9, 0, 0, Zona::ZONA));
        $this->assertSame('Vigente', $s->fresh()->estado());
        $this->assertSame([$this->datos->id], $this->alcance->gestionadas($this->diana));
        $this->assertSame([], $this->alcance->gestionadas($this->laura), 'Durante la sustitución las facultades pasan al sustituto.');
        $this->assertTrue($this->alcance->puedeVer($this->laura, $this->datos), 'El titular conserva la consulta.');
        $this->assertSame($this->diana->id, $this->alcance->supervisorEnFunciones($this->datos)->id);

        $gestion->prorrogar($this->admin, $s, '2027-03-12 18:00');
        $this->travelTo(CarbonImmutable::create(2027, 3, 12, 19, 0, 0, Zona::ZONA));
        $this->assertSame('Finalizada', $s->fresh()->estado());
        $this->assertSame([$this->datos->id], $this->alcance->gestionadas($this->laura), 'Al vencer vuelve sola al titular.');
        $this->assertSame([], $this->alcance->gestionadas($this->diana));
        $this->assertSame(['sustitucion.designada', 'sustitucion.prorrogada'],
            DB::table('eventos_auditoria')->where('accion', 'like', 'sustitucion.%')->orderBy('id')->pluck('accion')->all());
    }

    public function test_termino_anticipado_de_la_sustitucion(): void
    {
        $gestion = app(GestionSustituciones::class);
        $s = $gestion->designar($this->admin, $this->datos, $this->diana->id, '2027-03-01 08:00', '2027-03-20 18:00', 'Licencia del titular');
        $this->assertSame([$this->datos->id], $this->alcance->gestionadas($this->diana));
        $this->expectExceptionOnce(fn () => $gestion->terminar($this->laura, $s, 'Regresó antes'), AuthorizationException::class);
        $this->falla(fn () => $gestion->terminar($this->admin, $s, 'x'), 'motivo_termino');
        $gestion->terminar($this->admin, $s, 'El titular regresó antes de lo previsto.');
        $this->assertSame([], $this->alcance->gestionadas($this->diana));
        $this->assertSame([$this->datos->id], $this->alcance->gestionadas($this->laura));
    }


    public function test_un_operador_trabaja_en_varias_infraestructuras(): void
    {
        $org = app(GestionOrganizacion::class);
        $org->asignarInfraestructuras($this->admin, $this->pedro, [$this->datos->id, $this->energia->id]);
        $this->assertSame([$this->datos->id, $this->energia->id], $this->alcance->deTrabajo($this->pedro->fresh()));
        $this->assertSame([$this->datos->id, $this->energia->id], $this->alcance->visibles($this->pedro->fresh()));

        // El Supervisor de cada infraestructura puede asignarle trabajo en la suya.
        $gestion = app(GestionMantenimientos::class);
        $this->assertSame($this->pedro->id, $gestion->operadorApto($this->pedro->id, $this->mantenimientoEn($this->energia, $this->carlos)->activo)->id);
        $this->assertSame($this->pedro->id, $gestion->operadorApto($this->pedro->id, $this->mantenimientoEn($this->datos, $this->laura)->activo)->id);

        // Quitarle una infraestructura le retira el alcance sobre ella; un operador inactivo no trabaja en ninguna.
        $org->asignarInfraestructuras($this->admin, $this->pedro, [$this->energia->id]);
        $this->assertSame([$this->energia->id], $this->alcance->deTrabajo($this->pedro->fresh()));
        $this->falla(fn () => $gestion->operadorApto($this->pedro->id, $this->mantenimientoEn($this->datos, $this->laura)->activo), 'responsable_id');
        $this->pedro->forceFill(['activo' => false])->save();
        $this->assertSame([], $this->alcance->deTrabajo($this->pedro->fresh()));
        $this->assertSame(4, DB::table('eventos_auditoria')->where('accion', 'usuario.infraestructuras_asignadas')->count());
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('prestamos_operador'));
    }

    private function expectExceptionOnce(callable $accion, string $clase): void
    {
        try {
            $accion();
            $this->fail("Se esperaba {$clase}.");
        } catch (\Throwable $e) {
            $this->assertInstanceOf($clase, $e);
        }
    }

}
