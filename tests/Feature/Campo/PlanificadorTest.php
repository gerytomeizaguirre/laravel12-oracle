<?php

namespace Tests\Feature\Campo;

use App\Models\Area;
use App\Models\Especialidad;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\TareaTrabajo;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Planificador del día y especialidades técnicas (docs/PLANIFICADOR.md): catálogo del Administrador, asignación por el
 * Supervisor de la persona, vista diaria con filtros, reasignación con las rutas y reglas existentes y alcance.
 */
class PlanificadorTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $pedro;

    private User $maria;

    private User $ajeno;

    private Proceso $elec;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2027, 6, 7, 8, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create(['nombre' => 'Área A']);
        $otra = Area::factory()->create(['nombre' => 'Área B']);
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Eléctrico', 'area_id' => $area->id]);
        $hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $otra->id]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['name' => 'Laura', 'area_id' => $area->id]);
        $area->supervisores()->attach($this->supervisor->id);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro', 'area_id' => $area->id]);
        $this->maria = User::factory()->rol('operador')->create(['name' => 'María', 'area_id' => $area->id]);
        foreach ([$this->supervisor, $this->pedro, $this->maria] as $u) {
            $this->elec->usuarios()->attach($u, ['activo' => true]);
        }
        $this->ajeno = User::factory()->rol('supervisor')->create(['name' => 'Ajeno', 'area_id' => $otra->id]);
        $otra->supervisores()->attach($this->ajeno->id);
        $hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
    }

    private function especialidad(string $codigo, string $nombre): Especialidad
    {
        $this->actingAs($this->admin)->post(route('especialidades.store'), ['codigo' => $codigo, 'nombre' => $nombre])->assertSessionHasNoErrors();

        return Especialidad::query()->where('codigo', mb_strtoupper($codigo))->firstOrFail();
    }

    public function test_catalogo_y_asignacion_de_especialidades(): void
    {
        $this->actingAs($this->supervisor)->post(route('especialidades.store'), ['codigo' => 'X', 'nombre' => 'No permitida'])->assertForbidden();
        $elec = $this->especialidad('elec', 'Electricidad');
        $frio = $this->especialidad('FRIO', 'Refrigeración');
        $this->assertSame('ELEC', $elec->codigo);

        $this->actingAs($this->supervisor)->put(route('personal-campo.especialidades', $this->pedro), ['especialidades' => [$elec->id, $frio->id]])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$elec->id, $frio->id], $this->pedro->especialidades()->pluck('especialidades.id')->all());
        $this->actingAs($this->supervisor)->put(route('personal-campo.especialidades', $this->supervisor), ['especialidades' => [$elec->id]])->assertForbidden();
        $this->actingAs($this->pedro)->put(route('personal-campo.especialidades', $this->maria), ['especialidades' => [$elec->id]])->assertForbidden();
        $this->actingAs($this->ajeno)->put(route('personal-campo.especialidades', $this->maria), ['especialidades' => [$elec->id]])->assertForbidden();

        // Desactivada: no se asigna, pero se conserva en quien ya la tenía.
        $this->actingAs($this->admin)->patch(route('especialidades.estado', $frio), ['activo' => 0]);
        $this->actingAs($this->supervisor)->put(route('personal-campo.especialidades', $this->maria), ['especialidades' => [$frio->id]])
            ->assertSessionHasErrors('especialidades', null, 'persona-'.$this->maria->id);
        $this->actingAs($this->supervisor)->put(route('personal-campo.especialidades', $this->pedro), ['especialidades' => [$elec->id]])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$elec->id, $frio->id], $this->pedro->especialidades()->pluck('especialidades.id')->all());
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'usuario.especialidades_actualizadas']);
        $this->actingAs($this->supervisor)->get(route('personal-campo.index'))->assertOk()->assertSee('Electricidad');
    }

    public function test_planificador_diario_filtros_y_reasignacion(): void
    {
        $elec = $this->especialidad('ELEC', 'Electricidad');
        $this->actingAs($this->supervisor)->put(route('personal-campo.especialidades', $this->pedro), ['especialidades' => [$elec->id]]);
        $activo = $this->activo($this->elec, $this->tipo([$this->elec]), ['codigo' => 'TAB-01', 'nombre' => 'Tablero']);
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $activo->id, 'tipo' => 'preventivo', 'nombre' => 'Revisión del tablero',
            'periodicidad' => 'mensual', 'fecha_programada' => '2027-06-07', 'responsable_id' => $this->pedro->id])->assertSessionHasNoErrors();
        $m = Mantenimiento::query()->firstOrFail();
        (new TareaTrabajo)->forceFill(['mantenimiento_id' => $m->id, 'descripcion' => 'Ajustar bornes', 'responsable_id' => $this->maria->id,
            'fecha_prevista' => '2027-06-07', 'estado' => 'pendiente', 'creado_por_id' => $this->supervisor->id])->save();

        $html = $this->actingAs($this->supervisor)->get(route('planificador', ['fecha' => '2027-06-07']))->assertOk()
            ->assertSee('Revisión del tablero')->assertSee('Ajustar bornes')->assertDontSee('Ajeno')->getContent();
        $this->assertSame(2, substr_count($html, 'data-arrastrable'));
        $this->actingAs($this->supervisor)->get(route('planificador', ['fecha' => '2027-06-07', 'especialidad_id' => $elec->id]))->assertOk()
            ->assertSee('Revisión del tablero')->assertDontSee('Ajustar bornes');
        $this->actingAs($this->pedro)->get(route('planificador', ['fecha' => '2027-06-07']))->assertOk()->assertDontSee('data-arrastrable', false);
        $this->actingAs($this->ajeno)->get(route('planificador', ['fecha' => '2027-06-07']))->assertOk()->assertDontSee('Revisión del tablero');

        // Reasignar con la ruta existente (la misma que usa el arrastre) vuelve al planificador.
        $this->actingAs($this->supervisor)->from(route('planificador', ['fecha' => '2027-06-07']))
            ->patch(route('mantenimientos.responsable', $m), ['responsable_id' => $this->maria->id])
            ->assertRedirect(route('planificador', ['fecha' => '2027-06-07']));
        $this->assertSame($this->maria->id, (int) $m->fresh()->responsable_id);
        $this->actingAs($this->pedro)->patch(route('mantenimientos.responsable', $m), ['responsable_id' => $this->pedro->id])->assertForbidden();

        // Ausente con trabajo: aviso para reasignar.
        $this->actingAs($this->supervisor)->post(route('ausencias.store'), ['user_id' => $this->maria->id, 'tipo' => 'permiso', 'desde' => '2027-06-07',
            'hasta' => '2027-06-07', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->get(route('planificador', ['fecha' => '2027-06-07']))->assertSee('data-alerta-ausencia', false)->assertSee('Permiso');
        $this->actingAs($this->supervisor)->get(route('carga-trabajo', ['semana' => '2027-06-07', 'especialidad_id' => $elec->id]))->assertOk()
            ->assertSee('Pedro')->assertDontSee('María');
        $this->assertSame(1, DB::table('especialidad_usuario')->count());
    }
}
