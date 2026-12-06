<?php

namespace Tests\Feature\Recursos;

use App\Enums\EstadoReserva;
use App\Enums\TipoMovimientoReserva;
use App\Models\MovimientoReserva;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\TestCase;

/**
 * E2.2B.1: el historial de movimientos de reservas no se elimina. En SQLite lo impide el trigger de M9.3; la migración
 * 2027_10_15_000002 crea el equivalente en MySQL/MariaDB sin alterar SQLite ni los flujos legítimos de M9.
 * La verificación en Percona se ejecuta aparte (el arranque de pruebas fuerza SQLite en memoria); la rama MySQL de la
 * migración se prueba aquí con una conexión simulada estricta (E2.2B.2): cualquier sentencia no prevista falla.
 */
class HistorialMovimientosReservaE22Test extends TestCase
{
    use ContextoActividades;
    use ContextoRecursos;
    use RefreshDatabase;

    private const MIGRACION = '2027_10_15_000002_proteger_borrado_movimientos_reserva_mysql.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararRecursos();
    }

    private function migracion(): object
    {
        return require database_path('migrations/'.self::MIGRACION);
    }

    private function entregar(Recurso $recurso, Reserva $reserva): TestResponse
    {
        return $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$recurso, $reserva]), $this->datosEntrega());
    }

    private function devolver(Recurso $recurso, Reserva $reserva, int $cantidad, ?string $token = null): TestResponse
    {
        return $this->actingAs($this->laura)->post(route('recursos.reservas.devolver', [$recurso, $reserva]),
            ['cantidad' => $cantidad, 'responsable_id' => $this->laura->id, 'token_envio' => $token ?? (string) Str::uuid()]);
    }

    /** Entrega de 6 andamios y devolución parcial de 2: dos movimientos reales. */
    private function historialConEntregaYDevolucion(): Reserva
    {
        $reserva = $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['cantidad' => 6]);
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', Operacion::ZONA));
        $this->entregar($this->andamios, $reserva)->assertSessionHasNoErrors();
        $this->devolver($this->andamios, $reserva, 2)->assertSessionHasNoErrors();

        return $reserva->fresh();
    }

    /** @return list<array<string, mixed>> todas las columnas de todos los movimientos, en orden */
    private function fotografia(): array
    {
        return DB::table('movimientos_reserva')->orderBy('id')->get()->map(fn ($fila) => (array) $fila)->all();
    }

    private function triggerSqlite(): ?string
    {
        return DB::table('sqlite_master')->where('type', 'trigger')->where('name', 'movimientos_m93_sin_borrado')->value('sql');
    }

    /**
     * Ejecuta `$paso` ('up' o 'down') de la migración contra una conexión MySQL simulada y estricta: solo admite las
     * llamadas que `$preparar` declare. El gestor real se restaura siempre, también si la migración falla.
     *
     * @param  callable(MockInterface): void  $preparar
     */
    private function enMysqlSimulado(string $paso, callable $preparar): void
    {
        $conexion = Mockery::mock(MySqlConnection::class);
        $conexion->shouldReceive('getDriverName')->andReturn('mysql');
        $preparar($conexion);
        $gestor = Mockery::mock(DatabaseManager::class);
        $gestor->shouldReceive('connection')->with(null)->andReturn($conexion);
        $migracion = $this->migracion();

        $original = DB::getFacadeRoot();
        DB::swap($gestor);
        try {
            $migracion->{$paso}();
        } finally {
            DB::swap($original);
        }
    }

    private static function consultaDeTrigger(): \Closure
    {
        return fn (string $sql) => str_contains($sql, 'information_schema.triggers') && str_contains($sql, 'trigger_schema = DATABASE()');
    }

    private static function consultaDeHistorial(): \Closure
    {
        return fn (string $sql) => str_contains($sql, 'FROM movimientos_reserva');
    }

    public function test_mysql_crea_el_trigger_cuando_no_existe(): void
    {
        $migracion = $this->migracion();

        $this->enMysqlSimulado('up', function (MockInterface $db) use ($migracion) {
            $db->shouldReceive('selectOne')->once()->with(Mockery::on(self::consultaDeTrigger()), ['movimientos_m93_sin_borrado'])->andReturnNull();
            $db->shouldReceive('unprepared')->once()->with($migracion::SENTENCIA_MYSQL)->andReturnTrue();
        });
    }

    /** @return array<string, array{object}> */
    public static function triggersPrevios(): array
    {
        return [
            'definición diferente (otro momento)' => [(object) ['momento' => 'AFTER', 'evento' => 'DELETE', 'tabla' => 'movimientos_reserva']],
            'definición diferente (otro evento)' => [(object) ['momento' => 'BEFORE', 'evento' => 'UPDATE', 'tabla' => 'movimientos_reserva']],
            'aparentemente equivalente sin migración registrada' => [(object) ['momento' => 'BEFORE', 'evento' => 'DELETE', 'tabla' => 'movimientos_reserva']],
        ];
    }

    #[DataProvider('triggersPrevios')]
    public function test_mysql_rechaza_un_trigger_previo_sin_modificarlo(object $previo): void
    {
        try {
            $this->enMysqlSimulado('up', function (MockInterface $db) use ($previo) {
                $db->shouldReceive('selectOne')->once()->with(Mockery::on(self::consultaDeTrigger()), ['movimientos_m93_sin_borrado'])->andReturn($previo);
                // Ni crear, ni reemplazar, ni borrar: ninguna sentencia de escritura llega a la base.
                $db->shouldNotReceive('unprepared', 'statement', 'affectingStatement', 'delete', 'update', 'insert');
            });
            $this->fail('La migración debía detenerse ante un trigger previo.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Ya existe el trigger movimientos_m93_sin_borrado', $e->getMessage());
            $this->assertStringContainsString('no consta como ejecutada', $e->getMessage());
            $this->assertStringContainsString("{$previo->momento} {$previo->evento} ON {$previo->tabla}", $e->getMessage());
        }
    }

    public function test_mysql_la_reversion_no_retira_la_proteccion_si_hay_historial(): void
    {
        try {
            $this->enMysqlSimulado('down', function (MockInterface $db) {
                $db->shouldReceive('selectOne')->once()->with(Mockery::on(self::consultaDeHistorial()))->andReturn((object) ['hay' => 1]);
                $db->shouldNotReceive('unprepared', 'statement', 'affectingStatement');
            });
            $this->fail('La reversión debía detenerse con historial.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no se retira para conservar el historial', $e->getMessage());
        }
    }

    public function test_mysql_la_reversion_sin_historial_retira_solo_su_trigger(): void
    {
        $this->enMysqlSimulado('down', function (MockInterface $db) {
            $db->shouldReceive('selectOne')->once()->with(Mockery::on(self::consultaDeHistorial()))->andReturnNull();
            $db->shouldReceive('unprepared')->once()->with('DROP TRIGGER IF EXISTS movimientos_m93_sin_borrado')->andReturnTrue();
        });
    }

    public function test_sqlite_con_historial_la_migracion_no_actua_y_conserva_la_proteccion(): void
    {
        $this->historialConEntregaYDevolucion();
        $antes = $this->fotografia();
        $original = $this->triggerSqlite();

        $migracion = $this->migracion();
        $migracion->down();
        $migracion->up();

        $this->assertSame($original, $this->triggerSqlite());
        $this->assertSame($antes, $this->fotografia());
        $this->expectException(QueryException::class);
        DB::table('movimientos_reserva')->delete();
    }

    public function test_la_migracion_nueva_se_ordena_despues_de_todas_las_existentes(): void
    {
        $nombres = array_map('basename', glob(database_path('migrations/*.php')));
        sort($nombres, SORT_STRING);

        // Solo migraciones de fases posteriores, revisadas, se ordenan después de esta (D-04/D-05: designaciones
        // económicas, solicitudes de pago y estado cumplido; Fase 4: medición y uso; Fase 5: códigos QR e inspecciones;
        // Fase 6: cierre financiero B-08, correcciones B-06/B-07, actuaciones contractuales preparatorias y
        // reapertura, ajustes poscierre y cierre de cancelación B-08; independencia del revisor B-11 e incidencias B-13;
        // versionado de evidencias de actividad B-15 y períodos de indisponibilidad B-25).
        $this->assertSame(['2027_11_01_000001_crear_designaciones_economicas_d04.php', '2027_11_01_000002_crear_solicitudes_pago_d05.php',
            '2027_11_01_000003_preparar_estado_cumplido_d05.php', '2027_12_01_000001_crear_medicion_y_uso_d03_d08.php',
            '2028_01_10_000001_crear_codigos_qr_d09.php', '2028_01_20_000001_crear_inspecciones_dinamicas.php',
            '2028_02_01_000001_habilitar_cierre_financiero_b08.php', '2028_02_02_000001_crear_autorizaciones_anulacion_cierre_compromiso.php',
            '2028_03_01_000001_habilitar_correcciones_pago_b06.php', '2028_03_01_000002_habilitar_cumplimiento_compromisos_b07.php',
            '2028_03_02_000001_contratacion_independiente_d06.php', '2028_03_03_000001_preparar_actuaciones_contractuales.php',
            '2028_04_01_000001_habilitar_reapertura_poscierre_cancelacion_b08.php',
            '2028_05_01_000001_independencia_revisor_incidencias_ordenes_b11_b13.php',
            '2028_05_01_000001_versionar_evidencias_actividad_b15.php',
            '2028_06_01_000001_solicitudes_prestamo_recursos_b17.php',
            '2028_07_01_000001_reapertura_solicitante_cierre_sin_intervencion_b19_b20.php',
            '2028_07_01_000002_rectificaciones_verificacion_ticket_b28.php',
            '2028_08_01_000001_crear_periodos_indisponibilidad_b25.php', '2028_09_01_000001_vincular_intervenciones_periodo_b26.php',
            '2028_10_01_000001_crear_infraestructura_mantenimientos_presupuesto_anual.php',
            '2028_11_01_000001_agregar_responsable_externo_activos.php',
            '2028_12_01_000001_agregar_justificacion_mixta_proyectos.php',
            '2028_12_02_000001_agregar_infraestructura_tickets.php', '2028_12_03_000001_vincular_tareas_trabajo_con_actividades.php',
            '2028_12_05_000001_crear_inventario_materiales.php', '2028_12_06_000001_crear_adquisiciones.php',
            '2028_12_07_000001_ampliar_inventario_etapa2.php', '2028_12_07_000002_ampliar_adquisiciones_etapa2.php',
            '2028_12_08_000001_crear_registros_tiempo.php', '2028_12_09_000001_crear_cuadrillas_y_ausencias.php',
            '2028_12_10_000001_crear_politicas_sla.php', '2028_12_11_000001_agregar_verificacion_dos_pasos.php',
            '2028_12_12_000001_crear_documentos_activo.php', '2028_12_13_000001_agregar_permiso_trabajo.php',
            '2028_12_14_000001_crear_especialidades_tecnicas.php', '2028_12_15_000001_crear_encuestas_y_origenes_compra.php',
            '2028_12_16_000001_agregar_sla_mantenimientos.php', '2029_01_01_000001_organizar_por_infraestructura.php', '2029_01_02_000001_ciclo_mantenimiento_revision.php', '2029_01_03_000001_operadores_tarea_trabajo.php', '2029_01_04_000001_tickets_simplificados.php', '2029_01_05_000001_inventario_por_infraestructura.php', '2029_01_06_000001_solicitudes_material.php', '2029_01_07_000001_defectos_material.php', '2029_01_08_000001_transferencias_solicitadas.php', '2029_01_09_000001_reclamos_proveedor.php', '2029_01_10_000001_finanzas_por_infraestructura.php', '2029_01_11_000001_proyectos_infraestructura.php', '2029_01_12_000001_avisos_riesgo.php'],
            array_values(array_slice($nombres, array_search(self::MIGRACION, $nombres, true) + 1)));
        $this->assertGreaterThan(0, strcmp(self::MIGRACION, '2027_10_15_000001_crear_notificaciones_m112.php'));
    }

    public function test_sqlite_conserva_el_trigger_de_m93_y_la_migracion_no_lo_duplica_ni_lo_retira(): void
    {
        $original = $this->triggerSqlite();
        $this->assertNotNull($original);
        $this->assertStringContainsString('BEFORE DELETE ON movimientos_reserva', $original);

        $migracion = $this->migracion();
        $migracion->up();
        $migracion->down();
        $migracion->up();

        $this->assertSame($original, $this->triggerSqlite());
        $this->assertSame(1, DB::table('sqlite_master')->where('type', 'trigger')->where('tbl_name', 'movimientos_reserva')->where('name', 'like', '%sin_borrado')->count());
    }

    public function test_la_base_rechaza_cualquier_borrado_y_el_historial_queda_intacto(): void
    {
        $this->historialConEntregaYDevolucion();
        $antes = $this->fotografia();
        $this->assertCount(2, $antes);

        $intentos = [
            'DELETE por id' => fn () => DB::table('movimientos_reserva')->where('id', $antes[1]['id'])->delete(),
            'DELETE masivo' => fn () => DB::table('movimientos_reserva')->delete(),
            'Eloquent delete' => fn () => MovimientoReserva::query()->findOrFail($antes[0]['id'])->delete(),
            'DELETE por reserva' => fn () => MovimientoReserva::query()->where('reserva_id', $antes[0]['reserva_id'])->delete(),
        ];
        foreach ($intentos as $nombre => $intento) {
            try {
                $intento();
                $this->fail("La base debía rechazar: {$nombre}.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('el historial de movimientos no se elimina', $e->getMessage(), $nombre);
            }
        }

        $this->assertSame($antes, $this->fotografia());
    }

    public function test_entrega_devoluciones_parcial_y_total_y_codigos_siguen_funcionando(): void
    {
        $reserva = $this->historialConEntregaYDevolucion();
        $this->assertSame(EstadoReserva::EnUso, $reserva->estado);

        $this->devolver($this->andamios, $reserva, 4)->assertSessionHasNoErrors();

        $movimientos = MovimientoReserva::query()->where('reserva_id', $reserva->id)->orderBy('id')->get();
        $this->assertSame([TipoMovimientoReserva::Entrega, TipoMovimientoReserva::Devolucion, TipoMovimientoReserva::Devolucion], $movimientos->pluck('tipo')->all());
        $this->assertSame([6, 2, 4], $movimientos->pluck('cantidad')->all());
        $this->assertSame([6, 4, 0], $movimientos->pluck('pendiente_despues')->all());
        // El código se asigna con un UPDATE inmediatamente después del INSERT: la protección no debe impedirlo.
        foreach ($movimientos as $movimiento) {
            $this->assertMatchesRegularExpression('/^MOV-\d{4}-\d{5}$/', $movimiento->codigo);
        }
        $reserva->refresh();
        $this->assertSame(EstadoReserva::Liberada, $reserva->estado);
        $this->assertSame(6, $reserva->cantidad_devuelta);
    }

    public function test_reenviar_la_misma_devolucion_no_duplica_movimientos(): void
    {
        $reserva = $this->historialConEntregaYDevolucion();
        $token = (string) Str::uuid();

        $this->devolver($this->andamios, $reserva, 1, $token)->assertSessionHasNoErrors();
        $this->devolver($this->andamios, $reserva, 1, $token)->assertSessionHasNoErrors();

        $this->assertSame(1, MovimientoReserva::query()->where('token_envio', $token)->count());
        $this->assertSame(3, $reserva->fresh()->cantidad_devuelta);
        $this->assertSame(3, MovimientoReserva::query()->where('reserva_id', $reserva->id)->count());
    }

    public function test_un_borrado_rechazado_revierte_la_transaccion_sin_escrituras_parciales_ni_auditoria(): void
    {
        $reserva = $this->historialConEntregaYDevolucion();
        $antes = $this->fotografia();
        $eventos = DB::table('eventos_auditoria')->count();
        $estado = $reserva->only(['estado', 'cantidad_devuelta']);

        try {
            DB::transaction(function () use ($reserva, $antes) {
                // Escrituras acompañantes que un borrado indebido podría arrastrar.
                DB::table('reservas_recursos')->where('id', $reserva->id)->update(['cantidad_devuelta' => 0]);
                DB::table('eventos_auditoria')->insert(['accion' => 'recurso.movimiento_eliminado', 'actor_id' => $this->laura->id, 'created_at' => now()]);
                DB::table('movimientos_reserva')->where('id', $antes[1]['id'])->delete();
            });
            $this->fail('La transacción debía fallar.');
        } catch (QueryException) {
        }

        $this->assertSame($antes, $this->fotografia());
        $this->assertSame($eventos, DB::table('eventos_auditoria')->count());
        $this->assertFalse(DB::table('eventos_auditoria')->where('accion', 'recurso.movimiento_eliminado')->exists());
        $this->assertSame($estado, $reserva->fresh()->only(['estado', 'cantidad_devuelta']));
    }

    public function test_la_sentencia_mysql_protege_solo_el_borrado_con_el_mismo_mensaje_que_sqlite(): void
    {
        $migracion = $this->migracion();
        $sentencia = $migracion::SENTENCIA_MYSQL;

        $this->assertSame('movimientos_m93_sin_borrado', $migracion::TRIGGER);
        $this->assertStringContainsString('CREATE TRIGGER movimientos_m93_sin_borrado BEFORE DELETE ON movimientos_reserva FOR EACH ROW', $sentencia);
        $this->assertStringContainsString("SIGNAL SQLSTATE '45000'", $sentencia);
        $this->assertStringNotContainsString('UPDATE', $sentencia);
        $this->assertStringNotContainsString('INSERT', $sentencia);
        $this->assertStringContainsString('el historial de movimientos no se elimina', $this->triggerSqlite());
        $this->assertStringContainsString('el historial de movimientos no se elimina', $sentencia);
    }

    public function test_la_migracion_m93_sigue_sin_revertirse_con_movimientos(): void
    {
        $this->historialConEntregaYDevolucion();
        $this->expectException(RuntimeException::class);
        (require database_path('migrations/2027_07_03_000001_movimientos_reservas_m93.php'))->down();
    }
}
