<?php

namespace Tests\Feature\Ordenes;

use App\Enums\EstadoOperacion;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** M5.3: tablas nuevas de autorización sobre datos existentes, reversión con conservación y SQL para MySQL. */
class MigracionAutorizacionesTest extends TestCase
{
    private const RUTA = 'database/migrations/2026_12_16_000001_crear_autorizaciones_de_ordenes.php';

    private const TABLAS = ['areas', 'users', 'operaciones', 'actividades', 'operacion_transiciones', 'eventos_auditoria'];

    private function instantanea(): array
    {
        $estado = [];
        foreach (self::TABLAS as $tabla) {
            $estado[$tabla] = [Schema::getColumnListing($tabla), DB::table($tabla)->orderBy('id')->get()->map(fn ($f) => (array) $f)->all()];
        }

        return $estado;
    }

    public function test_crea_tablas_sin_alterar_datos_previos_y_la_reversion_conserva_historial(): void
    {
        foreach (glob(database_path('migrations/*.php')) as $archivo) {
            if (strcmp(basename($archivo), '2026_12_16') < 0) {
                $this->artisan('migrate', ['--path' => 'database/migrations/'.basename($archivo)])->assertSuccessful();
            }
        }
        // Órdenes anteriores en distintos estados, con actividades.
        $actividad = Actividad::factory()->create();
        Operacion::factory()->en($actividad->operacion->area, $actividad->operacion->supervisor)->estado(EstadoOperacion::EnEjecucion)->create();
        Operacion::factory()->en($actividad->operacion->area, $actividad->operacion->supervisor)->estado(EstadoOperacion::Planificada)->create();
        $antes = $this->instantanea();

        $this->artisan('migrate', ['--path' => self::RUTA])->assertSuccessful();
        $this->assertEquals($antes, $this->instantanea());
        $this->assertTrue(Schema::hasTable('aprobadores_area') && Schema::hasTable('solicitudes_autorizacion'));
        $this->assertSame(0, DB::table('solicitudes_autorizacion')->count());

        // Numeración única por orden y tipo.
        $fila = ['operacion_id' => $actividad->operacion_id, 'tipo' => 'tecnica', 'numero' => 1, 'estado' => 'pendiente',
            'huella' => str_repeat('a', 64), 'alcance' => '{}', 'solicitada_por_id' => $actividad->operacion->supervisor_id];
        DB::table('solicitudes_autorizacion')->insert($fila);
        try {
            DB::table('solicitudes_autorizacion')->insert($fila);
            $this->fail('El número de solicitud debía ser único por orden y tipo');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        // Con historial registrado, la reversión se detiene sin borrar nada.
        try {
            (require base_path(self::RUTA))->down();
            $this->fail('La reversión debía detenerse con historial registrado');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no se revierte', $e->getMessage());
        }
        $this->assertSame(1, DB::table('solicitudes_autorizacion')->count());

        // Vacías, la reversión restaura el esquema anterior.
        DB::table('solicitudes_autorizacion')->delete();
        (require base_path(self::RUTA))->down();
        $this->assertFalse(Schema::hasTable('solicitudes_autorizacion') || Schema::hasTable('aprobadores_area'));
        $this->assertEquals($antes, $this->instantanea());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_designacion_unica_por_area_y_usuario(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $area = Area::factory()->create();
        $usuario = User::factory()->rol('supervisor')->create();
        DB::table('aprobadores_area')->insert(['area_id' => $area->id, 'user_id' => $usuario->id, 'activo' => true]);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('aprobadores_area')->insert(['area_id' => $area->id, 'user_id' => $usuario->id, 'activo' => false]);
    }

    public function test_sql_generado_para_mysql_es_coherente(): void
    {
        config(['database.connections.mysql_revision' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '1', 'database' => 'sigo',
            'username' => 'revision', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'engine' => 'InnoDB']]);
        $migracion = require base_path(self::RUTA);
        $conexion = DB::connection('mysql_revision');
        $anterior = config('database.default');
        config(['database.default' => 'mysql_revision']);
        try {
            $sql = implode("\n", array_column($conexion->pretend(fn () => $migracion->up()), 'query'));
        } finally {
            config(['database.default' => $anterior]);
        }

        foreach ([
            'create table `aprobadores_area`', 'create table `solicitudes_autorizacion`', '`huella` char(64) not null', '`alcance` json not null',
            'add unique `aprobadores_area_unico`(`area_id`, `user_id`)', 'add unique `solicitudes_autorizacion_numero_unico`(`operacion_id`, `tipo`, `numero`)',
            'foreign key (`operacion_id`) references `operaciones` (`id`) on delete restrict',
            'foreign key (`reenvio_de_id`) references `solicitudes_autorizacion` (`id`) on delete restrict',
        ] as $fragmento) {
            $this->assertStringContainsString($fragmento, $sql);
        }
        $this->assertStringNotContainsString('alter table `operaciones`', $sql);
        $this->assertStringNotContainsString('drop', $sql);
    }
}
