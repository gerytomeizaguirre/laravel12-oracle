<?php

namespace Tests\Feature\Ordenes;

use App\Models\Actividad;
use App\Models\Tarea;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** M5.2: ampliación `token_envio` (envíos únicos) sobre datos existentes, reversión y SQL para MySQL. */
class MigracionEnvioUnicoTest extends TestCase
{
    private const RUTA = 'database/migrations/2026_12_09_000001_agregar_token_envio_a_ordenes_y_actividades.php';

    private const TABLAS = ['operaciones', 'actividades', 'tareas', 'operacion_transiciones', 'eventos_auditoria'];

    private function instantanea(): array
    {
        $estado = [];
        foreach (self::TABLAS as $tabla) {
            $estado[$tabla] = [Schema::getColumnListing($tabla), DB::table($tabla)->orderBy('id')->get()->map(fn ($f) => (array) $f)->all()];
        }

        return $estado;
    }

    public function test_ampliacion_conserva_datos_admite_varios_nulos_y_la_reversion_restaura_el_esquema(): void
    {
        foreach (glob(database_path('migrations/*.php')) as $archivo) {
            if (strcmp(basename($archivo), '2026_12_09') < 0) {
                $this->artisan('migrate', ['--path' => 'database/migrations/'.basename($archivo)])->assertSuccessful();
            }
        }
        // Registros anteriores con contexto M5.1 incluido.
        $actividad = Actividad::factory()->create();
        Actividad::factory()->en($actividad->operacion, $actividad->responsable)->create();
        Tarea::factory()->create(['actividad_id' => $actividad->id]);
        $antes = $this->instantanea();

        $this->artisan('migrate', ['--path' => self::RUTA])->assertSuccessful();
        $despues = $this->instantanea();
        foreach (self::TABLAS as $tabla) {
            $nuevas = in_array($tabla, ['operaciones', 'actividades'], true) ? ['token_envio'] : [];
            $this->assertSame(array_merge($antes[$tabla][0], $nuevas), $despues[$tabla][0], $tabla);
            $this->assertSame($antes[$tabla][1], array_map(fn ($f) => array_diff_key($f, array_flip($nuevas)), $despues[$tabla][1]), $tabla);
        }
        // Varios registros anteriores con NULL conviven con el índice único; un identificador repetido no.
        $this->assertSame(2, DB::table('actividades')->whereNull('token_envio')->count());
        DB::table('actividades')->where('id', $actividad->id)->update(['token_envio' => '7f1c3c3e-1111-4a2b-9c3d-000000000001']);
        try {
            DB::table('actividades')->where('id', '!=', $actividad->id)->update(['token_envio' => '7f1c3c3e-1111-4a2b-9c3d-000000000001']);
            $this->fail('El identificador de envío debía ser único');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }
        DB::table('actividades')->update(['token_envio' => null]);

        (require base_path(self::RUTA))->down();
        $this->assertEquals($antes, $this->instantanea());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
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
            $subir = implode("\n", array_column($conexion->pretend(fn () => $migracion->up()), 'query'));
            $bajar = implode("\n", array_column($conexion->pretend(fn () => $migracion->down()), 'query'));
        } finally {
            config(['database.default' => $anterior]);
        }

        $this->assertSame("alter table `operaciones` add `token_envio` varchar(36) null\n"
            ."alter table `operaciones` add unique `operaciones_token_envio_unique`(`token_envio`)\n"
            ."alter table `actividades` add `token_envio` varchar(36) null\n"
            .'alter table `actividades` add unique `actividades_token_envio_unique`(`token_envio`)', $subir);
        $this->assertSame("alter table `actividades` drop index `actividades_token_envio_unique`\n"
            ."alter table `actividades` drop `token_envio`\n"
            ."alter table `operaciones` drop index `operaciones_token_envio_unique`\n"
            .'alter table `operaciones` drop `token_envio`', $bajar);
    }
}
