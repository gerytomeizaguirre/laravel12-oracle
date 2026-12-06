<?php

namespace Tests\Feature\Organizacion;

use App\Actions\Organizacion\GestionOrganizacion;
use App\Actions\Organizacion\GestionPrestamos;
use App\Actions\Organizacion\GestionSustituciones;
use App\Enums\EstadoPrestamo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Versión reducida, etapa 1a (docs/SIGO_VERSION_REDUCIDA.md §3–§5): Supervisor titular por infraestructura, base del
 * operador, Supervisor financiero exclusivo, sustitución temporal y préstamo temporal de operadores, con el alcance
 * resultante de cada cuenta.
 */
class OrganizacionInfraestructuraTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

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
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        [$this->laura, $this->carlos, $this->diana] = User::factory()->rol('supervisor')->count(3)->create()->all();
        $this->auditor = User::factory()->rol('auditor')->create();
        $area = Area::factory()->create();
        $this->datos = $this->infraestructura('CD-01', $area);
        $this->energia = $this->infraestructura('ELE-01', $area);
        $this->pedro = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        $this->maria = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        $this->alcance = app(AlcanceInfraestructura::class);
        $org = app(GestionOrganizacion::class);
        $org->designarSupervisor($this->admin, $this->datos, $this->laura->id);
        $org->designarSupervisor($this->admin, $this->energia, $this->carlos->id);
        $org->asignarBase($this->admin, $this->pedro, $this->datos->id);
        $org->asignarBase($this->admin, $this->maria, $this->energia->id);
        $this->pedro->refresh();
        $this->maria->refresh();
    }

    private function infraestructura(string $codigo, Area $area): InfraestructuraCritica
    {
        $i = new InfraestructuraCritica;
        $i->forceFill(['codigo' => $codigo, 'nombre' => 'Infraestructura '.$codigo, 'area_id' => $area->id, 'criticidad' => 'alta', 'estado' => 'operativa'])->save();

        return $i;
    }

    private function mantenimientoEn(InfraestructuraCritica $infraestructura, User $supervisor): Mantenimiento
    {
        $proceso = $this->proceso(['area_id' => $infraestructura->area_id]);
        $activo = $this->activo($proceso, $this->tipo([$proceso]), ['infraestructura_id' => $infraestructura->id]);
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
        $this->assertSame(2, DB::table('eventos_auditoria')->where('accion', 'usuario.infraestructura_base_asignada')->count());
    }

    public function test_designaciones_solo_del_administrador_y_con_reglas(): void
    {
        $org = app(GestionOrganizacion::class);
        $this->expectExceptionOnce(fn () => $org->designarSupervisor($this->laura, $this->energia, $this->laura->id), AuthorizationException::class);
        $this->falla(fn () => $org->designarSupervisor($this->admin, $this->energia, $this->pedro->id), 'supervisor_id');
        $this->falla(fn () => $org->asignarBase($this->admin, $this->laura, $this->datos->id), 'infraestructura_base_id');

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

        $this->travelTo(CarbonImmutable::create(2027, 3, 3, 9, 0, 0, Operacion::ZONA));
        $this->assertSame('Vigente', $s->fresh()->estado());
        $this->assertSame([$this->datos->id], $this->alcance->gestionadas($this->diana));
        $this->assertSame([], $this->alcance->gestionadas($this->laura), 'Durante la sustitución las facultades pasan al sustituto.');
        $this->assertTrue($this->alcance->puedeVer($this->laura, $this->datos), 'El titular conserva la consulta.');
        $this->assertSame($this->diana->id, $this->alcance->supervisorEnFunciones($this->datos)->id);

        $gestion->prorrogar($this->admin, $s, '2027-03-12 18:00');
        $this->travelTo(CarbonImmutable::create(2027, 3, 12, 19, 0, 0, Operacion::ZONA));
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

    public function test_prestamo_exclusivo_autorizado_por_el_origen_y_que_vence_solo(): void
    {
        $prestamos = app(GestionPrestamos::class);
        $mnt = $this->mantenimientoEn($this->energia, $this->carlos);
        $datos = ['operador_id' => $this->pedro->id, 'destino_id' => $this->energia->id, 'inicio' => '2027-03-02', 'fin' => '2027-03-06',
            'motivo' => 'Apoyo en la reparación del UPS', 'mantenimiento_id' => $mnt->id];

        $this->expectExceptionOnce(fn () => $prestamos->solicitar($this->laura, $datos), AuthorizationException::class);
        $this->falla(fn () => $prestamos->solicitar($this->carlos, ['mantenimiento_id' => null] + $datos), 'mantenimiento_id');
        $this->falla(fn () => $prestamos->solicitar($this->carlos, ['operador_id' => $this->maria->id] + $datos), 'operador_id');
        $this->falla(fn () => $prestamos->solicitar($this->carlos, ['inicio' => '2027-02-20'] + $datos), 'inicio');
        $p = $prestamos->solicitar($this->carlos, $datos);
        $this->assertSame(EstadoPrestamo::Solicitado, $p->estado);
        $this->assertSame($this->datos->id, (int) $p->origen_id);
        // Exclusivo: otro préstamo que se solapa se rechaza, aunque sea a otra infraestructura.
        $this->falla(fn () => $prestamos->solicitar($this->carlos, ['inicio' => '2027-03-05', 'fin' => '2027-03-08'] + $datos), 'operador_id');

        // Solo el origen decide; con tareas pendientes fuera del destino no se autoriza.
        $this->expectExceptionOnce(fn () => $prestamos->decidir($this->carlos, $p, true), AuthorizationException::class);
        $tarea = new TareaTrabajo;
        $tarea->forceFill(['mantenimiento_id' => $this->mantenimientoEn($this->datos, $this->laura)->id, 'descripcion' => 'Revisar rack', 'responsable_id' => $this->pedro->id,
            'fecha_prevista' => '2027-03-02', 'estado' => 'pendiente', 'creado_por_id' => $this->laura->id])->save();
        $this->falla(fn () => $prestamos->decidir($this->laura, $p, true), 'decision');
        $tarea->forceFill(['estado' => 'completada'])->save();
        $prestamos->decidir($this->laura, $p, true);
        $this->assertSame(EstadoPrestamo::Autorizado, $p->fresh()->estado);

        $this->assertSame([$this->datos->id], $this->alcance->deTrabajo($this->pedro), 'Antes del inicio sigue en su base.');
        $this->travelTo(CarbonImmutable::create(2027, 3, 3, 9, 0, 0, Operacion::ZONA));
        $this->assertSame([$this->energia->id], $this->alcance->deTrabajo($this->pedro), 'Durante el préstamo trabaja solo en el destino.');

        // Prórroga: la pide el destino y la autoriza el origen.
        $this->expectExceptionOnce(fn () => $prestamos->solicitarProrroga($this->laura, $p, '2027-03-10', 'Falta terminar'), AuthorizationException::class);
        $prestamos->solicitarProrroga($this->carlos, $p, '2027-03-10', 'Falta cambiar las baterías');
        $this->falla(fn () => $prestamos->solicitarProrroga($this->carlos, $p, '2027-03-12', 'Otra'), 'prorroga_hasta');
        $prestamos->decidirProrroga($this->laura, $p, true);
        $this->assertSame('2027-03-10', $p->fresh()->fin->toDateString());

        $this->travelTo(CarbonImmutable::create(2027, 3, 11, 9, 0, 0, Operacion::ZONA));
        $this->assertSame([$this->datos->id], $this->alcance->deTrabajo($this->pedro), 'Al vencer regresa a su base.');
        $this->assertSame(EstadoPrestamo::Finalizado, $p->fresh()->estadoVisible());
        $this->assertSame(['prestamo.solicitado', 'prestamo.autorizado', 'prestamo.prorroga_solicitada', 'prestamo.prorroga_autorizada'],
            DB::table('eventos_auditoria')->where('accion', 'like', 'prestamo.%')->orderBy('id')->pluck('accion')->all());
    }

    public function test_rechazo_del_prestamo_exige_motivo(): void
    {
        $prestamos = app(GestionPrestamos::class);
        $p = $prestamos->solicitar($this->carlos, ['operador_id' => $this->pedro->id, 'destino_id' => $this->energia->id, 'inicio' => '2027-03-02',
            'fin' => '2027-03-04', 'motivo' => 'Apoyo en mantenimiento', 'mantenimiento_id' => $this->mantenimientoEn($this->energia, $this->carlos)->id]);
        $this->falla(fn () => $prestamos->decidir($this->laura, $p, false, ''), 'motivo_decision');
        $prestamos->decidir($this->laura, $p, false, 'Hay trabajo urgente en el centro de datos.');
        $this->assertSame(EstadoPrestamo::Rechazado, $p->fresh()->estado);
        $this->falla(fn () => $prestamos->decidir($this->laura, $p, true), 'decision');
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
