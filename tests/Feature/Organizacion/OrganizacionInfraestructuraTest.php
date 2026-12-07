<?php

namespace Tests\Feature\Organizacion;

use App\Actions\Mantenimientos\GestionMantenimientos;
use App\Actions\Organizacion\GestionOrganizacion;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Organización (ajuste del asesor): una infraestructura puede tener varios Supervisores con las mismas facultades y un
 * operador puede trabajar en varias infraestructuras. Solo el Administrador asigna; no hay sustituciones ni préstamos.
 */
class OrganizacionInfraestructuraTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $carlos;

    private User $diana;

    private User $pedro;

    private InfraestructuraCritica $datos;

    private InfraestructuraCritica $energia;

    private AlcanceInfraestructura $alcance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->administrador()->create();
        [$this->laura, $this->carlos, $this->diana] = User::factory()->rol('supervisor')->count(3)->create()->all();
        $this->pedro = User::factory()->rol('operador')->create();
        $this->datos = $this->crearInfraestructura($this->laura, ['codigo' => 'CD-01']);
        $this->energia = $this->crearInfraestructura($this->carlos, ['codigo' => 'ELE-01']);
        $this->alcance = app(AlcanceInfraestructura::class);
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

    private function prohibido(callable $accion): void
    {
        try {
            $accion();
            $this->fail('Se esperaba AuthorizationException.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_varios_supervisores_con_las_mismas_facultades(): void
    {
        $org = app(GestionOrganizacion::class);
        $org->asignarSupervisores($this->admin, $this->datos, [$this->laura->id, $this->diana->id]);
        $this->assertSame([$this->datos->id], $this->alcance->gestionadas($this->laura));
        $this->assertSame([$this->datos->id], $this->alcance->gestionadas($this->diana));
        $this->assertSame([$this->energia->id], $this->alcance->gestionadas($this->carlos));
        $this->assertSame([$this->datos->id], $this->alcance->visibles($this->diana));
        $this->assertNull($this->alcance->visibles($this->admin));
        $this->assertEqualsCanonicalizing([$this->laura->id, $this->diana->id], $this->alcance->idsSupervisores($this->datos));
        $this->assertSame([$this->diana->id], $this->alcance->idsSupervisores($this->datos, $this->laura));

        // Un Supervisor puede tener varias infraestructuras.
        $org->asignarSupervisores($this->admin, $this->energia, [$this->carlos->id, $this->diana->id]);
        $this->assertSame([$this->datos->id, $this->energia->id], $this->alcance->gestionadas($this->diana));

        // Ambos programan mantenimientos sobre la infraestructura.
        $activo = $this->crearActivo($this->datos);
        $this->assertTrue($this->laura->can('gestionaActivo', [Mantenimiento::class, $activo]));
        $this->assertTrue($this->diana->can('gestionaActivo', [Mantenimiento::class, $activo]));
        $this->assertFalse($this->carlos->can('gestionaActivo', [Mantenimiento::class, $activo]));

        // Quitarlo le retira las facultades; uno inactivo no gestiona nada.
        $org->asignarSupervisores($this->admin, $this->datos, [$this->laura->id]);
        $this->assertSame([$this->energia->id], $this->alcance->gestionadas($this->diana->fresh()));
        $this->laura->forceFill(['activo' => false])->save();
        $this->assertSame([], $this->alcance->gestionadas($this->laura->fresh()));
        $this->assertSame(3, DB::table('eventos_auditoria')->where('accion', 'infraestructura.supervisores_asignados')->count());
        $this->assertFalse(Schema::hasTable('sustituciones_supervisor'));
        $this->assertFalse(Schema::hasColumn('infraestructuras_criticas', 'supervisor_id'));
    }

    public function test_solo_el_administrador_asigna_y_con_reglas(): void
    {
        $org = app(GestionOrganizacion::class);
        $this->prohibido(fn () => $org->asignarSupervisores($this->laura, $this->energia, [$this->laura->id]));
        $this->prohibido(fn () => $org->asignarInfraestructuras($this->laura, $this->pedro, [$this->datos->id]));
        $this->falla(fn () => $org->asignarSupervisores($this->admin, $this->energia, [$this->pedro->id]), 'supervisores');
        $this->falla(fn () => $org->asignarInfraestructuras($this->admin, $this->laura, [$this->datos->id]), 'infraestructuras');
        $this->falla(fn () => $org->asignarInfraestructuras($this->admin, $this->pedro, [999]), 'infraestructuras');
        $inactivo = User::factory()->rol('supervisor')->create(['activo' => false]);
        $this->falla(fn () => $org->asignarSupervisores($this->admin, $this->energia, [$inactivo->id]), 'supervisores');
    }

    public function test_un_operador_trabaja_en_varias_infraestructuras(): void
    {
        $org = app(GestionOrganizacion::class);
        $org->asignarInfraestructuras($this->admin, $this->pedro, [$this->datos->id, $this->energia->id]);
        $this->assertSame([$this->datos->id, $this->energia->id], $this->alcance->deTrabajo($this->pedro->fresh()));
        $this->assertSame([$this->datos->id, $this->energia->id], $this->alcance->visibles($this->pedro->fresh()));

        $gestion = app(GestionMantenimientos::class);
        $this->assertSame($this->pedro->id, $gestion->operadorApto($this->pedro->id, $this->crearActivo($this->energia))->id);
        $org->asignarInfraestructuras($this->admin, $this->pedro, [$this->energia->id]);
        $this->assertSame([$this->energia->id], $this->alcance->deTrabajo($this->pedro->fresh()));
        $this->falla(fn () => $gestion->operadorApto($this->pedro->id, $this->crearActivo($this->datos)), 'responsable_id');
        $this->pedro->forceFill(['activo' => false])->save();
        $this->assertSame([], $this->alcance->deTrabajo($this->pedro->fresh()));
        $this->assertFalse(Schema::hasTable('prestamos_operador'));
    }
}
