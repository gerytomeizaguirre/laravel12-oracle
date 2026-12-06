<?php

namespace Tests\Feature\Infraestructura;

use App\Models\Activo;
use App\Models\Area;
use App\Models\CatalogoActividad;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\User;
use App\Models\VersionCatalogoActividad;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/** Fase 2 (CRUD de Mantenimientos): elección previa del tipo y edición de la programación mientras está Programado. */
class CrudMantenimientosFase2Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $ajeno;

    private Activo $activo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $otra = Area::factory()->create();
        $elec = $this->proceso(['codigo' => 'ELEC', 'area_id' => $area->id]);
        $hidro = $this->proceso(['codigo' => 'HIDRO', 'area_id' => $otra->id]);
        $tipo = $this->tipo([$elec]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $area->supervisores()->attach($this->supervisor->id);
        $this->operador = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        $this->ajeno = User::factory()->rol('supervisor')->create(['area_id' => $otra->id]);
        $otra->supervisores()->attach($this->ajeno->id);
        $elec->usuarios()->attach($this->supervisor, ['activo' => true]);
        $elec->usuarios()->attach($this->operador, ['activo' => true]);
        $hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
        $infra = new InfraestructuraCritica;
        $infra->forceFill(['codigo' => 'INF-1', 'nombre' => 'Planta', 'area_id' => $area->id, 'criticidad' => 'alta', 'estado' => 'operativa',
            'creado_por_id' => $this->admin->id])->save();
        $this->activo = $this->activo($elec, $tipo, ['codigo' => 'PLT-1', 'infraestructura_id' => $infra->id]);
    }

    private function crear(string $tipo, array $extra = []): Mantenimiento
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), $extra + ['activo_id' => $this->activo->id, 'tipo' => $tipo,
            'nombre' => 'Trabajo '.$tipo, 'periodicidad' => 'mensual', 'fecha_programada' => '2026-03-10'])->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
    }

    public function test_formulario_y_ficha_con_plan_del_catalogo_usan_su_version_actual(): void
    {
        // Con una plantilla activa, la carga de la versión actual (latestOfMany) con columnas sin tabla era ambigua
        // en MySQL y SQLite: el formulario de alta y la ficha respondían 500.
        $plan = new CatalogoActividad;
        $plan->forceFill(['codigo' => 'PM-TAB', 'activo' => true])->save();
        foreach ([1 => 'Revisión de tablero v1', 2 => 'Revisión de tablero v2'] as $numero => $nombre) {
            $version = new VersionCatalogoActividad;
            $version->forceFill(['catalogo_actividad_id' => $plan->id, 'numero' => $numero, 'nombre' => $nombre, 'periodicidad' => 'bajo_demanda',
                'evidencia_requerida' => false])->save();
            $version->criterios()->forceCreate(['orden' => 1, 'descripcion' => 'Ajustar bornes', 'obligatorio' => true]);
        }
        foreach (['preventivo', 'correctivo', 'predictivo'] as $tipo) {
            $this->actingAs($this->supervisor)->get(route('mantenimientos.create', ['tipo' => $tipo]))->assertOk()
                ->assertSee('PM-TAB · Revisión de tablero v2')->assertDontSee('Revisión de tablero v1');
        }
        $m = $this->crear('preventivo', ['catalogo_actividad_id' => $plan->id]);
        $this->assertSame($plan->id, $m->catalogo_actividad_id);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()->assertSee('Revisión de tablero v2');
    }

    public function test_nuevo_mantenimiento_elige_primero_el_tipo(): void
    {
        $this->actingAs($this->supervisor)->get(route('mantenimientos.index'))->assertOk()->assertSee('Nuevo mantenimiento');
        $this->actingAs($this->supervisor)->get(route('mantenimientos.create', ['activo' => $this->activo->id]))->assertOk()
            ->assertSee('data-tipos-mantenimiento', false)->assertSee('Preventivo')->assertSee('Correctivo')->assertSee('Predictivo')
            ->assertSee('La predicción del sistema es solo informativa')->assertDontSee('name="activo_id"', false)
            ->assertSee(e(route('mantenimientos.create', ['tipo' => 'correctivo', 'activo' => $this->activo->id])), false);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.create', ['tipo' => 'preventivo']))->assertOk()
            ->assertSee('data-tipo-elegido="preventivo"', false)->assertSee('name="periodicidad"', false)->assertSee('name="tipo" value="preventivo"', false);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.create', ['tipo' => 'correctivo']))->assertOk()
            ->assertSee('data-tipo-elegido="correctivo"', false)->assertDontSee('name="periodicidad"', false)->assertDontSee('name="fecha_fin_programacion"', false);
        // Un tipo desconocido vuelve a la elección.
        $this->actingAs($this->supervisor)->get(route('mantenimientos.create', ['tipo' => 'otro']))->assertOk()->assertSee('data-tipos-mantenimiento', false);
        foreach ([$this->admin, $this->operador] as $actor) {
            $this->actingAs($actor)->get(route('mantenimientos.create', ['tipo' => 'preventivo']))->assertForbidden();
        }
        $this->assertSame('unica', $this->crear('correctivo')->periodicidad->value);
    }

    public function test_editar_programacion_solo_mientras_esta_programado(): void
    {
        $m = $this->crear('preventivo');
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()->assertSee('data-editar-mantenimiento', false);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.edit', $m))->assertOk()->assertSee('Editar programación');
        $this->actingAs($this->supervisor)->put(route('mantenimientos.update', $m), ['nombre' => 'Preventivo trimestral', 'periodicidad' => 'trimestral',
            'fecha_programada' => '2026-03-15', 'descripcion' => 'Revisión general'])->assertRedirect(route('mantenimientos.show', $m));
        $m->refresh();
        $this->assertSame(['Preventivo trimestral', 'trimestral', '2026-03-15', 'Revisión general'],
            [$m->nombre, $m->periodicidad->value, $m->fecha_programada->format('Y-m-d'), $m->descripcion]);
        $this->assertSame(1, DB::table('eventos_mantenimiento')->where('mantenimiento_id', $m->id)->where('accion', 'mantenimiento.actualizado')->count());
        // El tipo, el activo y el responsable no se cambian desde la edición.
        $this->actingAs($this->supervisor)->put(route('mantenimientos.update', $m), ['nombre' => 'X', 'fecha_programada' => '2026-03-15', 'tipo' => 'correctivo'])
            ->assertSessionHasErrors('tipo');
        foreach ([$this->operador, $this->ajeno, $this->admin] as $actor) {
            $this->actingAs($actor)->put(route('mantenimientos.update', $m), ['nombre' => 'Intento', 'fecha_programada' => '2026-03-15'])->assertForbidden();
        }
        // Una vez iniciada la ejecución ya no se edita la programación.
        $this->actingAs($this->supervisor)->patch(route('mantenimientos.estado', $m), ['estado' => 'aprobado'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->get(route('mantenimientos.edit', $m))->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()->assertDontSee('data-editar-mantenimiento', false);
    }

    public function test_listado_muestra_editar_y_desactivar_con_motivo_cuando_no_aplican(): void
    {
        $m = $this->crear('preventivo');
        $html = $this->actingAs($this->supervisor)->get(route('mantenimientos.index'))->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('mantenimientos.edit', $m).'"', $html);
        $this->assertStringContainsString('aria-label="Desactivar '.$m->codigo.'"', $html);

        $this->actingAs($this->supervisor)->patch(route('mantenimientos.estado', $m), ['estado' => 'aprobado'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $html = $this->actingAs($this->supervisor)->get(route('mantenimientos.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('href="'.route('mantenimientos.edit', $m).'"', $html);
        $this->assertStringContainsString('aria-label="Editar '.$m->codigo.' (no disponible:', $html);
        $this->assertStringContainsString('aria-label="Desactivar '.$m->codigo.' (no disponible:', $html);
        // Sin facultad de gestión no aparecen.
        $this->assertStringNotContainsString('Editar '.$m->codigo, $this->actingAs($this->operador)->get(route('mantenimientos.index'))->getContent());
    }

    public function test_correctivo_editado_sigue_siendo_de_una_sola_vez(): void
    {
        $m = $this->crear('correctivo');
        $this->actingAs($this->supervisor)->put(route('mantenimientos.update', $m), ['nombre' => 'Reparar breaker', 'periodicidad' => 'mensual',
            'fecha_programada' => '2026-03-11', 'fecha_fin_programacion' => '2026-12-31'])->assertSessionHasNoErrors();
        $this->assertSame(['unica', null], [$m->fresh()->periodicidad->value, $m->fresh()->fecha_fin_programacion]);
    }
}
