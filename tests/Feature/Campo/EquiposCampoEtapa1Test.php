<?php

namespace Tests\Feature\Campo;

use App\Enums\EstadoMantenimiento;
use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\PeriodoIndisponibilidad;
use App\Models\Proceso;
use App\Models\RegistroTiempo;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Equipos de campo, etapa 1 (docs/EQUIPOS_CAMPO_ETAPA1.md): «Mi jornada», cronómetro sin solapes, anulación por otra
 * persona del área, alcance de los tiempos e informes de tiempo trabajado y de confiabilidad (MTTR y MTBF).
 */
class EquiposCampoEtapa1Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $supervisor2;

    private User $operador;

    private User $operador2;

    private User $auditor;

    private User $ajeno;

    private Area $areaA;

    private Proceso $elec;

    private Activo $activo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 8, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->areaA = Area::factory()->create(['nombre' => 'Área A']);
        $areaB = Area::factory()->create(['nombre' => 'Área B']);
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Eléctrico', 'area_id' => $this->areaA->id]);
        $hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $areaB->id]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['name' => 'Laura', 'area_id' => $this->areaA->id]);
        $this->supervisor2 = User::factory()->rol('supervisor')->create(['name' => 'Carlos', 'area_id' => $this->areaA->id]);
        $this->areaA->supervisores()->attach([$this->supervisor->id, $this->supervisor2->id]);
        $this->operador = User::factory()->rol('operador')->create(['name' => 'Pedro', 'area_id' => $this->areaA->id]);
        $this->operador2 = User::factory()->rol('operador')->create(['name' => 'María', 'area_id' => $this->areaA->id]);
        $this->auditor = User::factory()->rol('auditor')->create();
        foreach ([$this->supervisor, $this->supervisor2, $this->operador, $this->operador2, $this->auditor] as $u) {
            $this->elec->usuarios()->attach($u, ['activo' => true]);
        }
        $this->ajeno = User::factory()->rol('supervisor')->create(['area_id' => $areaB->id]);
        $areaB->supervisores()->attach($this->ajeno->id);
        $hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
        // Versión reducida: Laura es la Supervisora titular de la infraestructura del generador.
        $infraestructura = new InfraestructuraCritica;
        $infraestructura->forceFill(['codigo' => 'INF-GEN', 'nombre' => 'Casa de máquinas', 'area_id' => $this->areaA->id, 'criticidad' => 'alta',
            'estado' => 'operativa', 'supervisor_id' => $this->supervisor->id])->save();
        $this->activo = $this->activo($this->elec, $this->tipo([$this->elec]), ['codigo' => 'GEN-01', 'nombre' => 'Generador', 'ubicacion' => 'Casa de máquinas',
            'infraestructura_id' => $infraestructura->id]);
    }

    private function mantenimiento(User $responsable, string $tipo = 'preventivo', string $nombre = 'Revisión de generador'): Mantenimiento
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), [
            'activo_id' => $this->activo->id, 'tipo' => $tipo, 'nombre' => $nombre, 'periodicidad' => 'mensual',
            'fecha_programada' => now(Zona::ZONA)->toDateString(), 'responsable_id' => $responsable->id,
        ])->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
    }

    private function tarea(Mantenimiento $m, User $responsable, string $descripcion = 'Cambiar filtros'): TareaTrabajo
    {
        $t = new TareaTrabajo;
        $t->forceFill(['mantenimiento_id' => $m->id, 'descripcion' => $descripcion, 'responsable_id' => $responsable->id,
            'fecha_prevista' => now(Zona::ZONA)->toDateString(), 'estado' => 'pendiente', 'creado_por_id' => $this->supervisor->id])->save();

        return $t;
    }

    private function iniciar(User $u, array $trabajo)
    {
        return $this->actingAs($u)->post(route('mi-jornada.iniciar'), $trabajo + ['token_envio' => (string) Str::uuid()]);
    }

    public function test_mi_jornada_y_cronometro_sin_solapes(): void
    {
        $m = $this->mantenimiento($this->operador);
        $t = $this->tarea($m, $this->operador);
        $otro = $this->mantenimiento($this->operador2, nombre: 'Trabajo de María');

        $this->actingAs($this->operador)->get(route('mi-jornada'))->assertOk()
            ->assertSee('Revisión de generador')->assertSee('Cambiar filtros')->assertSee('Casa de máquinas')->assertDontSee('Trabajo de María');
        $this->actingAs($this->operador)->get(route('dashboard'))->assertSee('Mi jornada');
        $this->actingAs($this->admin)->get(route('dashboard'))->assertDontSee('Mi jornada');

        $this->iniciar($this->operador, ['tarea_trabajo_id' => (string) $t->id])->assertSessionHasNoErrors();
        $registro = RegistroTiempo::query()->firstOrFail();
        $this->assertTrue($registro->enCurso());
        $this->assertSame($m->id, (int) $registro->mantenimiento_id);
        // Un solo cronómetro en curso por persona.
        $this->iniciar($this->operador, ['mantenimiento_id' => (string) $m->id])->assertSessionHasErrors('trabajo');
        $this->assertSame(1, RegistroTiempo::query()->count());
        // No se registra tiempo en trabajo ajeno; el Administrador y el Auditor no registran tiempo.
        $this->iniciar($this->operador2, ['tarea_trabajo_id' => (string) $t->id])->assertSessionHasErrors('trabajo');
        $this->iniciar($this->admin, ['mantenimiento_id' => (string) $m->id])->assertForbidden();
        $this->iniciar($this->auditor, ['mantenimiento_id' => (string) $m->id])->assertForbidden();

        $this->actingAs($this->operador)->get(route('mi-jornada'))->assertOk()->assertSee('Cronómetro en marcha');
        $this->travel(45)->minutes();
        // Solo quien lo abrió lo pausa.
        $this->actingAs($this->operador2)->post(route('mi-jornada.pausar', $registro))->assertForbidden();
        $this->actingAs($this->operador)->post(route('mi-jornada.pausar', $registro), ['nota' => 'Filtros cambiados'])->assertSessionHasNoErrors();
        $registro->refresh();
        $this->assertFalse($registro->enCurso());
        $this->assertSame(45, $registro->minutos());
        $this->actingAs($this->operador)->post(route('mi-jornada.pausar', $registro))->assertForbidden();

        // Reanudar abre otro tramo en el mismo u otro trabajo.
        $this->iniciar($this->operador, ['mantenimiento_id' => (string) $m->id])->assertSessionHasNoErrors();
        $this->assertSame(2, RegistroTiempo::query()->count());
        $this->assertDatabaseHas('eventos_auditoria', ['entidad_tipo' => 'registro_tiempo', 'accion' => 'tiempo.pausado']);
        $this->actingAs($this->operador)->get(route('mi-jornada'))->assertOk()->assertSee('45 min');
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()->assertSee('Tiempo trabajado registrado');
        $this->assertNotNull($otro);
    }

    public function test_anula_el_supervisor_de_la_infraestructura_con_motivo(): void
    {
        $m = $this->mantenimiento($this->operador);
        $this->iniciar($this->operador, ['mantenimiento_id' => (string) $m->id])->assertSessionHasNoErrors();
        $r = RegistroTiempo::query()->firstOrFail();
        $this->travel(30)->minutes();
        $this->actingAs($this->operador)->post(route('mi-jornada.pausar', $r));

        $this->actingAs($this->operador)->post(route('registros-tiempo.anular', $r), ['motivo_anulacion' => 'Me equivoqué de trabajo'])->assertForbidden();
        $this->actingAs($this->ajeno)->post(route('registros-tiempo.anular', $r), ['motivo_anulacion' => 'Fuera de mi infraestructura'])->assertForbidden();
        // Un Supervisor sin la infraestructura a cargo tampoco anula.
        $this->actingAs($this->supervisor2)->post(route('registros-tiempo.anular', $r), ['motivo_anulacion' => 'No es de mi infraestructura'])->assertForbidden();
        $this->actingAs($this->supervisor)->post(route('registros-tiempo.anular', $r), ['motivo_anulacion' => 'corto'])->assertSessionHasErrors('motivo_anulacion', null, 'anular-'.$r->id);
        $this->actingAs($this->supervisor)->post(route('registros-tiempo.anular', $r), ['motivo_anulacion' => 'El técnico registró en el trabajo equivocado'])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($r->fresh()->anulado_at);
        $this->actingAs($this->supervisor2)->post(route('registros-tiempo.anular', $r), ['motivo_anulacion' => 'Repetir la anulación'])->assertForbidden();

        // Un supervisor no anula su propio tiempo.
        $this->iniciar($this->supervisor, ['mantenimiento_id' => (string) $m->id])->assertSessionHasNoErrors();
        $propio = RegistroTiempo::query()->where('user_id', $this->supervisor->id)->firstOrFail();
        $this->actingAs($this->supervisor)->post(route('mi-jornada.pausar', $propio));
        $this->actingAs($this->supervisor)->post(route('registros-tiempo.anular', $propio), ['motivo_anulacion' => 'Anulo mi propio tiempo'])->assertForbidden();
        $this->actingAs($this->supervisor2)->post(route('registros-tiempo.anular', $propio), ['motivo_anulacion' => 'Duplicado por error de Laura'])->assertForbidden();
        $this->assertNull($propio->fresh()->anulado_at);
    }

    public function test_alcance_de_los_tiempos_registrados(): void
    {
        $m = $this->mantenimiento($this->operador);
        $m2 = $this->mantenimiento($this->operador2, nombre: 'Trabajo de María');
        foreach ([[$this->operador, $m], [$this->operador2, $m2]] as [$u, $mm]) {
            $this->iniciar($u, ['mantenimiento_id' => (string) $mm->id])->assertSessionHasNoErrors();
            $this->travel(20)->minutes();
            $this->actingAs($u)->post(route('mi-jornada.pausar', RegistroTiempo::query()->where('user_id', $u->id)->firstOrFail()));
        }
        $this->actingAs($this->operador)->get(route('registros-tiempo.index'))->assertOk()->assertSee('Revisión de generador')->assertDontSee('Trabajo de María');
        $this->actingAs($this->supervisor)->get(route('registros-tiempo.index'))->assertOk()->assertSee('Revisión de generador')->assertSee('Trabajo de María');
        $this->actingAs($this->auditor)->get(route('registros-tiempo.index'))->assertOk()->assertSee('Trabajo de María');
        $this->actingAs($this->ajeno)->get(route('registros-tiempo.index'))->assertOk()->assertDontSee('Revisión de generador');
        $this->actingAs($this->ajeno)->get(route('registros-tiempo.index', ['usuario_id' => $this->operador->id]))->assertOk()->assertDontSee('Revisión de generador');
    }

    public function test_informes_de_tiempo_y_confiabilidad_con_datos_conocidos(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 3, 15, 8, 0, 0, Zona::ZONA));
        $correctivo = $this->mantenimiento($this->operador, 'correctivo', 'Reparar arranque');
        $correctivo->forceFill(['estado' => EstadoMantenimiento::Finalizado, 'iniciado_at' => CarbonImmutable::create(2026, 3, 3, 8, 0, 0, Zona::ZONA)->utc(),
            'finalizado_at' => CarbonImmutable::create(2026, 3, 3, 11, 0, 0, Zona::ZONA)->utc()])->save();
        $tramo = fn (User $u, int $hora, int $minutos, ?string $anulado = null) => (new RegistroTiempo)->forceFill([
            'user_id' => $u->id, 'mantenimiento_id' => $correctivo->id, 'inicio' => CarbonImmutable::create(2026, 3, 3, $hora, 0, 0, Zona::ZONA)->utc(),
            'fin' => CarbonImmutable::create(2026, 3, 3, $hora, 0, 0, Zona::ZONA)->utc()->addMinutes($minutos), 'token_envio' => (string) Str::uuid(),
            'anulado_at' => $anulado, 'anulado_por_id' => $anulado ? $this->supervisor->id : null])->save();
        $tramo($this->operador, 8, 60);
        $tramo($this->operador2, 9, 30);
        $tramo($this->operador2, 10, 50, now()->toDateTimeString()); // anulado: no cuenta
        $periodo = fn (int $dia, bool $programada) => (new PeriodoIndisponibilidad)->forceFill([
            'activo_id' => $this->activo->id, 'inicio_real_at' => CarbonImmutable::create(2026, 3, $dia, 6, 0, 0, Zona::ZONA)->utc(),
            'inicio_registrado_at' => now(), 'fin_real_at' => CarbonImmutable::create(2026, 3, $dia, 8, 0, 0, Zona::ZONA)->utc(), 'fin_registrado_at' => now(),
            'programada' => $programada, 'causa' => 'Falla de prueba', 'token_apertura' => (string) Str::uuid(), 'token_cierre' => (string) Str::uuid(),
            'registrado_por_id' => $this->supervisor->id, 'restablecido_por_id' => $this->supervisor->id])->save();
        $periodo(3, false);
        $periodo(6, false);
        $periodo(8, true); // programada: ni falla ni tiempo fuera de servicio

        $filtros = new FiltrosReporte('periodo', '2026-03-01', '2026-03-10');
        $confiabilidad = app(CatalogoReportes::class)->obtener('confiabilidad');
        $fila = $confiabilidad->filas($this->supervisor, $filtros, 0, 10)[0];
        $this->assertSame('GEN-01', $fila['codigo']);
        $this->assertSame(1, $fila['correctivos']);
        $this->assertSame('1.500', $fila['horas_reparacion']);   // 60 + 30 min (el anulado no cuenta)
        $this->assertSame('1.500', $fila['mttr']);
        $this->assertSame('3.000', $fila['duracion_media']);     // de 08:00 a 11:00
        $this->assertSame(2, $fila['fallas']);
        $this->assertSame('4.000', $fila['horas_fuera']);
        $this->assertSame('118.000', $fila['mtbf']);             // (240 h − 4 h) ÷ 2 fallas
        // Fuera de alcance, sin filas.
        $this->assertSame([], $confiabilidad->filas($this->ajeno, $filtros, 0, 10));

        $tiempo = app(CatalogoReportes::class)->obtener('tiempo');
        $filtrosTiempo = new FiltrosReporte('inicio', '2026-03-01', '2026-03-10');
        $this->assertCount(2, $tiempo->filas($this->supervisor, $filtrosTiempo, 0, 10));
        $this->assertSame('1.500', collect($tiempo->totales($this->supervisor, $filtrosTiempo))->firstWhere('etiqueta', 'Horas-persona')['valor']);
        $this->assertCount(1, $tiempo->filas($this->operador, $filtrosTiempo, 0, 10));
        foreach (['tiempo', 'confiabilidad'] as $reporte) {
            foreach (['pdf', 'xlsx'] as $formato) {
                $this->actingAs($this->supervisor)->get(route('reportes.exportar', ['reporte' => $reporte, 'formato' => $formato,
                    'desde' => '2026-03-01', 'hasta' => '2026-03-10']))->assertOk();
            }
        }
    }
}
