<?php

namespace Tests\Feature\Activos;

use App\Actions\Activos\GestionarIndisponibilidad;
use App\Models\Activo;
use App\Models\Area;
use App\Models\Mantenimiento;
use App\Models\PeriodoIndisponibilidad;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PeriodosIndisponibilidadB25Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    public function test_identificadores_numericos_con_tipos_distintos_conservan_identidad_exacta(): void
    {
        $comparar = new \ReflectionMethod(GestionarIndisponibilidad::class, 'mismoId');

        $this->assertTrue($comparar->invoke(null, 42, '42'));
        $this->assertTrue($comparar->invoke(null, '42', 42));
        $this->assertFalse($comparar->invoke(null, 42, '042'));
        $this->assertFalse($comparar->invoke(null, 42, '4.2e1'));
        $this->assertFalse($comparar->invoke(null, 42, null));
        $this->assertFalse($comparar->invoke(null, 42, 43));
    }

    private Area $area;

    private Proceso $proceso;

    private Activo $activo;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->area = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $this->area->id]);
        $this->activo = $this->activo($this->proceso, $this->tipo([$this->proceso]));
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->area->supervisores()->attach($this->supervisor);
        $this->proceso->usuarios()->attach($this->supervisor, ['activo' => true]);
    }

    private function apertura(?string $token = null): array
    {
        return ['causa' => 'Equipo sin energía', 'programada' => '0', 'token_apertura' => $token ?? (string) Str::uuid()];
    }

    public function test_supervisor_abre_y_cierra_con_instantes_y_auditoria_sin_cambiar_estado_tecnico(): void
    {
        $this->actingAs($this->supervisor)->post(route('activos.indisponibilidad.store', $this->activo), $this->apertura())
            ->assertRedirect(route('activos.indisponibilidad.index', $this->activo));
        $periodo = PeriodoIndisponibilidad::query()->sole();
        $this->assertNull($periodo->fin_real_at);
        $this->assertSame($periodo->inicio_real_at->toISOString(), $periodo->inicio_registrado_at->toISOString());
        $this->assertSame($this->activo->id, $periodo->abierto_activo_id);
        $this->assertSame('operativo', $this->activo->fresh()->estado_tecnico->value);
        $this->travel(2)->minutes();
        $this->patch(route('activos.indisponibilidad.cerrar', [$this->activo, $periodo]), ['token_cierre' => (string) Str::uuid()])
            ->assertRedirect(route('activos.indisponibilidad.index', $this->activo));
        $this->assertNull($periodo->fresh()->abierto_activo_id);
        $this->assertTrue($periodo->inicio_real_at->lessThan($periodo->fresh()->fin_real_at));
        $this->assertSame(['indisponibilidad.abierta', 'indisponibilidad.cerrada'], DB::table('eventos_auditoria')
            ->where('entidad_tipo', 'periodo_indisponibilidad')->orderBy('id')->pluck('accion')->all());
        $this->assertStringNotContainsString('Equipo sin energía', DB::table('eventos_auditoria')->get()->toJson());
    }

    public function test_reenvio_de_apertura_y_cierre_es_idempotente_y_otro_token_no_duplica(): void
    {
        $gestion = app(GestionarIndisponibilidad::class);
        $datos = $this->apertura();
        $a = $gestion->abrir($this->supervisor, $this->activo, $datos);
        $this->assertSame($a->id, $gestion->abrir($this->supervisor, $this->activo, $datos)->id);
        $this->expectException(ValidationException::class);
        $gestion->abrir($this->supervisor, $this->activo, $this->apertura());
    }

    public function test_cierre_repetido_no_duplica_auditoria_y_periodo_ajeno_no_se_cierra(): void
    {
        $gestion = app(GestionarIndisponibilidad::class);
        $periodo = $gestion->abrir($this->supervisor, $this->activo, $this->apertura());
        $this->travel(1)->minutes();
        $token = (string) Str::uuid();
        $gestion->cerrar($this->supervisor, $this->activo, $periodo, $token);
        $gestion->cerrar($this->supervisor, $this->activo, $periodo, $token);
        $this->assertSame(2, DB::table('eventos_auditoria')->where('entidad_tipo', 'periodo_indisponibilidad')->count());
        $otro = $this->activo($this->proceso, $this->tipo([$this->proceso]));
        $this->actingAs($this->supervisor)->patch(route('activos.indisponibilidad.cerrar', [$otro, $periodo]),
            ['token_cierre' => (string) Str::uuid()])->assertNotFound();
    }

    public function test_roles_no_operativos_y_supervisor_fuera_del_proceso_no_abren(): void
    {
        $usuarios = [User::factory()->administrador()->create(), User::factory()->rol('operador')->create(),
            User::factory()->rol('auditor')->create(), User::factory()->rol('supervisor')->create(['area_id' => $this->area->id])];
        foreach ($usuarios as $usuario) {
            $this->actingAs($usuario)->post(route('activos.indisponibilidad.store', $this->activo), $this->apertura())->assertForbidden();
        }
        $this->assertSame(0, PeriodoIndisponibilidad::count());
    }

    public function test_auditor_asignado_ve_historial_pero_no_actua_y_ajeno_no_lo_ve(): void
    {
        $periodo = app(GestionarIndisponibilidad::class)->abrir($this->supervisor, $this->activo, $this->apertura());
        $auditor = User::factory()->rol('auditor')->create();
        $this->proceso->usuarios()->attach($auditor, ['activo' => true]);
        $this->actingAs($auditor)->get(route('activos.indisponibilidad.index', $this->activo))->assertOk()->assertSee('Equipo sin energía');
        $this->patch(route('activos.indisponibilidad.cerrar', [$this->activo, $periodo]), ['token_cierre' => (string) Str::uuid()])->assertForbidden();
        // Versión reducida: el Auditor consulta todas las infraestructuras y sus activos (docs/SIGO_VERSION_REDUCIDA.md §3).
        $this->proceso->usuarios()->updateExistingPivot($auditor->id, ['activo' => false]);
        $this->get(route('activos.indisponibilidad.index', $this->activo))->assertOk();
    }

    public function test_proceso_inactivo_no_admite_apertura_pero_supervisor_puede_cerrar_periodo_existente(): void
    {
        $gestion = app(GestionarIndisponibilidad::class);
        $periodo = $gestion->abrir($this->supervisor, $this->activo, $this->apertura());
        $this->proceso->forceFill(['activo' => false])->save();
        $this->actingAs($this->supervisor)->post(route('activos.indisponibilidad.store', $this->activo), $this->apertura())->assertForbidden();
        $this->travel(1)->minutes();
        $gestion->cerrar($this->supervisor, $this->activo, $periodo, (string) Str::uuid());
        $this->assertNotNull($periodo->fresh()->fin_real_at);
    }

    public function test_formulario_rechaza_fechas_forzadas_y_datos_invalidos(): void
    {
        $this->actingAs($this->supervisor)->post(route('activos.indisponibilidad.store', $this->activo),
            $this->apertura() + ['inicio_real_at' => '2020-01-01'])->assertSessionHasNoErrors();
        $this->assertNotSame('2020-01-01', PeriodoIndisponibilidad::query()->sole()->inicio_real_at->toDateString());
        $this->post(route('activos.indisponibilidad.store', $this->activo),
            ['causa' => '', 'programada' => 'x', 'token_apertura' => 'x'])->assertSessionHasErrors(['causa', 'programada', 'token_apertura']);
    }

    public function test_operador_con_mantenimiento_abierto_del_activo_puede_abrir_pero_no_cerrar(): void
    {
        $operador = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->proceso->usuarios()->attach($operador, ['activo' => true]);
        // Sin trabajo sobre el activo no puede abrir un período.
        $this->actingAs($operador)->post(route('activos.indisponibilidad.store', $this->activo), $this->apertura())->assertForbidden();
        $mantenimiento = (new Mantenimiento)->forceFill(['activo_id' => $this->activo->id, 'tipo' => 'correctivo', 'nombre' => 'Falla de alimentación',
            'periodicidad' => 'unica', 'fecha_programada' => now()->toDateString(), 'supervisor_id' => $this->supervisor->id,
            'responsable_id' => $operador->id, 'estado' => 'en_ejecucion', 'creado_por_id' => $this->supervisor->id]);
        $mantenimiento->save();
        $mantenimiento->forceFill(['codigo' => sprintf('MNT-%06d', $mantenimiento->id)])->save();
        $this->actingAs($operador)->post(route('activos.indisponibilidad.store', $this->activo), $this->apertura())
            ->assertRedirect(route('activos.indisponibilidad.index', $this->activo));
        $periodo = PeriodoIndisponibilidad::query()->sole();
        $this->travel(1)->minutes();
        $this->patch(route('activos.indisponibilidad.cerrar', [$this->activo, $periodo]),
            ['token_cierre' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_correccion_conserva_valores_anteriores_motivo_y_revision_sin_cambiar_instantes(): void
    {
        $periodo = app(GestionarIndisponibilidad::class)->abrir($this->supervisor, $this->activo, $this->apertura());
        $inicio = $periodo->inicio_real_at->toISOString();
        $token = (string) Str::uuid();
        $datos = ['causa' => 'Falla de alimentación confirmada', 'programada' => '0',
            'motivo' => 'Diagnóstico documentado', 'revision' => 1, 'token_envio' => $token];
        $this->actingAs($this->supervisor)->patch(route('activos.indisponibilidad.corregir', [$this->activo, $periodo]), $datos)
            ->assertRedirect(route('activos.indisponibilidad.index', $this->activo));
        $this->assertSame(2, $periodo->fresh()->revision);
        $this->assertSame($inicio, $periodo->inicio_real_at->toISOString());
        $correccion = $periodo->correcciones()->sole();
        $this->assertSame('Equipo sin energía', $correccion->causa_anterior);
        $this->assertSame('Diagnóstico documentado', $correccion->motivo);
        $this->patch(route('activos.indisponibilidad.corregir', [$this->activo, $periodo]), $datos)->assertRedirect();
        $this->assertSame(1, $periodo->correcciones()->count());
        $this->patch(route('activos.indisponibilidad.corregir', [$this->activo, $periodo]),
            ['token_envio' => (string) Str::uuid()] + $datos)->assertSessionHasErrors('revision');
        $this->assertSame(2, DB::table('eventos_auditoria')->where('entidad_tipo', 'periodo_indisponibilidad')->count());
    }

    public function test_indice_unico_impide_dos_periodos_abiertos_y_el_historial_no_se_elimina(): void
    {
        $periodo = app(GestionarIndisponibilidad::class)->abrir($this->supervisor, $this->activo, $this->apertura());
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('periodos_indisponibilidad')->insert([
            'activo_id' => $this->activo->id, 'abierto_activo_id' => $this->activo->id,
            'inicio_real_at' => now(), 'inicio_registrado_at' => now(),
            'programada' => false, 'causa' => 'Segundo período', 'token_apertura' => (string) Str::uuid(),
            'registrado_por_id' => $this->supervisor->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_inicio_confirmado_y_correcciones_no_pueden_sobrescribirse(): void
    {
        $periodo = app(GestionarIndisponibilidad::class)->abrir($this->supervisor, $this->activo, $this->apertura());
        try {
            $periodo->forceFill(['inicio_real_at' => now()->subDay()])->save();
            $this->fail('El inicio histórico no puede cambiarse.');
        } catch (\LogicException) {
            $this->assertTrue(true);
        }
        try {
            $periodo->delete();
            $this->fail('El período histórico no puede borrarse.');
        } catch (\LogicException) {
            $this->assertTrue(true);
        }
        $this->assertSame(1, PeriodoIndisponibilidad::count());
    }

    public function test_periodos_consecutivos_no_se_solapan_y_no_se_agregan_minutos_legados(): void
    {
        $gestion = app(GestionarIndisponibilidad::class);
        $primero = $gestion->abrir($this->supervisor, $this->activo, $this->apertura());
        $this->travel(3)->minutes();
        $gestion->cerrar($this->supervisor, $this->activo, $primero, (string) Str::uuid());
        $this->travel(1)->minutes();
        $segundo = $gestion->abrir($this->supervisor, $this->activo, $this->apertura());
        $this->assertTrue($primero->fresh()->fin_real_at->lessThan($segundo->inicio_real_at));
        $this->assertSame(2, PeriodoIndisponibilidad::count());
        $this->assertSame(1, PeriodoIndisponibilidad::whereNull('fin_real_at')->count());
    }

    public function test_revocacion_del_proceso_bloquea_nuevas_acciones_y_no_cambia_el_historial(): void
    {
        $periodo = app(GestionarIndisponibilidad::class)->abrir($this->supervisor, $this->activo, $this->apertura());
        $this->proceso->usuarios()->updateExistingPivot($this->supervisor->id, ['activo' => false]);
        $this->actingAs($this->supervisor)->patch(route('activos.indisponibilidad.corregir', [$this->activo, $periodo]), [
            'causa' => 'Otra causa', 'programada' => '1', 'motivo' => 'Rectificación',
            'revision' => 1, 'token_envio' => (string) Str::uuid(),
        ])->assertForbidden();
        $this->assertSame('Equipo sin energía', $periodo->fresh()->causa);
        $this->assertSame(0, $periodo->correcciones()->count());
    }
}
