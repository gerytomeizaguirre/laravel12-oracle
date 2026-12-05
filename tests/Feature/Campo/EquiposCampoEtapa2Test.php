<?php

namespace Tests\Feature\Campo;

use App\Models\Area;
use App\Models\Ausencia;
use App\Models\Cuadrilla;
use App\Models\CuadrillaIntegrante;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Campo\CargaTrabajo;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Equipos de campo, etapa 2 (docs/EQUIPOS_CAMPO_ETAPA2.md): cuadrillas con integrantes y líder, ausencias con
 * privacidad del tipo y carga de trabajo semanal con avisos de sobrecarga y de trabajo durante una ausencia.
 */
class EquiposCampoEtapa2Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $supervisor2;

    private User $operador;

    private User $operador2;

    private User $auditor;

    private User $ajeno;

    private User $operadorB;

    private Area $areaA;

    private Area $areaB;

    private Proceso $elec;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 4, 9, 0, 0, Operacion::ZONA)); // miércoles
        $this->admin = User::factory()->administrador()->create();
        [$this->areaA, $this->areaB] = [Area::factory()->create(['nombre' => 'Área A']), Area::factory()->create(['nombre' => 'Área B'])];
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Eléctrico', 'area_id' => $this->areaA->id]);
        $hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $this->areaB->id]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['name' => 'Laura', 'area_id' => $this->areaA->id]);
        $this->supervisor2 = User::factory()->rol('supervisor')->create(['name' => 'Carlos', 'area_id' => null]);
        $this->areaA->supervisores()->attach([$this->supervisor->id, $this->supervisor2->id]);
        $this->operador = User::factory()->rol('operador')->create(['name' => 'Pedro', 'area_id' => $this->areaA->id]);
        $this->operador2 = User::factory()->rol('operador')->create(['name' => 'María', 'area_id' => $this->areaA->id]);
        $this->auditor = User::factory()->rol('auditor')->create();
        foreach ([$this->supervisor, $this->supervisor2, $this->operador, $this->operador2, $this->auditor] as $u) {
            $this->elec->usuarios()->attach($u, ['activo' => true]);
        }
        $this->ajeno = User::factory()->rol('supervisor')->create(['name' => 'Ajeno', 'area_id' => $this->areaB->id]);
        $this->areaB->supervisores()->attach($this->ajeno->id);
        $this->operadorB = User::factory()->rol('operador')->create(['name' => 'Beto', 'area_id' => $this->areaB->id]);
        foreach ([$this->ajeno, $this->operadorB] as $u) {
            $hidro->usuarios()->attach($u, ['activo' => true]);
        }
    }

    private function cuadrilla(array $cambios = []): Cuadrilla
    {
        $this->actingAs($this->supervisor)->post(route('cuadrillas.store'), $cambios + ['codigo' => 'cua-elec', 'nombre' => 'Cuadrilla eléctrica',
            'area_id' => $this->areaA->id, 'proceso_id' => $this->elec->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

        return Cuadrilla::query()->latest('id')->firstOrFail();
    }

    private function agregar(Cuadrilla $c, User $u, bool $lider = false, ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->supervisor)->post(route('cuadrillas.integrantes.store', $c), array_filter(['user_id' => $u->id, 'lider' => $lider ? '1' : null]));
    }

    private function ausencia(User $persona, string $desde, string $hasta, string $tipo = 'vacaciones', ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->supervisor)->post(route('ausencias.store'), ['user_id' => $persona->id, 'tipo' => $tipo,
            'desde' => $desde, 'hasta' => $hasta, 'token_envio' => (string) Str::uuid()]);
    }

    public function test_cuadrillas_integrantes_lider_y_permisos(): void
    {
        $this->actingAs($this->operador)->get(route('cuadrillas.create'))->assertForbidden();
        $this->actingAs($this->ajeno)->post(route('cuadrillas.store'), ['codigo' => 'X', 'nombre' => 'Ajena', 'area_id' => $this->areaA->id,
            'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('area_id');
        $c = $this->cuadrilla();
        $this->assertSame('CUA-ELEC', $c->codigo);

        $this->agregar($c, $this->operador, true)->assertSessionHasNoErrors();
        $this->agregar($c, $this->operador2)->assertSessionHasNoErrors();
        $this->agregar($c, $this->supervisor2)->assertSessionHasNoErrors(); // supervisa el área aunque no tenga área propia
        // De otra área no; el supervisor ajeno no gestiona.
        $this->agregar($c, $this->operadorB)->assertSessionHasErrors('user_id', null, 'integrante');
        $this->agregar($c, $this->operadorB, false, $this->ajeno)->assertForbidden();

        // Una persona integra una sola cuadrilla a la vez.
        $c2 = $this->cuadrilla(['codigo' => 'CUA-ELEC-2', 'nombre' => 'Segunda']);
        $this->agregar($c2, $this->operador)->assertSessionHasErrors('user_id', null, 'integrante');

        // Un solo líder: designar a María quita a Pedro.
        $maria = CuadrillaIntegrante::query()->where('user_id', $this->operador2->id)->firstOrFail();
        $this->actingAs($this->supervisor)->post(route('cuadrillas.integrantes.lider', $maria))->assertSessionHasNoErrors();
        $this->assertSame([$this->operador2->id], $c->vigentes()->where('lider', true)->pluck('user_id')->all());

        // No se inactiva con integrantes; retirar cierra la pertenencia y libera a la persona.
        $this->actingAs($this->supervisor)->patch(route('cuadrillas.estado', $c), ['activo' => 0])->assertSessionHasErrors('activo');
        $pedro = CuadrillaIntegrante::query()->where('user_id', $this->operador->id)->firstOrFail();
        $this->actingAs($this->supervisor)->post(route('cuadrillas.integrantes.retirar', $pedro))->assertSessionHasNoErrors();
        $this->assertNotNull($pedro->fresh()->hasta);
        $this->agregar($c2, $this->operador)->assertSessionHasNoErrors();
        $this->assertSame(4, CuadrillaIntegrante::query()->count()); // el historial se conserva

        // Visibilidad: el operador ve su cuadrilla; el ajeno y el operador de otra área no.
        $this->actingAs($this->operador)->get(route('cuadrillas.show', $c2))->assertOk();
        $this->actingAs($this->operador)->get(route('cuadrillas.show', $c))->assertForbidden();
        $this->actingAs($this->ajeno)->get(route('cuadrillas.show', $c))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('cuadrillas.index'))->assertOk()->assertSee('CUA-ELEC');
        $this->actingAs($this->admin)->get(route('cuadrillas.show', $c))->assertOk()->assertSee('Integrantes anteriores')->assertDontSee('Designar líder');
        $this->assertDatabaseHas('eventos_auditoria', ['entidad_tipo' => 'cuadrilla', 'accion' => 'cuadrilla.lider_designado']);
    }

    public function test_ausencias_sin_solapes_privacidad_y_anulacion(): void
    {
        $this->ausencia($this->operador, '2026-03-05', '2026-03-06', 'incapacidad')->assertSessionHasNoErrors();
        $this->ausencia($this->operador, '2026-03-06', '2026-03-09')->assertSessionHasErrors('desde', null, 'ausencia');
        $this->ausencia($this->operador, '2026-03-10', '2026-03-09')->assertSessionHasErrors('hasta', null, 'ausencia');
        // Nadie registra su propia ausencia; el operador no registra; un supervisor ajeno tampoco.
        $this->ausencia($this->supervisor, '2026-03-10', '2026-03-10', 'capacitacion', $this->supervisor)->assertSessionHasErrors('user_id', null, 'ausencia');
        $this->ausencia($this->supervisor, '2026-03-10', '2026-03-10', 'capacitacion', $this->supervisor2)->assertSessionHasNoErrors();
        $this->ausencia($this->operador2, '2026-03-10', '2026-03-10', 'permiso', $this->operador)->assertSessionHasErrors('user_id', null, 'ausencia');
        $this->ausencia($this->operador2, '2026-03-10', '2026-03-10', 'permiso', $this->ajeno)->assertSessionHasErrors('user_id', null, 'ausencia');

        // El tipo lo ven la persona y sus supervisores; el Administrador y el Auditor solo el período.
        $this->actingAs($this->supervisor)->get(route('ausencias.index'))->assertOk()->assertSee('Incapacidad');
        $this->actingAs($this->operador)->get(route('ausencias.index'))->assertOk()->assertSee('Incapacidad');
        $this->actingAs($this->admin)->get(route('ausencias.index'))->assertOk()->assertSee('Pedro')->assertDontSee('Incapacidad');
        $this->actingAs($this->auditor)->get(route('ausencias.index'))->assertOk()->assertSee('Pedro')->assertDontSee('Incapacidad');
        $this->actingAs($this->ajeno)->get(route('ausencias.index'))->assertOk()->assertDontSee('Pedro');
        $this->assertDatabaseMissing('eventos_auditoria', ['entidad_tipo' => 'ausencia', 'valores' => 'incapacidad']);

        $a = Ausencia::query()->where('user_id', $this->operador->id)->firstOrFail();
        $this->actingAs($this->operador)->post(route('ausencias.anular', $a), ['motivo_anulacion' => 'Me recuperé antes'])->assertForbidden();
        $this->actingAs($this->supervisor)->post(route('ausencias.anular', $a), ['motivo_anulacion' => 'La incapacidad no fue confirmada'])->assertSessionHasNoErrors();
        $this->assertNotNull($a->fresh()->anulada_at);
        // Anulada, ya no impide registrar en esas fechas.
        $this->ausencia($this->operador, '2026-03-05', '2026-03-05', 'permiso')->assertSessionHasNoErrors();

        // Mi jornada avisa la ausencia de hoy.
        $this->travelTo(CarbonImmutable::create(2026, 3, 5, 8, 0, 0, Operacion::ZONA));
        $this->actingAs($this->operador)->get(route('mi-jornada'))->assertOk()->assertSee('Hoy figuras como ausente');
    }

    public function test_carga_semanal_con_sobrecarga_y_trabajo_en_ausencia(): void
    {
        $c = $this->cuadrilla();
        $this->agregar($c, $this->operador, true);
        $this->agregar($c, $this->operador2);
        $activo = $this->activo($this->elec, $this->tipo([$this->elec]));
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $activo->id, 'tipo' => 'preventivo', 'nombre' => 'Revisión',
            'periodicidad' => 'mensual', 'fecha_programada' => '2026-03-03', 'responsable_id' => $this->operador->id])->assertSessionHasNoErrors();
        $m = Mantenimiento::query()->firstOrFail();
        $tarea = fn (User $u, string $fecha) => (new TareaTrabajo)->forceFill(['mantenimiento_id' => $m->id, 'descripcion' => 'Tarea '.Str::random(4),
            'responsable_id' => $u->id, 'fecha_prevista' => $fecha, 'estado' => 'pendiente', 'creado_por_id' => $this->supervisor->id])->save();
        foreach (range(1, 5) as $i) {
            $tarea($this->operador, '2026-03-05'); // jueves: 5 trabajos > 4 (sobrecarga)
        }
        $tarea($this->operador2, '2026-03-06'); // viernes, durante su ausencia
        $tarea($this->operador2, '2026-03-02'); // lunes, atrasada (hoy es miércoles)
        $this->ausencia($this->operador2, '2026-03-06', '2026-03-06')->assertSessionHasNoErrors();

        $respuesta = $this->actingAs($this->supervisor)->get(route('carga-trabajo', ['semana' => '2026-03-04']))->assertOk()
            ->assertSee('Pedro')->assertSee('María')->assertDontSee('Beto')->assertSee('Vacaciones');
        $html = $respuesta->getContent();
        $this->assertSame(1, substr_count($html, 'data-alerta="sobrecarga"'));
        $this->assertSame(1, substr_count($html, 'data-alerta="ausente_con_trabajo"'));

        $datos = app(CargaTrabajo::class)->semana($this->supervisor, '2026-03-04');
        $pedro = $datos['filas']->first(fn ($f) => $f['persona']->id === $this->operador->id);
        $maria = $datos['filas']->first(fn ($f) => $f['persona']->id === $this->operador2->id);
        $this->assertSame('2026-03-02', $datos['dias'][0]);
        $this->assertSame(6, $pedro['trabajos']); // 5 tareas + el mantenimiento del martes
        $this->assertSame(1, $pedro['dias']['2026-03-03']['trabajos']);
        $this->assertSame(1, $maria['atrasadas']);
        // Cuadrilla: 6 de Pedro + 2 de María (la atrasada del lunes también cae en la semana); 2 avisos.
        $this->assertSame(8, $datos['cuadrillas'][0]['trabajos']);
        $this->assertSame(2, $datos['cuadrillas'][0]['alertas']);

        // Filtro por cuadrilla ajena: se ignora; el supervisor de otra área no ve a este personal; el operador ve su cuadrilla.
        $this->actingAs($this->ajeno)->get(route('carga-trabajo', ['semana' => '2026-03-04', 'cuadrilla_id' => $c->id]))->assertOk()->assertDontSee('Pedro')->assertSee('Beto');
        $this->actingAs($this->operador)->get(route('carga-trabajo', ['semana' => '2026-03-04']))->assertOk()->assertSee('María')->assertDontSee('Laura');
        $this->actingAs($this->admin)->get(route('carga-trabajo', ['semana' => '2026-03-04']))->assertOk()->assertSee('Ausente')->assertDontSee('Vacaciones');
    }
}
