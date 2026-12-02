<?php

namespace Tests\Feature\Mantenimiento;

use App\Actions\Activos\GestionarIndisponibilidad;
use App\Enums\EstadoOperacion;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\Area;
use App\Models\IntervencionMantenimiento;
use App\Models\Operacion;
use App\Models\PeriodoIndisponibilidad;
use App\Models\Proceso;
use App\Models\RevisionIntervencion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * B-26 (D-03 §2.5, A-08): la intervención M6.3 se vincula al período B-25 de su activo, sin tiempo manual nuevo.
 * Línea de tiempo (hora de Tegucigalpa, 1/3/2027): período de la bomba 08:00–09:40; intervención 08:30–09:15;
 * período posterior 10:00–10:30; período del compresor (otro activo) 08:10–09:00.
 */
class IntervencionPeriodoB26Test extends TestCase
{
    use ConAutorizacionTecnica, ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $pedro;

    private User $marta;

    private User $ana;

    private Area $area;

    private Proceso $proceso;

    private Activo $bomba;

    private Activo $compresor;

    private Operacion $orden;

    private PeriodoIndisponibilidad $periodo;

    private PeriodoIndisponibilidad $posterior;

    private PeriodoIndisponibilidad $ajeno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo($this->hora(8, 0));
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $this->area->id]);
        $tipo = $this->tipo([$this->proceso]);
        $this->bomba = $this->activo($this->proceso, $tipo, ['codigo' => 'BOM-01', 'nombre' => 'Bomba principal']);
        $this->compresor = $this->activo($this->proceso, $tipo, ['codigo' => 'CMP-01', 'nombre' => 'Compresor']);
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $this->area->id]);
        $this->area->supervisores()->attach($this->laura->id);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->marta = User::factory()->rol('operador')->create(['name' => 'Marta Díaz', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->laura, $this->pedro, $this->marta, $this->ana] as $persona) {
            $this->proceso->usuarios()->attach($persona, ['activo' => true]);
        }

        $gestion = app(GestionarIndisponibilidad::class);
        $this->periodo = $gestion->abrir($this->laura, $this->bomba, $this->apertura('Bomba detenida por fuga en el sello'));
        $this->travelTo($this->hora(8, 10));
        $this->ajeno = $gestion->abrir($this->laura, $this->compresor, $this->apertura('Compresor sin presión'));
        $this->travelTo($this->hora(9, 0));
        $gestion->cerrar($this->laura, $this->compresor, $this->ajeno, (string) Str::uuid());
        $this->travelTo($this->hora(9, 40));
        $gestion->cerrar($this->laura, $this->bomba, $this->periodo, (string) Str::uuid());
        $this->travelTo($this->hora(10, 0));
        $this->posterior = $gestion->abrir($this->laura, $this->bomba, $this->apertura('Parada para inspección'));
        $this->travelTo($this->hora(10, 30));
        $gestion->cerrar($this->laura, $this->bomba, $this->posterior, (string) Str::uuid());

        $this->orden = $this->ordenEnEjecucion($this->bomba, $this->pedro);
        $this->travelTo($this->hora(12, 0));
    }

    private function hora(int $h, int $m): CarbonImmutable
    {
        return CarbonImmutable::create(2027, 3, 1, $h, $m, 0, Operacion::ZONA);
    }

    private function apertura(string $causa): array
    {
        return ['causa' => $causa, 'programada' => '0', 'token_apertura' => (string) Str::uuid()];
    }

    private function ordenEnEjecucion(Activo $activo, User $operador, ?Proceso $proceso = null, ?Area $area = null): Operacion
    {
        $orden = Operacion::factory()->en($area ?? $this->area, $this->laura)->create([
            'proceso_id' => ($proceso ?? $this->proceso)->id, 'activo_id' => $activo->id]);
        Actividad::factory()->en($orden, $operador)->create();
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();

        return $orden->fresh();
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'tipo' => 'correctiva', 'resultado' => 'resuelta', 'ejecutor_id' => $this->pedro->id,
            'inicio_real' => '2027-03-01T08:30', 'fin_real' => '2027-03-01T09:15',
            'diagnostico' => 'Sello mecánico con desgaste en la cara rotativa.', 'trabajo_realizado' => 'Cambio del sello y purga de la línea.',
            'observaciones' => '', 'recomendaciones' => '',
        ];
    }

    private function registrar(User $actor, array $cambios = [], ?Operacion $orden = null): TestResponse
    {
        return $this->actingAs($actor)->post(route('operaciones.intervencion.store', $orden ?? $this->orden), $this->datos($cambios));
    }

    private function corregir(User $actor, array $cambios): TestResponse
    {
        $actual = $this->orden->intervencion()->firstOrFail();

        return $this->actingAs($actor)->put(route('operaciones.intervencion.update', $this->orden), $this->datos($cambios + [
            'revision' => $actual->revision, 'motivo' => 'Corrección documentada tras revisar el parte de trabajo.']));
    }

    /** Instantes de los períodos tal como se guardaron: B-26 nunca los modifica. */
    private function instantes(): array
    {
        return DB::table('periodos_indisponibilidad')->orderBy('id')
            ->get(['id', 'inicio_real_at', 'inicio_registrado_at', 'fin_real_at', 'fin_registrado_at', 'revision', 'causa'])->toArray();
    }

    public function test_vincula_el_periodo_coincidente_del_mismo_activo_con_revision_auditoria_y_fichas(): void
    {
        $antes = $this->instantes();
        $this->actingAs($this->pedro)->get(route('operaciones.intervencion.create', $this->orden))->assertOk()
            ->assertSee('data-periodo-indisponibilidad', false)->assertSee('Bomba detenida por fuga en el sello')
            ->assertDontSee('Compresor sin presión')->assertDontSee('name="indisponibilidad_minutos"', false);
        $this->registrar($this->pedro, ['periodo_indisponibilidad_id' => $this->periodo->id])->assertSessionHasNoErrors()
            ->assertRedirect(route('operaciones.show', $this->orden).'#intervencion');

        $intervencion = IntervencionMantenimiento::query()->sole();
        $this->assertSame([$this->periodo->id, null], [(int) $intervencion->periodo_indisponibilidad_id, $intervencion->indisponibilidad_minutos]);
        $this->assertSame($this->periodo->id, (int) RevisionIntervencion::query()->sole()->periodo_indisponibilidad_id);
        $this->assertSame([$intervencion->id], $this->periodo->intervenciones()->pluck('id')->all());
        // Los instantes, la causa y la revisión de los períodos no cambian.
        $this->assertEquals($antes, $this->instantes());
        $this->assertSame(100, $this->periodo->fresh()->duracionMinutos());

        // Bitácora: solo el identificador del período (sin causa ni textos).
        $evento = DB::table('eventos_auditoria')->where('accion', 'operacion.intervencion_registrada')->sole();
        $valores = json_decode((string) $evento->valores, true);
        $this->assertSame(['antes' => null, 'despues' => $this->periodo->id], $valores['periodo_indisponibilidad_id']);
        $this->assertStringNotContainsString('fuga en el sello', (string) $evento->valores);

        // Fichas: la orden muestra el período; el activo, la orden vinculada al período.
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->orden))->assertOk()
            ->assertSee('data-indisponibilidad-intervencion', false)->assertSee('Período del 01/03/2027 08:00 al 01/03/2027 09:40')
            ->assertSee('Duración: 1 h 40 min');
        $this->actingAs($this->ana)->get(route('activos.indisponibilidad.index', $this->bomba))->assertOk()
            ->assertSee('data-intervenciones-periodo="'.$this->periodo->id.'"', false)->assertSee($this->orden->codigo);

        // Reenvío: una intervención por orden; no se duplica el vínculo.
        $this->registrar($this->pedro, ['periodo_indisponibilidad_id' => $this->periodo->id])->assertSessionHasErrors('intervencion');
        $this->assertSame(1, IntervencionMantenimiento::query()->count());
    }

    public function test_rechaza_periodo_de_otro_activo_inexistente_o_sin_coincidencia_temporal(): void
    {
        $this->registrar($this->pedro, ['periodo_indisponibilidad_id' => $this->ajeno->id])
            ->assertSessionHasErrors(['periodo_indisponibilidad_id' => 'El período indicado no pertenece al activo intervenido.']);
        // Un id inexistente recibe el mismo mensaje: no revela si el período existe en otro activo.
        $this->registrar($this->pedro, ['periodo_indisponibilidad_id' => 999999])
            ->assertSessionHasErrors(['periodo_indisponibilidad_id' => 'El período indicado no pertenece al activo intervenido.']);
        // Período que empieza después de que termina el trabajo.
        $this->registrar($this->pedro, ['periodo_indisponibilidad_id' => $this->posterior->id])->assertSessionHasErrors('periodo_indisponibilidad_id');
        // Trabajo que empieza después de que el período terminó (09:40).
        $this->registrar($this->pedro, ['periodo_indisponibilidad_id' => $this->periodo->id,
            'inicio_real' => '2027-03-01T09:45', 'fin_real' => '2027-03-01T09:50'])->assertSessionHasErrors('periodo_indisponibilidad_id');
        $this->registrar($this->pedro, ['periodo_indisponibilidad_id' => 'x'])->assertSessionHasErrors('periodo_indisponibilidad_id');
        $this->assertSame(0, IntervencionMantenimiento::query()->count());

        // Bordes: un trabajo que termina en el instante de inicio del período coincide con él.
        $this->registrar($this->pedro, ['periodo_indisponibilidad_id' => $this->periodo->id,
            'inicio_real' => '2027-03-01T07:30', 'fin_real' => '2027-03-01T08:00'])->assertSessionHasNoErrors();
        $this->assertSame($this->periodo->id, (int) IntervencionMantenimiento::query()->sole()->periodo_indisponibilidad_id);
    }

    public function test_periodo_abierto_se_vincula_y_su_cierre_posterior_no_altera_la_intervencion(): void
    {
        $abierto = app(GestionarIndisponibilidad::class)->abrir($this->laura, $this->bomba, $this->apertura('Vibración anormal'));
        $this->travelTo($this->hora(13, 0));
        $this->registrar($this->pedro, ['periodo_indisponibilidad_id' => $abierto->id,
            'inicio_real' => '2027-03-01T12:10', 'fin_real' => '2027-03-01T12:50'])->assertSessionHasNoErrors();
        $intervencion = IntervencionMantenimiento::query()->sole();
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->orden))->assertOk()->assertSee('(abierto)')->assertSee('Sin restablecer todavía');

        // El cierre y la corrección B-25 siguen sus reglas: el Operador no cierra; el Supervisor sí.
        $this->actingAs($this->pedro)->patch(route('activos.indisponibilidad.cerrar', [$this->bomba, $abierto]),
            ['token_cierre' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->laura)->patch(route('activos.indisponibilidad.cerrar', [$this->bomba, $abierto]),
            ['token_cierre' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('activos.indisponibilidad.corregir', [$this->bomba, $abierto]), [
            'causa' => 'Vibración por desalineación', 'programada' => '0', 'motivo' => 'Diagnóstico confirmado en sitio.',
            'revision' => 1, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame([$abierto->id, 1, null], [(int) $intervencion->fresh()->periodo_indisponibilidad_id,
            $intervencion->fresh()->revision, $intervencion->fresh()->indisponibilidad_minutos]);
        $this->assertSame(60, $abierto->fresh()->duracionMinutos());
        // La intervención no abre ni cierra períodos ni cambia el estado técnico.
        $this->assertSame([4, 0, 'operativo'], [PeriodoIndisponibilidad::query()->count(),
            PeriodoIndisponibilidad::query()->whereNull('fin_real_at')->count(), $this->bomba->fresh()->estado_tecnico->value]);
    }

    public function test_minutos_manuales_nuevos_se_rechazan_y_los_legados_se_conservan_sin_vincularse(): void
    {
        $this->registrar($this->pedro, ['indisponibilidad_minutos' => '45'])->assertSessionHasErrors(['indisponibilidad_minutos']);
        $this->registrar($this->pedro, ['indisponibilidad_minutos' => '0'])->assertSessionHasErrors(['indisponibilidad_minutos']);
        $this->assertSame(0, IntervencionMantenimiento::query()->count());

        // Intervención anterior a B-26 con 180 minutos declarados (dato legado).
        $this->registrar($this->pedro)->assertSessionHasNoErrors();
        $intervencion = IntervencionMantenimiento::query()->sole();
        DB::table('intervenciones_mantenimiento')->where('id', $intervencion->id)->update(['indisponibilidad_minutos' => 180]);

        $this->actingAs($this->pedro)->get(route('operaciones.intervencion.edit', $this->orden))->assertOk()
            ->assertSee('Indisponibilidad (dato legado)')->assertSee('180 min declarados con las reglas anteriores')
            ->assertDontSee('name="periodo_indisponibilidad_id"', false);
        // Una corrección conserva los minutos legados aunque no se envíen…
        $this->corregir($this->pedro, ['diagnostico' => 'Sello mecánico con desgaste y eje rayado.'])->assertSessionHasNoErrors();
        $this->assertSame([180, 2, 180], [$intervencion->fresh()->indisponibilidad_minutos, $intervencion->fresh()->revision,
            RevisionIntervencion::query()->where('numero', 2)->sole()->indisponibilidad_minutos]);
        // …no admite sobrescribirlos ni vincular un período (no se convierten ni se suman).
        $this->corregir($this->pedro, ['indisponibilidad_minutos' => '30'])->assertSessionHasErrors('indisponibilidad_minutos');
        $this->corregir($this->pedro, ['periodo_indisponibilidad_id' => $this->periodo->id])->assertSessionHasErrors('periodo_indisponibilidad_id');
        $this->assertSame([180, null, 2], [$intervencion->fresh()->indisponibilidad_minutos, $intervencion->fresh()->periodo_indisponibilidad_id,
            $intervencion->fresh()->revision]);
        // La guarda del modelo impide ambas fuentes a la vez.
        $this->expectException(LogicException::class);
        $intervencion->fresh()->forceFill(['periodo_indisponibilidad_id' => $this->periodo->id])->save();
    }

    public function test_correccion_cambia_o_retira_el_vinculo_con_revision_y_bitacora(): void
    {
        $this->registrar($this->pedro, ['periodo_indisponibilidad_id' => $this->periodo->id])->assertSessionHasNoErrors();
        $this->corregir($this->pedro, ['periodo_indisponibilidad_id' => ''])->assertSessionHasNoErrors();
        $intervencion = IntervencionMantenimiento::query()->sole();
        $this->assertSame([null, 2], [$intervencion->periodo_indisponibilidad_id, $intervencion->revision]);
        $revision = RevisionIntervencion::query()->where('numero', 2)->sole();
        $this->assertSame(['periodo_indisponibilidad_id'], $revision->campos);
        $this->assertSame($this->periodo->id, (int) RevisionIntervencion::query()->where('numero', 1)->sole()->periodo_indisponibilidad_id);
        $evento = DB::table('eventos_auditoria')->where('accion', 'operacion.intervencion_corregida')->sole();
        $this->assertSame(['antes' => $this->periodo->id, 'despues' => null], json_decode((string) $evento->valores, true)['periodo_indisponibilidad_id']);
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->orden))->assertOk()
            ->assertSee('Sin período vinculado')->assertSee('Campos corregidos: período de indisponibilidad');
    }

    public function test_permisos_ambitos_revocacion_e_ids_ajenos(): void
    {
        $vinculo = ['periodo_indisponibilidad_id' => $this->periodo->id];
        // Sin actividad en la orden, Administrador, Auditor y Supervisor no registran la intervención ni su vínculo.
        foreach ([$this->marta, $this->admin, $this->ana, $this->laura] as $actor) {
            $this->registrar($actor, $vinculo)->assertForbidden();
        }
        // Asignación al proceso revocada.
        $this->proceso->usuarios()->updateExistingPivot($this->pedro->id, ['activo' => false]);
        $this->registrar($this->pedro, $vinculo)->assertForbidden();
        $this->proceso->usuarios()->updateExistingPivot($this->pedro->id, ['activo' => true]);
        // Cuenta desactivada: la sesión se cierra antes de la acción.
        $this->pedro->forceFill(['activo' => false])->save();
        $this->registrar($this->pedro, $vinculo)->assertRedirect();
        $this->assertGuest();
        $this->pedro->forceFill(['activo' => true])->save();

        // Operador de otro proceso que conoce el id del período: no lo vincula a su orden.
        $otraArea = Area::factory()->create();
        $otro = $this->proceso(['area_id' => $otraArea->id]);
        $equipoAjeno = $this->activo($otro, $this->tipo([$otro]));
        $sofia = User::factory()->rol('operador')->create(['area_id' => $otraArea->id]);
        $otro->usuarios()->attach($sofia, ['activo' => true]);
        $ordenAjena = $this->ordenEnEjecucion($equipoAjeno, $sofia, $otro, $otraArea);
        $this->actingAs($sofia)->post(route('operaciones.intervencion.store', $ordenAjena), $this->datos(['ejecutor_id' => $sofia->id] + $vinculo))
            ->assertSessionHasErrors(['periodo_indisponibilidad_id' => 'El período indicado no pertenece al activo intervenido.']);
        $this->actingAs($sofia)->get(route('activos.indisponibilidad.index', $this->bomba))->assertForbidden();
        $this->assertSame([0, []], [IntervencionMantenimiento::query()->count(), $this->periodo->intervenciones()->pluck('id')->all()]);
    }

    public function test_proceso_inactivo_no_concede_aperturas_y_el_vinculo_conserva_sus_reglas(): void
    {
        $this->actingAs($this->admin)->patch(route('procesos.desactivar', $this->proceso), ['motivo' => 'El proceso se fusiona con otro de la misma área.'])
            ->assertSessionHasNoErrors();
        // Vincular no concede facultades de B-25: con el proceso inactivo nadie abre períodos nuevos.
        foreach ([$this->pedro, $this->laura, $this->admin] as $actor) {
            $this->actingAs($actor)->post(route('activos.indisponibilidad.store', $this->bomba), $this->apertura('Nueva parada'))->assertForbidden();
        }
        // La orden ya autorizada continúa (M6.3 no cambia): un período ajeno se rechaza y el del activo se vincula,
        // sin abrir períodos nuevos ni modificar los existentes.
        $this->registrar($this->pedro, ['periodo_indisponibilidad_id' => $this->ajeno->id])
            ->assertSessionHasErrors(['periodo_indisponibilidad_id' => 'El período indicado no pertenece al activo intervenido.']);
        $this->assertSame(0, IntervencionMantenimiento::query()->count());
        $this->registrar($this->pedro, ['periodo_indisponibilidad_id' => $this->periodo->id])->assertSessionHasNoErrors();
        $this->assertSame([1, 3, 0], [IntervencionMantenimiento::query()->count(), PeriodoIndisponibilidad::query()->count(),
            PeriodoIndisponibilidad::query()->whereNull('fin_real_at')->count()]);
    }

    public function test_integridad_referencial_y_reversion_solo_sin_vinculos(): void
    {
        $this->registrar($this->pedro, ['periodo_indisponibilidad_id' => $this->periodo->id])->assertSessionHasNoErrors();
        // FK restrictiva: un período vinculado no puede borrarse ni siquiera fuera de Eloquent.
        try {
            DB::table('periodos_indisponibilidad')->where('id', $this->periodo->id)->delete();
            $this->fail('Un período vinculado no debe eliminarse.');
        } catch (QueryException) {
            $this->assertSame(3, PeriodoIndisponibilidad::query()->count());
        }
        $migracion = require database_path('migrations/2028_09_01_000001_vincular_intervenciones_periodo_b26.php');
        $this->assertThrows(fn () => $migracion->down(), \RuntimeException::class);
        $this->assertTrue(\Schema::hasColumn('intervenciones_mantenimiento', 'periodo_indisponibilidad_id'));

        // Sin vínculos, se revierte y se reaplica conservando las intervenciones y los minutos legados.
        DB::table('intervenciones_mantenimiento')->update(['periodo_indisponibilidad_id' => null, 'indisponibilidad_minutos' => 45]);
        DB::table('revisiones_intervencion')->update(['periodo_indisponibilidad_id' => null]);
        $antes = DB::table('intervenciones_mantenimiento')->get(['id', 'operacion_id', 'activo_id', 'indisponibilidad_minutos', 'revision'])->toArray();
        $migracion->down();
        $this->assertFalse(\Schema::hasColumn('intervenciones_mantenimiento', 'periodo_indisponibilidad_id'));
        $this->assertFalse(\Schema::hasColumn('revisiones_intervencion', 'periodo_indisponibilidad_id'));
        $migracion->up();
        $this->assertEquals($antes, DB::table('intervenciones_mantenimiento')->get(['id', 'operacion_id', 'activo_id', 'indisponibilidad_minutos', 'revision'])->toArray());
        $this->assertNull(DB::table('intervenciones_mantenimiento')->value('periodo_indisponibilidad_id'));
    }

    public function test_resumen_del_activo_separa_periodos_y_minutos_legados_sin_sumarlos(): void
    {
        $this->registrar($this->pedro, ['periodo_indisponibilidad_id' => $this->periodo->id])->assertSessionHasNoErrors();
        // Otra orden del mismo activo con una intervención anterior (180 minutos legados).
        $legada = $this->ordenEnEjecucion($this->bomba, $this->pedro);
        $this->registrar($this->pedro, [], $legada)->assertSessionHasNoErrors();
        DB::table('intervenciones_mantenimiento')->where('operacion_id', $legada->id)->update(['indisponibilidad_minutos' => 180]);

        // Períodos cerrados de la bomba: 100 + 30 minutos. El compresor no se cuenta; los 180 legados van aparte.
        $this->actingAs($this->laura)->get(route('activos.indisponibilidad.index', $this->bomba))->assertOk()
            ->assertSee('data-minutos-periodos="130"', false)->assertSee('data-minutos-legados="180"', false)
            ->assertSee('130 min en 2 períodos cerrados')->assertSee('1 intervención vinculada')
            ->assertSee('180 min declarados en 1 intervención anterior')->assertDontSee('310 min');
        $this->actingAs($this->laura)->get(route('activos.indisponibilidad.index', $this->compresor))->assertOk()
            ->assertSee('data-minutos-periodos="50"', false)->assertSee('data-minutos-legados="0"', false);
    }
}
