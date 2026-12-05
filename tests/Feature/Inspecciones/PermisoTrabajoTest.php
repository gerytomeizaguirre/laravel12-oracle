<?php

namespace Tests\Feature\Inspecciones;

use App\Actions\Inspecciones\GestionPlantillasInspeccion;
use App\Models\Activo;
use App\Models\Area;
use App\Models\Inspeccion;
use App\Models\Mantenimiento;
use App\Models\PlantillaInspeccion;
use App\Models\Proceso;
use App\Models\User;
use App\Queries\Inspecciones\PermisoTrabajo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Permiso de trabajo (D-36 provisional; docs/PERMISO_TRABAJO.md): una plantilla de inspección del tipo de activo se exige
 * con resultado conforme, vinculada al mantenimiento, antes de iniciarlo o de registrar tiempo en él.
 */
class PermisoTrabajoTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $otro;

    private Proceso $proceso;

    private Activo $equipo;

    private PlantillaInspeccion $plantilla;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $this->proceso = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Eléctrico', 'area_id' => $area->id]);
        $tipo = $this->tipo([$this->proceso], ['codigo' => 'TAB', 'nombre' => 'Tablero eléctrico']);
        $this->equipo = $this->activo($this->proceso, $tipo, ['codigo' => 'TAB-01', 'nombre' => 'Tablero general']);
        $this->supervisor = $this->lectorCon('supervisor', $this->proceso);
        $this->supervisor->forceFill(['area_id' => $area->id])->save();
        $area->supervisores()->attach($this->supervisor->id);
        $this->operador = $this->lectorCon('operador', $this->proceso);
        $this->operador->forceFill(['area_id' => $area->id])->save();
        $this->otro = $this->lectorCon('operador', $this->proceso);
        $this->otro->forceFill(['area_id' => $area->id])->save();
        $this->plantilla = app(GestionPlantillasInspeccion::class)->crear($this->admin, [
            'codigo' => 'PT-TAB', 'tipo_activo_id' => $tipo->id, 'nombre' => 'Permiso de trabajo en tableros', 'instrucciones' => null,
            'preguntas' => [
                ['enunciado' => '¿Se aplicó bloqueo y etiquetado (LOTO)?', 'tipo' => 'si_no', 'valor_esperado' => 'si', 'obligatoria' => true, 'requiere_foto' => false],
                ['enunciado' => '¿Se verificó ausencia de tensión?', 'tipo' => 'si_no', 'valor_esperado' => 'si', 'obligatoria' => true, 'requiere_foto' => false],
            ],
        ]);
    }

    private function mantenimiento(string $tipo = 'correctivo'): Mantenimiento
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $this->equipo->id, 'tipo' => $tipo, 'nombre' => 'Reparar breaker',
            'periodicidad' => 'mensual', 'fecha_programada' => now()->toDateString(), 'responsable_id' => $this->operador->id])->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
    }

    private function permiso(User $actor, Mantenimiento $m, string $loto = 'si')
    {
        $p = $this->plantilla->fresh()->versionVigente()->preguntas->pluck('id', 'orden')->all();

        return $this->actingAs($actor)->post(route('inspecciones.store'), [
            'token_envio' => (string) Str::uuid(), 'version_plantilla_id' => $this->plantilla->fresh()->versionVigente()->id,
            'proceso_id' => $this->proceso->id, 'activo_id' => $this->equipo->id, 'mantenimiento_id' => $m->id,
            'respuestas' => [$p[1] => ['valor' => $loto], $p[2] => ['valor' => 'si']], 'confirmo' => '1',
        ]);
    }

    private function iniciar(User $actor, Mantenimiento $m)
    {
        return $this->actingAs($actor)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_ejecucion']);
    }

    public function test_solo_se_marca_una_plantilla_de_tipo_de_activo_y_lo_hace_quien_la_gestiona(): void
    {
        $this->actingAs($this->supervisor)->patch(route('plantillas-inspeccion.permiso-trabajo', $this->plantilla), ['permiso_trabajo' => 1])->assertForbidden();
        $generica = app(GestionPlantillasInspeccion::class)->crear($this->admin, ['codigo' => 'GEN', 'tipo_activo_id' => null, 'nombre' => 'Genérica', 'instrucciones' => null,
            'preguntas' => [['enunciado' => '¿Ordenado?', 'tipo' => 'si_no', 'valor_esperado' => 'si', 'obligatoria' => true, 'requiere_foto' => false]]]);
        $this->actingAs($this->admin)->patch(route('plantillas-inspeccion.permiso-trabajo', $generica), ['permiso_trabajo' => 1])->assertSessionHasErrors('permiso_trabajo');
        $this->actingAs($this->admin)->patch(route('plantillas-inspeccion.permiso-trabajo', $this->plantilla), ['permiso_trabajo' => 1])->assertSessionHasNoErrors();
        $this->assertTrue($this->plantilla->fresh()->permiso_trabajo);
        $this->actingAs($this->admin)->get(route('plantillas-inspeccion.show', $this->plantilla))->assertOk()->assertSee('data-es-permiso-trabajo', false);
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'plantilla_inspeccion.permiso_trabajo_activado']);
    }

    public function test_sin_permiso_conforme_no_se_inicia_ni_se_registra_tiempo(): void
    {
        $sinExigencia = $this->mantenimiento();
        $this->iniciar($this->operador, $sinExigencia)->assertSessionHasNoErrors(); // aún no hay permiso definido

        $this->actingAs($this->admin)->patch(route('plantillas-inspeccion.permiso-trabajo', $this->plantilla), ['permiso_trabajo' => 1]);
        $m = $this->mantenimiento();
        $this->actingAs($this->operador)->get(route('mantenimientos.show', $m))->assertOk()
            ->assertSee('data-permiso-trabajo="pendiente"', false)->assertSee('Registrar permiso de trabajo');
        $this->iniciar($this->operador, $m)->assertSessionHasErrors('estado');
        $this->assertSame('programado', $m->fresh()->estado->value);
        $this->actingAs($this->operador)->post(route('mi-jornada.iniciar'), ['mantenimiento_id' => (string) $m->id, 'token_envio' => (string) Str::uuid()])
            ->assertSessionHasErrors('trabajo');

        // No conforme: sigue bloqueado.
        $this->permiso($this->operador, $m, 'no')->assertRedirect(route('mantenimientos.show', $m));
        $this->assertSame('no_conforme', Inspeccion::query()->latest('id')->first()->resultado->value);
        $this->assertFalse(PermisoTrabajo::estado($m)['cumple']);
        $this->iniciar($this->operador, $m)->assertSessionHasErrors('estado');

        // Conforme: habilita el inicio.
        $this->permiso($this->operador, $m)->assertSessionHasNoErrors()->assertRedirect(route('mantenimientos.show', $m));
        $this->assertSame((int) $m->id, (int) DB::table('inspecciones_mantenimiento')->where('inspeccion_id', Inspeccion::query()->latest('id')->value('id'))->value('mantenimiento_id'));
        $this->actingAs($this->operador)->get(route('mantenimientos.show', $m))->assertSee('data-permiso-trabajo="conforme"', false);
        $this->iniciar($this->operador, $m)->assertSessionHasNoErrors();
        $this->assertSame('en_ejecucion', $m->fresh()->estado->value);
    }

    public function test_el_vinculo_exige_el_mismo_activo_y_quien_puede_ejecutar(): void
    {
        $this->actingAs($this->admin)->patch(route('plantillas-inspeccion.permiso-trabajo', $this->plantilla), ['permiso_trabajo' => 1]);
        $m = $this->mantenimiento();
        // Un operador que no es responsable del mantenimiento no lo habilita.
        $this->permiso($this->otro, $m)->assertSessionHasErrors('mantenimiento_id');
        $this->assertSame(0, Inspeccion::query()->count());
        // Un permiso conforme de otro mantenimiento no sirve.
        $otro = $this->mantenimiento('preventivo');
        $this->permiso($this->operador, $otro)->assertSessionHasNoErrors();
        $this->assertFalse(PermisoTrabajo::estado($m)['cumple']);
        $this->assertTrue(PermisoTrabajo::estado($otro)['cumple']);
    }
}
