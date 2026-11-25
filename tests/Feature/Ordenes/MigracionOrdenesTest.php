<?php

namespace Tests\Feature\Ordenes;

use App\Models\Actividad;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\Tarea;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigracionOrdenesTest extends TestCase
{
    private const RUTA = 'database/migrations/2026_12_02_000001_vincular_ordenes_con_contexto_y_catalogo.php';

    private const TABLAS = ['users', 'areas', 'operaciones', 'operacion_transiciones', 'actividades', 'actividad_transiciones', 'tareas',
        'actividad_notas', 'evidencias', 'recursos', 'reservas_recursos', 'procesos', 'subareas', 'proceso_usuario', 'tipos_activo',
        'proceso_tipo_activo', 'activos', 'catalogo_actividades', 'versiones_catalogo_actividad', 'criterios_version_actividad',
        'aplicaciones_catalogo', 'eventos_auditoria'];

    /** @return array{proceso: int, otro: int, subarea: int, ajena: int, activo: int, activoAjeno: int, plantilla: int, version: int, otraPlantilla: int} */
    private function datosAnteriores(): array
    {
        $actividad = Actividad::factory()->create();
        Tarea::factory()->create(['actividad_id' => $actividad->id]);
        $recurso = Recurso::factory()->en($actividad->operacion->area)->create();
        Reserva::factory()->create(['recurso_id' => $recurso->id, 'operacion_id' => $actividad->operacion_id]);
        $proceso = DB::table('procesos')->insertGetId(['codigo' => 'PR-01', 'nombre' => 'Proceso']);
        $otro = DB::table('procesos')->insertGetId(['codigo' => 'PR-02', 'nombre' => 'Otro']);
        $subarea = DB::table('subareas')->insertGetId(['proceso_id' => $proceso, 'codigo' => 'SUB-01', 'nombre' => 'Subárea']);
        $ajena = DB::table('subareas')->insertGetId(['proceso_id' => $otro, 'codigo' => 'SUB-02', 'nombre' => 'Ajena']);
        $tipo = DB::table('tipos_activo')->insertGetId(['codigo' => 'GEN', 'nombre' => 'Generadores']);
        DB::table('proceso_tipo_activo')->insert([['proceso_id' => $proceso, 'tipo_activo_id' => $tipo], ['proceso_id' => $otro, 'tipo_activo_id' => $tipo]]);
        $activo = DB::table('activos')->insertGetId(['codigo' => 'GEN-01', 'nombre' => 'Generador', 'tipo_activo_id' => $tipo, 'proceso_id' => $proceso, 'subarea_id' => $subarea]);
        $activoAjeno = DB::table('activos')->insertGetId(['codigo' => 'GEN-02', 'nombre' => 'Ajeno', 'tipo_activo_id' => $tipo, 'proceso_id' => $otro]);
        $plantilla = DB::table('catalogo_actividades')->insertGetId(['codigo' => 'INSP']);
        $version = DB::table('versiones_catalogo_actividad')->insertGetId(['catalogo_actividad_id' => $plantilla, 'numero' => 1, 'nombre' => 'Inspección', 'periodicidad' => 'bajo_demanda']);
        DB::table('criterios_version_actividad')->insert(['version_id' => $version, 'orden' => 1, 'descripcion' => 'Medir']);
        DB::table('aplicaciones_catalogo')->insert(['catalogo_actividad_id' => $plantilla, 'nivel' => 'proceso', 'proceso_id' => $proceso, 'clave_alcance' => 'proceso:'.$proceso]);
        $otraPlantilla = DB::table('catalogo_actividades')->insertGetId(['codigo' => 'LIMP']);
        DB::table('versiones_catalogo_actividad')->insert(['catalogo_actividad_id' => $otraPlantilla, 'numero' => 1, 'nombre' => 'Limpieza', 'periodicidad' => 'bajo_demanda']);
        DB::table('eventos_auditoria')->insert(['accion' => 'anterior.conservada', 'campos' => '[]', 'created_at' => now()]);

        return compact('proceso', 'otro', 'subarea', 'ajena', 'activo', 'activoAjeno', 'plantilla', 'version', 'otraPlantilla');
    }

    /** @return array<string, array{0: list<string>, 1: array}> */
    private function instantanea(): array
    {
        $estado = [];
        foreach (self::TABLAS as $tabla) {
            $estado[$tabla] = [Schema::getColumnListing($tabla), DB::table($tabla)->orderBy(Schema::hasColumn($tabla, 'id') ? 'id' : 'proceso_id')->get()->map(fn ($f) => (array) $f)->all()];
        }

        return $estado;
    }

    public function test_ampliacion_conserva_registros_anteriores_y_la_reversion_restaura_el_esquema(): void
    {
        foreach (glob(database_path('migrations/*.php')) as $archivo) {
            if (strcmp(basename($archivo), '2026_12_02') < 0) {
                $this->artisan('migrate', ['--path' => 'database/migrations/'.basename($archivo)])->assertSuccessful();
            }
        }
        $this->datosAnteriores();
        $antes = $this->instantanea();

        $this->artisan('migrate', ['--path' => self::RUTA])->assertSuccessful();
        $despues = $this->instantanea();
        foreach (self::TABLAS as $tabla) {
            $nuevas = ['operaciones' => ['proceso_id', 'subarea_id', 'activo_id'], 'actividades' => ['catalogo_actividad_id', 'version_catalogo_actividad_id']][$tabla] ?? [];
            // Mismas columnas anteriores (más las nuevas al final) y mismas filas, con las columnas nuevas en null.
            $this->assertSame(array_merge($antes[$tabla][0], $nuevas), $despues[$tabla][0], $tabla);
            $this->assertSame($antes[$tabla][1], array_map(fn ($f) => array_diff_key($f, array_flip($nuevas)), $despues[$tabla][1]), $tabla);
            foreach ($despues[$tabla][1] as $fila) {
                foreach ($nuevas as $columna) {
                    $this->assertNull($fila[$columna]);
                }
            }
        }
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));

        $this->artisan('migrate:rollback', ['--path' => self::RUTA, '--step' => 1])->assertSuccessful();
        $this->assertEquals($antes, $this->instantanea());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        $this->artisan('migrate', ['--path' => self::RUTA])->assertSuccessful();
    }

    /**
     * Sin servidor MySQL disponible, se compila la migración con la gramática MySQL en modo simulación y se
     * comprueba el SQL: nombres ≤ 64, sin duplicados, índices antes de las claves, destinos compuestos únicos
     * y una reversión que elimina por nombre exactamente lo creado.
     */
    public function test_sql_generado_para_mysql_es_coherente(): void
    {
        config(['database.connections.mysql_revision' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '1', 'database' => 'sigo',
            'username' => 'revision', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'engine' => 'InnoDB']]);
        $migracion = require base_path(self::RUTA);
        $conexion = DB::connection('mysql_revision');
        $anterior = config('database.default');
        config(['database.default' => 'mysql_revision']);
        try {
            $subir = array_column($conexion->pretend(fn () => $migracion->up()), 'query');
            $bajar = array_column($conexion->pretend(fn () => $migracion->down()), 'query');
        } finally {
            config(['database.default' => $anterior]);
        }
        $todo = implode("\n", $subir);

        preg_match_all('/(?:add constraint|add unique|add index) `([^`]+)`/', $todo, $m);
        $creados = $m[1];
        // 3 únicos de destino + 5 índices de origen + 8 claves (5 simples y 3 compuestas).
        $this->assertCount(16, $creados, $todo);
        if (getenv('SIGO_MOSTRAR_SQL')) {
            fwrite(STDERR, $todo."\n-- reversión --\n".implode("\n", $bajar)."\n");
        }
        $this->assertSame(array_unique($creados), $creados);
        foreach ($creados as $nombre) {
            $this->assertLessThanOrEqual(64, strlen($nombre), $nombre);
        }
        // Cada índice de origen se crea antes que la clave que lo usa.
        foreach (['operaciones_subarea_proceso', 'operaciones_activo_proceso', 'actividades_version_plantilla'] as $base) {
            $this->assertLessThan(strpos($todo, "`{$base}_foreign`"), strpos($todo, "`{$base}_index`"));
        }
        // Destinos compuestos completos y únicos.
        $this->assertStringContainsString('foreign key (`subarea_id`, `proceso_id`) references `subareas` (`id`, `proceso_id`) on delete restrict', $todo);
        $this->assertStringContainsString('foreign key (`activo_id`, `proceso_id`) references `activos` (`id`, `proceso_id`) on delete restrict', $todo);
        $this->assertStringContainsString('references `versiones_catalogo_actividad` (`id`, `catalogo_actividad_id`) on delete restrict', $todo);
        $this->assertStringContainsString('add unique `subareas_id_proceso_unique`(`id`, `proceso_id`)', $todo);
        // Columnas anulables, sin NOT NULL nuevos.
        $this->assertSame(5, preg_match_all('/add `\w+` bigint unsigned null/', $todo));
        $this->assertStringNotContainsString('not null', $todo);

        // La reversión elimina por nombre cada clave e índice creados, y las claves antes que sus índices.
        $reversion = implode("\n", $bajar);
        foreach ($creados as $nombre) {
            $this->assertMatchesRegularExpression('/drop (foreign key|index) `'.$nombre.'`/', $reversion, $nombre);
        }
        $this->assertLessThan(strpos($reversion, 'drop index `operaciones_subarea_proceso_index`'), strpos($reversion, 'drop foreign key `operaciones_subarea_proceso_foreign`'));
        $this->assertLessThan(strpos($reversion, 'drop index `subareas_id_proceso_unique`'), strpos($reversion, 'drop foreign key `operaciones_subarea_proceso_foreign`'));
    }

    public function test_la_base_rechaza_contextos_cruzados_y_versiones_de_otra_plantilla(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $d = $this->datosAnteriores();
        $operacion = (int) DB::table('operaciones')->value('id');
        $actividad = (int) DB::table('actividades')->value('id');
        $orden = fn (array $valores) => DB::table('operaciones')->where('id', $operacion)->update($valores);

        // Combinaciones coherentes (con y sin subárea/activo) y registros anteriores sin contexto.
        $orden(['proceso_id' => $d['proceso'], 'subarea_id' => $d['subarea'], 'activo_id' => $d['activo']]);
        $orden(['proceso_id' => $d['proceso'], 'subarea_id' => null, 'activo_id' => null]);
        $orden(['proceso_id' => null, 'subarea_id' => null, 'activo_id' => null]);
        DB::table('actividades')->where('id', $actividad)->update(['catalogo_actividad_id' => $d['plantilla'], 'version_catalogo_actividad_id' => $d['version']]);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));

        foreach ([
            // Con NULL en la otra columna la clave compuesta no se evalúa (MATCH SIMPLE), pero la simple sí.
            fn () => $orden(['proceso_id' => null, 'subarea_id' => 99999]),
            fn () => $orden(['proceso_id' => null, 'activo_id' => 99999]),
            fn () => DB::table('actividades')->where('id', $actividad)->update(['catalogo_actividad_id' => null, 'version_catalogo_actividad_id' => 99999]),
            fn () => $orden(['proceso_id' => $d['proceso'], 'subarea_id' => $d['ajena']]),
            fn () => $orden(['proceso_id' => $d['proceso'], 'activo_id' => $d['activoAjeno']]),
            fn () => $orden(['proceso_id' => 99999]),
            fn () => $orden(['proceso_id' => $d['proceso'], 'activo_id' => 99999]),
            fn () => DB::table('actividades')->where('id', $actividad)->update(['catalogo_actividad_id' => $d['otraPlantilla'], 'version_catalogo_actividad_id' => $d['version']]),
            fn () => DB::table('actividades')->where('id', $actividad)->update(['catalogo_actividad_id' => 99999]),
        ] as $i => $accion) {
            try {
                DB::transaction($accion);
                $this->fail("La base debía rechazar la escritura #{$i}");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        // Límite documentado: con proceso NULL la base acepta una subárea existente de cualquier proceso; lo impide
        // ResolverContextoOperacion (cubierto en OrdenesTrabajoTest). Se restablece enseguida.
        $orden(['proceso_id' => null, 'subarea_id' => $d['ajena'], 'activo_id' => null]);
        $orden(['subarea_id' => null]);

        // Con una orden asociada, la base impide mover el activo a otro proceso o borrar lo referenciado.
        $orden(['proceso_id' => $d['proceso'], 'subarea_id' => $d['subarea'], 'activo_id' => $d['activo']]);
        foreach ([
            fn () => DB::table('activos')->where('id', $d['activo'])->update(['proceso_id' => $d['otro'], 'subarea_id' => null]),
            fn () => DB::table('activos')->where('id', $d['activo'])->delete(),
            fn () => DB::table('subareas')->where('id', $d['subarea'])->delete(),
            fn () => DB::table('versiones_catalogo_actividad')->where('id', $d['version'])->delete(),
        ] as $i => $accion) {
            try {
                DB::transaction($accion);
                $this->fail("La base debía conservar la referencia #{$i}");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
