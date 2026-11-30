<?php

namespace Tests\Feature\Mantenimiento;

use App\Actions\Mantenimiento\ProgramarMantenimiento;
use App\Enums\EstadoAutorizacion;
use App\Enums\EstadoOcurrencia;
use App\Enums\NivelAplicacion;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\Area;
use App\Models\CatalogoActividad;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use App\Models\VersionCatalogoActividad;
use App\Queries\Operaciones\AutorizacionOrden;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\TestCase;

/**
 * M6.2: generación automática, idempotente y transaccional de órdenes preventivas en borrador desde los planes.
 * Todas las fechas se fijan con travelTo para no depender del día de ejecución.
 */
class ProgramacionPreventivaTest extends TestCase
{
    use ContextoCatalogo, RefreshDatabase;

    private User $administrador;

    private User $laura;

    private User $pedro;

    private User $marta;

    private User $diego;

    private Area $area;

    private Proceso $elec;

    private Subarea $sala;

    private Activo $tablero;

    private Activo $ups;

    private CatalogoActividad $inspeccion;

    private CarbonImmutable $hoy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hoy = CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA);
        $this->travelTo($this->hoy);

        $this->administrador = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $this->sala = $this->subarea($this->elec, ['codigo' => 'SALA', 'nombre' => 'Sala eléctrica']);
        $tipo = $this->tipo([$this->elec]);
        $this->tablero = $this->activo($this->elec, $tipo, ['codigo' => 'TAB-01', 'nombre' => 'Tablero principal', 'subarea_id' => $this->sala->id]);
        $this->ups = $this->activo($this->elec, $tipo, ['codigo' => 'UPS-01', 'nombre' => 'UPS', 'subarea_id' => $this->sala->id]);

        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $this->area->id]);
        $this->area->supervisores()->attach($this->laura->id);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->marta = User::factory()->rol('operador')->create(['name' => 'Marta Díaz', 'area_id' => $this->area->id]);
        $this->diego = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales']);
        foreach ([$this->laura, $this->pedro, $this->marta, $this->diego] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }

        $this->inspeccion = $this->plantilla('INSP', ['periodicidad' => 'tiempo', 'tiempo_intervalo' => 3, 'tiempo_unidad' => 'meses',
            'descripcion' => 'Revisar conexiones y temperatura.']);
        $this->regla($this->inspeccion, NivelAplicacion::Proceso, $this->elec);
    }

    /** Plan creado por HTTP (mismas validaciones que la interfaz). */
    private function plan(array $cambios = []): PlanMantenimiento
    {
        $datos = $cambios + [
            'codigo' => 'PM-TAB-01', 'nombre' => 'Inspección del tablero', 'activo' => '1',
            'proceso_id' => $this->elec->id, 'activo_id' => $this->tablero->id, 'catalogo_actividad_id' => $this->inspeccion->id,
            'responsable_id' => $this->laura->id, 'periodicidad' => 'tiempo', 'tiempo_intervalo' => '1', 'tiempo_unidad' => 'meses',
            'fecha_inicio' => $this->hoy->addDays(3)->toDateString(),
            'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta', 'plazo_dias' => '5',
        ];
        $this->actingAs($this->laura)->post(route('planes.store'), $datos)->assertSessionHasNoErrors();

        return PlanMantenimiento::query()->where('codigo', $datos['codigo'])->sole();
    }

    private function programar(?CarbonImmutable $hoy = null): array
    {
        return app(ProgramarMantenimiento::class)->ejecutar($hoy ?? CarbonImmutable::now(Operacion::ZONA));
    }

    private function eventos(string $accion): int
    {
        return DB::table('eventos_auditoria')->where('accion', $accion)->count();
    }

    public function test_genera_orden_en_borrador_con_version_fijada_y_avanza_la_fecha(): void
    {
        $plan = $this->plan();
        $version1 = (int) $plan->version_catalogo_actividad_id;
        // La plantilla publica otra versión después de crear el plan: la orden usa la fijada.
        (new VersionCatalogoActividad)->forceFill(['catalogo_actividad_id' => $this->inspeccion->id, 'numero' => 2, 'nombre' => 'Inspección v2',
            'periodicidad' => 'tiempo', 'tiempo_intervalo' => 1, 'tiempo_unidad' => 'meses', 'evidencia_requerida' => false])->save();

        $resumen = $this->programar();
        $this->assertSame(['examinados' => 1, 'generadas' => 1, 'existentes' => 0, 'bloqueados' => 0, 'vencidas' => 0, 'errores' => 0],
            array_intersect_key($resumen, array_flip(['examinados', 'generadas', 'existentes', 'bloqueados', 'vencidas', 'errores'])));

        $orden = Operacion::query()->sole();
        $fecha = $this->hoy->addDays(3);
        $this->assertSame(['borrador', $this->area->id, $this->laura->id, 'alta', $fecha->toDateString(), $fecha->addDays(5)->toDateString()],
            [$orden->estado->value, (int) $orden->area_id, (int) $orden->supervisor_id, $orden->prioridad->value, $orden->fecha_inicio->toDateString(), $orden->fecha_limite->toDateString()]);
        $this->assertSame([$this->elec->id, $this->sala->id, $this->tablero->id, null], [(int) $orden->proceso_id, (int) $orden->subarea_id, (int) $orden->activo_id, $orden->creado_por_id]);
        $this->assertStringStartsWith('OP-', $orden->codigo);
        $actividad = Actividad::query()->sole();
        $this->assertSame([$orden->id, $this->pedro->id, $this->inspeccion->id, $version1, 'Plantilla INSP', 'Revisar conexiones y temperatura.', 'pendiente'],
            [(int) $actividad->operacion_id, (int) $actividad->responsable_id, (int) $actividad->catalogo_actividad_id, (int) $actividad->version_catalogo_actividad_id,
                $actividad->nombre, $actividad->descripcion, $actividad->estado->value]);

        $ocurrencia = OcurrenciaMantenimiento::query()->sole();
        $this->assertSame([EstadoOcurrencia::Generada, $orden->id, $version1, 'programador', 1, $fecha->toDateString()],
            [$ocurrencia->estado, (int) $ocurrencia->operacion_id, (int) $ocurrencia->version_catalogo_actividad_id, $ocurrencia->origen, $ocurrencia->intentos, $ocurrencia->fecha_programada->toDateString()]);
        $this->assertSame($fecha->addMonthNoOverflow()->toDateString(), $plan->fresh()->proxima_fecha->toDateString());

        // Nunca concede autorización: la orden queda sin solicitar (M5.3 intacto).
        $this->assertSame(0, DB::table('solicitudes_autorizacion')->count());
        $this->assertSame(EstadoAutorizacion::SinSolicitar, app(AutorizacionOrden::class)->estado($orden));
        // Trazabilidad: eventos del sistema, sin actor.
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'plan_mantenimiento.ocurrencia_generada')->whereNull('actor_id')->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'operacion.creada')->whereNull('actor_id')->where('entidad_id', $orden->id)->count());
        $this->assertSame(1, DB::table('operacion_transiciones')->where('operacion_id', $orden->id)->whereNull('user_id')->count());
    }

    public function test_doble_ejecucion_y_series_diarias_no_duplican(): void
    {
        $this->plan();
        $this->programar();
        $this->programar();
        $this->assertSame(1, Operacion::query()->count());

        // Diaria: genera una orden por día dentro de la ventana (hoy + 14) y nada más al repetir.
        $diario = $this->plan(['codigo' => 'PM-DIA', 'activo_id' => null, 'tiempo_intervalo' => '1', 'tiempo_unidad' => 'dias',
            'fecha_inicio' => $this->hoy->toDateString()]);
        $primera = $this->programar();
        $this->assertSame(15, $primera['generadas']);
        $segunda = $this->programar();
        $this->assertSame([0, 16], [$segunda['generadas'], Operacion::query()->count()]);
        $this->assertSame(15, $diario->ocurrencias()->count());
        $this->assertSame($this->hoy->addDays(15)->toDateString(), $diario->fresh()->proxima_fecha->toDateString());
        $this->assertSame(16, OcurrenciaMantenimiento::query()->distinct()->count('operacion_id'));
    }

    public function test_plan_sin_activo_genera_una_sola_orden_por_ocurrencia(): void
    {
        $plan = $this->plan(['codigo' => 'PM-SALA', 'activo_id' => null, 'subarea_id' => $this->sala->id]);
        $this->assertSame(2, Activo::query()->where('subarea_id', $this->sala->id)->count());
        $this->programar();
        $orden = Operacion::query()->sole();
        $this->assertSame([$this->sala->id, null], [(int) $orden->subarea_id, $orden->activo_id]);
        $this->assertSame(1, Actividad::query()->count());
        $this->assertSame(1, $plan->ocurrencias()->count());
    }

    public function test_plan_inactivo_y_fecha_fuera_de_la_ventana_no_generan(): void
    {
        $this->plan(['activo' => '0']);
        $this->plan(['codigo' => 'PM-LEJOS', 'fecha_inicio' => $this->hoy->addDays(15)->toDateString()]);
        $resumen = $this->programar();
        $this->assertSame([0, 0, 0], [$resumen['examinados'], Operacion::query()->count(), OcurrenciaMantenimiento::query()->count()]);
        // El último día de la ventana sí se genera.
        $this->travelTo($this->hoy->addDay());
        $this->assertSame(1, $this->programar()['generadas']);
    }

    public function test_fecha_vencida_queda_pendiente_de_revision_sin_generar_ni_avanzar(): void
    {
        $plan = $this->plan();
        $fecha = $plan->proxima_fecha->toDateString();
        // El programador no corrió a tiempo: la fecha ya pasó.
        $this->travelTo($this->hoy->addDays(10));
        $resumen = $this->programar();
        $this->assertSame([1, 0], [$resumen['vencidas'], Operacion::query()->count()]);
        $ocurrencia = OcurrenciaMantenimiento::query()->sole();
        $this->assertSame([EstadoOcurrencia::Vencida, $fecha], [$ocurrencia->estado, $plan->fresh()->proxima_fecha->toDateString()]);
        $this->programar();
        $this->assertSame([1, 1, 0], [OcurrenciaMantenimiento::query()->count(), $this->eventos('plan_mantenimiento.ocurrencia_vencida'), Operacion::query()->count()]);

        $this->actingAs($this->laura)->get(route('planes.show', $plan))->assertSee(['Hay 1 ocurrencia vencida', 'Vencida: pendiente de revisión', 'Omitir con motivo']);
        $this->actingAs($this->laura)->get(route('planes.index'))->assertSee('1 vencida por revisar');

        // Revisión explícita: omitir con motivo avanza a la siguiente fecha de la serie, que el programador genera.
        $this->actingAs($this->laura)->patch(route('planes.ocurrencias.omitir', [$plan, $ocurrencia]), ['motivo' => 'corto'])->assertSessionHasErrorsIn('omitir', 'motivo');
        $this->actingAs($this->laura)->patch(route('planes.ocurrencias.omitir', [$plan, $ocurrencia]), ['motivo' => 'Equipo fuera de servicio por obra civil.'])
            ->assertSessionHasNoErrors();
        $ocurrencia->refresh();
        $this->assertSame([EstadoOcurrencia::Omitida, $this->laura->id, 'Equipo fuera de servicio por obra civil.'], [$ocurrencia->estado, (int) $ocurrencia->revisada_por_id, $ocurrencia->motivo_revision]);
        $siguiente = CarbonImmutable::parse($fecha)->addMonthNoOverflow()->toDateString();
        $this->assertSame($siguiente, $plan->fresh()->proxima_fecha->toDateString());
        $this->assertStringNotContainsString('obra civil', (string) DB::table('eventos_auditoria')->where('accion', 'plan_mantenimiento.ocurrencia_omitida')->value('valores'));
        $this->travelTo(CarbonImmutable::parse($siguiente, Operacion::ZONA)->subDays(2));
        $this->assertSame(1, $this->programar()['generadas']);
    }

    public function test_configuracion_faltante_bloquea_sin_orden_y_se_reintenta_al_completarla(): void
    {
        $plan = $this->plan(['ejecutor_id' => '', 'prioridad' => '']);
        $fecha = $plan->proxima_fecha->toDateString();
        $this->actingAs($this->laura)->get(route('planes.show', $plan))->assertSee('Configuración faltante')->assertSee('Indica un operador ejecutor');

        $this->assertSame(1, $this->programar()['bloqueados']);
        $ocurrencia = OcurrenciaMantenimiento::query()->sole();
        $this->assertSame([EstadoOcurrencia::Bloqueada, ['ejecutor_id', 'prioridad'], 0], [$ocurrencia->estado, $ocurrencia->motivos, Operacion::query()->count()]);
        $this->assertSame($fecha, $plan->fresh()->proxima_fecha->toDateString());
        $this->programar();
        $this->assertSame(1, $this->eventos('plan_mantenimiento.ocurrencia_bloqueada'));

        $datos = ['nombre' => $plan->nombre, 'proceso_id' => $this->elec->id, 'activo_id' => $this->tablero->id, 'catalogo_actividad_id' => $this->inspeccion->id,
            'responsable_id' => $this->laura->id, 'periodicidad' => 'tiempo', 'tiempo_intervalo' => '1', 'tiempo_unidad' => 'meses', 'fecha_inicio' => $fecha,
            'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'media', 'plazo_dias' => '0'];
        $this->actingAs($this->laura)->put(route('planes.update', $plan), $datos)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->programar()['generadas']);
        $ocurrencia->refresh();
        $this->assertSame([EstadoOcurrencia::Generada, 3, null], [$ocurrencia->estado, $ocurrencia->intentos, $ocurrencia->motivos]);
        $this->assertSame($fecha, Operacion::query()->sole()->fecha_limite->toDateString());
    }

    public function test_supervisor_o_ejecutor_sin_acceso_y_referencias_desactivadas_bloquean(): void
    {
        // Validación al guardar: supervisor sin el área a cargo u operador sin acceso no se aceptan.
        $base = ['codigo' => 'PM-X', 'nombre' => 'X', 'activo' => '0', 'proceso_id' => $this->elec->id,
            'catalogo_actividad_id' => $this->inspeccion->id, 'responsable_id' => $this->laura->id, 'periodicidad' => 'tiempo', 'tiempo_intervalo' => '1',
            'tiempo_unidad' => 'meses', 'fecha_inicio' => $this->hoy->addDays(3)->toDateString()];
        $this->actingAs($this->laura)->post(route('planes.store'), $base + ['supervisor_id' => $this->diego->id])->assertSessionHasErrors('supervisor_id');
        $this->actingAs($this->laura)->post(route('planes.store'), $base + ['ejecutor_id' => $this->laura->id])->assertSessionHasErrors('ejecutor_id');
        $this->actingAs($this->laura)->post(route('planes.store'), $base + ['ejecutor_id' => $this->diego->id])->assertSessionHasErrors('ejecutor_id');

        $plan = $this->plan();
        // Después de configurar: se revoca el acceso del ejecutor y se retira la supervisión.
        $this->elec->usuarios()->updateExistingPivot($this->pedro->id, ['activo' => false]);
        $this->area->supervisores()->detach($this->laura->id);
        $this->programar();
        $this->assertSame(['ejecutor_id', 'supervisor_id'], OcurrenciaMantenimiento::query()->sole()->motivos);
        $this->elec->usuarios()->updateExistingPivot($this->pedro->id, ['activo' => true]);
        $this->area->supervisores()->attach($this->laura->id);

        $this->tablero->forceFill(['activo' => false])->save();
        $this->inspeccion->forceFill(['activo' => false])->save();
        $this->programar();
        $this->assertSame(['activo_id', 'catalogo_actividad_id'], OcurrenciaMantenimiento::query()->sole()->motivos);
        $this->assertSame([0, 0], [Operacion::query()->count(), Actividad::query()->count()]);
        $this->assertSame($this->hoy->addDays(3)->toDateString(), $plan->fresh()->proxima_fecha->toDateString());
    }

    public function test_error_transaccional_no_deja_orden_huerfana_y_se_reintenta(): void
    {
        $plan = $this->plan();
        $falla = true;
        Actividad::creating(function () use (&$falla) {
            if ($falla) {
                throw new RuntimeException('Fallo simulado al crear la actividad.');
            }
        });

        $resumen = $this->programar();
        $this->assertSame(1, $resumen['errores']);
        $this->assertSame([0, 0, 0], [Operacion::query()->count(), Actividad::query()->count(), $this->eventos('operacion.creada')]);
        $ocurrencia = OcurrenciaMantenimiento::query()->sole();
        $this->assertSame([EstadoOcurrencia::Fallida, ['error'], 1, null], [$ocurrencia->estado, $ocurrencia->motivos, $ocurrencia->intentos, $ocurrencia->operacion_id]);
        $this->assertSame($this->hoy->addDays(3)->toDateString(), $plan->fresh()->proxima_fecha->toDateString());
        $this->artisan('sigo:programar-mantenimiento')->assertFailed();

        $falla = false;
        $this->assertSame(1, $this->programar()['generadas']);
        $this->assertSame([EstadoOcurrencia::Generada, 3], [$ocurrencia->fresh()->estado, $ocurrencia->fresh()->intentos]);
        $this->assertSame(1, Operacion::query()->count());
    }

    public function test_concurrencia_simulada_unicidad_y_avance_condicional(): void
    {
        $plan = $this->plan();
        $fecha = $plan->proxima_fecha->toDateString();
        // Otro proceso inserta la misma ocurrencia entre la lectura y la inserción: la base lo rechaza (UNIQUE).
        $hecho = false;
        DB::listen(function ($consulta) use (&$hecho, $plan, $fecha) {
            if (! $hecho && str_starts_with($consulta->sql, 'select * from "ocurrencias_mantenimiento"')) {
                $hecho = true;
                DB::table('ocurrencias_mantenimiento')->insert(['plan_mantenimiento_id' => $plan->id, 'fecha_programada' => $fecha.' 00:00:00',
                    'clave_hito' => 'tiempo:'.$fecha, 'estado' => 'generada', 'origen' => 'programador', 'intentos' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
        $resumen = $this->programar();
        $this->assertSame([1, 0, 0], [$resumen['existentes'], $resumen['generadas'], Operacion::query()->count()]);
        $this->assertSame($fecha, $plan->fresh()->proxima_fecha->toDateString());

        // Otro proceso avanza el plan antes del avance condicional: se revierte todo, sin orden huérfana.
        $avanzado = false;
        DB::listen(function ($consulta) use (&$avanzado, $plan) {
            if (! $avanzado && str_starts_with($consulta->sql, 'insert into "actividades"')) {
                $avanzado = true;
                DB::table('planes_mantenimiento')->where('id', $plan->id)->update(['proxima_fecha' => '2030-01-01']);
            }
        });
        $resumen = $this->programar();
        $this->assertSame([1, 0, 0, 0], [$resumen['existentes'], Operacion::query()->count(), Actividad::query()->count(), OcurrenciaMantenimiento::query()->count()]);
        $this->assertSame($fecha, $plan->fresh()->proxima_fecha->toDateString());

        // Sin interferencias, la siguiente ejecución genera una sola orden.
        $this->assertSame(1, $this->programar()['generadas']);
        $this->assertSame(1, Operacion::query()->count());
    }

    public function test_editar_el_plan_no_altera_ordenes_generadas_ni_reprograma_fechas_resueltas(): void
    {
        $plan = $this->plan();
        $this->programar();
        $orden = DB::table('operaciones')->first();
        $actividad = DB::table('actividades')->first();
        $generada = OcurrenciaMantenimiento::query()->sole()->fecha_programada->toDateString();

        $datos = ['nombre' => 'Inspección renombrada', 'proceso_id' => $this->elec->id, 'activo_id' => $this->tablero->id, 'catalogo_actividad_id' => $this->inspeccion->id,
            'responsable_id' => $this->laura->id, 'periodicidad' => 'tiempo', 'tiempo_intervalo' => '2', 'tiempo_unidad' => 'semanas',
            'fecha_inicio' => $plan->fecha_inicio->toDateString(), 'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->marta->id, 'prioridad' => 'baja',
            'plazo_dias' => '1', 'actualizar_version' => '1'];
        $this->actingAs($this->laura)->put(route('planes.update', $plan), $datos)->assertSessionHasNoErrors();
        $this->assertEquals($orden, DB::table('operaciones')->first());
        $this->assertEquals($actividad, DB::table('actividades')->first());
        // La próxima fecha es la siguiente de la NUEVA serie posterior a la ya generada (no se repite).
        $siguiente = CarbonImmutable::parse($generada, Operacion::ZONA)->addWeeks(2);
        $this->assertSame($siguiente->toDateString(), $plan->fresh()->proxima_fecha->toDateString());
        $this->programar();
        $this->assertSame(1, Operacion::query()->count());
        $this->travelTo($siguiente->subDays(3));
        $this->programar();
        $this->assertSame(2, Operacion::query()->count());
        $this->assertSame((int) $this->marta->id, (int) Actividad::query()->latest('id')->value('responsable_id'));
    }

    public function test_bloqueada_fuera_de_la_nueva_serie_se_descarta_al_editar(): void
    {
        $plan = $this->plan(['ejecutor_id' => '']);
        $this->programar();
        $datos = ['nombre' => $plan->nombre, 'proceso_id' => $this->elec->id, 'activo_id' => $this->tablero->id, 'catalogo_actividad_id' => $this->inspeccion->id,
            'responsable_id' => $this->laura->id, 'periodicidad' => 'tiempo', 'tiempo_intervalo' => '1', 'tiempo_unidad' => 'meses',
            'fecha_inicio' => $this->hoy->addDays(5)->toDateString(), 'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta', 'plazo_dias' => '2'];
        $this->actingAs($this->laura)->put(route('planes.update', $plan), $datos)->assertSessionHasNoErrors();
        $this->assertSame(EstadoOcurrencia::Descartada, OcurrenciaMantenimiento::query()->sole()->estado);
        $this->programar();
        $this->assertSame($this->hoy->addDays(5)->toDateString(), Operacion::query()->sole()->fecha_inicio->toDateString());
    }

    public function test_permisos_de_la_ficha_y_del_enlace_a_la_orden(): void
    {
        $plan = $this->plan();
        $this->programar();
        $orden = Operacion::query()->sole();
        $this->actingAs($this->laura)->get(route('planes.show', $plan))->assertSee($orden->codigo)->assertSee(route('operaciones.show', $orden));
        $this->actingAs($this->pedro)->get(route('planes.show', $plan))->assertSee(route('operaciones.show', $orden))->assertDontSee('Omitir con motivo');
        $this->actingAs($this->laura)->get(route('operaciones.show', $orden))->assertOk()
            ->assertSee('Generada por el programador preventivo')->assertSee(route('planes.show', $plan));
        // Ve el plan, pero la orden no es suya: ni enlace ni acceso por URL.
        foreach ([$this->marta, $this->diego] as $usuario) {
            $this->actingAs($usuario)->get(route('planes.show', $plan))->assertOk()->assertSee('Orden fuera de tu alcance')->assertDontSee(route('operaciones.show', $orden));
            $this->actingAs($usuario)->get(route('operaciones.show', $orden))->assertForbidden();
        }
        $ajeno = User::factory()->rol('auditor')->create();
        $this->actingAs($ajeno)->get(route('planes.show', $plan))->assertForbidden();
    }

    public function test_omitir_exige_gestion_ocurrencia_del_plan_y_pendiente(): void
    {
        $plan = $this->plan();
        $otro = $this->plan(['codigo' => 'PM-OTRO', 'ejecutor_id' => '']);
        $this->programar();
        $generada = $plan->ocurrencias()->sole();
        $bloqueada = $otro->ocurrencias()->sole();
        $motivo = ['motivo' => 'Motivo suficientemente descriptivo.'];

        $this->actingAs($this->pedro)->patch(route('planes.ocurrencias.omitir', [$otro, $bloqueada]), $motivo)->assertForbidden();
        $this->actingAs($this->laura)->patch(route('planes.ocurrencias.omitir', [$plan, $bloqueada]), $motivo)->assertNotFound();
        $this->actingAs($this->laura)->patch(route('planes.ocurrencias.omitir', [$plan, $generada]), $motivo)->assertSessionHasErrors('ocurrencia');
        $this->assertSame(EstadoOcurrencia::Generada, $generada->fresh()->estado);
        // Una bloqueada también puede omitirse con motivo (decisión explícita).
        $this->actingAs($this->laura)->patch(route('planes.ocurrencias.omitir', [$otro, $bloqueada]), $motivo)->assertSessionHasNoErrors();
        $this->assertSame(EstadoOcurrencia::Omitida, $bloqueada->fresh()->estado);
        $this->assertSame(1, Operacion::query()->count());
    }

    public function test_comando_resumen_y_scheduler_preparado_pero_inactivo(): void
    {
        $this->plan();
        $this->artisan('sigo:programar-mantenimiento')
            ->expectsOutputToContain('Programación preventiva del 2027-03-01')
            ->expectsTable(['Planes examinados', 'Ocurrencias generadas', 'Ya existentes', 'Bloqueadas', 'Vencidas (revisión)', 'Errores controlados'], [[1, 1, 0, 0, 0, 0]])
            ->assertSuccessful();
        $this->artisan('sigo:programar-mantenimiento', ['--plan' => [999]])->expectsTable(
            ['Planes examinados', 'Ocurrencias generadas', 'Ya existentes', 'Bloqueadas', 'Vencidas (revisión)', 'Errores controlados'], [[0, 0, 0, 0, 0, 0]])->assertSuccessful();

        $this->assertFalse(config('mantenimiento.programacion_automatica'));
        $tarea = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'sigo:programar-mantenimiento'));
        $this->assertNotNull($tarea);
        $this->assertFalse($tarea->filtersPass($this->app));
        config(['mantenimiento.programacion_automatica' => true]);
        $this->assertTrue($tarea->filtersPass($this->app));
    }
}
