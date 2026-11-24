<?php

namespace Tests\Feature\Catalogo;

use App\Models\Actividad;
use App\Models\Recurso;
use App\Models\Tarea;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigracionCatalogoTest extends TestCase
{
    private const RUTA = 'database/migrations/2026_12_01_000001_crear_catalogo_actividades.php';

    private const TABLAS = ['catalogo_actividades', 'versiones_catalogo_actividad', 'criterios_version_actividad', 'aplicaciones_catalogo'];

    public function test_ampliacion_y_reversion_no_alteran_esquema_ni_filas_anteriores(): void
    {
        foreach (glob(database_path('migrations/*.php')) as $archivo) {
            if (strcmp(basename($archivo), '2026_12_01') < 0) {
                $this->artisan('migrate', ['--path' => 'database/migrations/'.basename($archivo)])->assertSuccessful();
            }
        }
        $actividad = Actividad::factory()->create();
        Tarea::factory()->create(['actividad_id' => $actividad->id]);
        Recurso::factory()->en($actividad->operacion->area)->create();
        $proceso = DB::table('procesos')->insertGetId(['codigo' => 'PR-01', 'nombre' => 'Proceso']);
        $subarea = DB::table('subareas')->insertGetId(['proceso_id' => $proceso, 'codigo' => 'SUB-01', 'nombre' => 'Subárea']);
        $tipo = DB::table('tipos_activo')->insertGetId(['codigo' => 'GEN', 'nombre' => 'Generadores']);
        DB::table('proceso_tipo_activo')->insert(['proceso_id' => $proceso, 'tipo_activo_id' => $tipo]);
        $activo = DB::table('activos')->insertGetId(['codigo' => 'GEN-01', 'nombre' => 'Generador', 'tipo_activo_id' => $tipo, 'proceso_id' => $proceso]);
        DB::table('eventos_auditoria')->insert(['accion' => 'anterior.conservada', 'campos' => '[]', 'created_at' => now()]);
        $tablas = ['users', 'areas', 'operaciones', 'actividades', 'tareas', 'actividad_notas', 'evidencias', 'recursos', 'reservas_recursos',
            'procesos', 'subareas', 'proceso_usuario', 'tipos_activo', 'proceso_tipo_activo', 'activos', 'eventos_auditoria'];
        $antes = [];
        foreach ($tablas as $tabla) {
            $antes[$tabla] = [Schema::getColumnListing($tabla), DB::table($tabla)->get()->toArray()];
        }

        $this->artisan('migrate', ['--path' => self::RUTA])->assertSuccessful();
        foreach ($tablas as $tabla) {
            $this->assertEquals($antes[$tabla], [Schema::getColumnListing($tabla), DB::table($tabla)->get()->toArray()]);
        }
        foreach (self::TABLAS as $tabla) {
            $this->assertDatabaseCount($tabla, 0);
        }
        $this->assertFalse(Schema::hasColumn('actividades', 'catalogo_actividad_id'));

        // Datos NUEVOS descartables solo en :memory:, para comprobar el orden del down y las FK.
        $plantilla = DB::table('catalogo_actividades')->insertGetId(['codigo' => 'INSP']);
        $version = DB::table('versiones_catalogo_actividad')->insertGetId(['catalogo_actividad_id' => $plantilla, 'numero' => 1,
            'nombre' => 'Inspección', 'periodicidad' => 'bajo_demanda']);
        DB::table('criterios_version_actividad')->insert(['version_id' => $version, 'orden' => 1, 'descripcion' => 'Medir']);
        DB::table('aplicaciones_catalogo')->insert(['catalogo_actividad_id' => $plantilla, 'nivel' => 'activo', 'proceso_id' => $proceso,
            'activo_id' => $activo, 'clave_alcance' => 'activo:'.$activo]);
        DB::table('aplicaciones_catalogo')->insert(['catalogo_actividad_id' => $plantilla, 'nivel' => 'subarea', 'proceso_id' => $proceso,
            'subarea_id' => $subarea, 'clave_alcance' => 'subarea:'.$subarea]);
        $this->artisan('migrate:rollback', ['--path' => self::RUTA, '--step' => 1])->assertSuccessful();
        foreach (self::TABLAS as $tabla) {
            $this->assertFalse(Schema::hasTable($tabla));
        }
        foreach ($tablas as $tabla) {
            $this->assertEquals($antes[$tabla], [Schema::getColumnListing($tabla), DB::table($tabla)->get()->toArray()]);
        }
        $this->artisan('migrate', ['--path' => self::RUTA])->assertSuccessful();
        $this->assertDatabaseCount('catalogo_actividades', 0);
    }

    public function test_base_impone_unicidad_valores_por_defecto_y_restricciones_de_integridad(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $proceso = DB::table('procesos')->insertGetId(['codigo' => 'PR-01', 'nombre' => 'Proceso']);
        $plantilla = DB::table('catalogo_actividades')->insertGetId(['codigo' => 'INSP']);
        $version = DB::table('versiones_catalogo_actividad')->insertGetId(['catalogo_actividad_id' => $plantilla, 'numero' => 1,
            'nombre' => 'Inspección', 'periodicidad' => 'tiempo', 'tiempo_unidad' => 'meses', 'tiempo_intervalo' => 3]);
        DB::table('criterios_version_actividad')->insert(['version_id' => $version, 'orden' => 1, 'descripcion' => 'Medir']);
        DB::table('aplicaciones_catalogo')->insert(['catalogo_actividad_id' => $plantilla, 'nivel' => 'proceso', 'proceso_id' => $proceso,
            'clave_alcance' => 'proceso:'.$proceso]);
        $this->assertSame(1, (int) DB::table('catalogo_actividades')->value('activo'));
        $this->assertSame(0, (int) DB::table('versiones_catalogo_actividad')->value('evidencia_requerida'));
        $this->assertSame(1, (int) DB::table('criterios_version_actividad')->value('obligatorio'));
        $this->assertSame(1, (int) DB::table('aplicaciones_catalogo')->value('activo'));
        $this->assertSame(3, (int) DB::table('versiones_catalogo_actividad')->value('tiempo_intervalo'));

        foreach ([
            fn () => DB::table('catalogo_actividades')->insert(['codigo' => 'INSP']),
            fn () => DB::table('versiones_catalogo_actividad')->insert(['catalogo_actividad_id' => $plantilla, 'numero' => 1, 'nombre' => 'Dup', 'periodicidad' => 'uso']),
            fn () => DB::table('versiones_catalogo_actividad')->insert(['catalogo_actividad_id' => 99999, 'numero' => 1, 'nombre' => 'X', 'periodicidad' => 'uso']),
            fn () => DB::table('criterios_version_actividad')->insert(['version_id' => $version, 'orden' => 1, 'descripcion' => 'Dup']),
            fn () => DB::table('criterios_version_actividad')->insert(['version_id' => 99999, 'orden' => 1, 'descripcion' => 'X']),
            fn () => DB::table('aplicaciones_catalogo')->insert(['catalogo_actividad_id' => $plantilla, 'nivel' => 'proceso', 'proceso_id' => $proceso,
                'clave_alcance' => 'proceso:'.$proceso]),
            fn () => DB::table('aplicaciones_catalogo')->insert(['catalogo_actividad_id' => $plantilla, 'nivel' => 'proceso', 'proceso_id' => 99999, 'clave_alcance' => 'p:9']),
            fn () => DB::table('aplicaciones_catalogo')->insert(['catalogo_actividad_id' => $plantilla, 'nivel' => 'subarea', 'proceso_id' => $proceso,
                'subarea_id' => 99999, 'clave_alcance' => 's:9']),
            fn () => DB::table('aplicaciones_catalogo')->insert(['catalogo_actividad_id' => $plantilla, 'nivel' => 'activo', 'proceso_id' => $proceso,
                'activo_id' => 99999, 'clave_alcance' => 'a:9']),
            fn () => DB::table('catalogo_actividades')->where('id', $plantilla)->delete(),
            fn () => DB::table('versiones_catalogo_actividad')->where('id', $version)->delete(),
            fn () => DB::table('procesos')->where('id', $proceso)->delete(),
        ] as $accion) {
            try {
                $accion();
                $this->fail('La base debía rechazar la escritura');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
