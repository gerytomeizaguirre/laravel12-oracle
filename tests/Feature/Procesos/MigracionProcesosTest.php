<?php

namespace Tests\Feature\Procesos;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigracionProcesosTest extends TestCase
{
    private const RUTA = 'database/migrations/2026_11_29_000001_crear_procesos_y_subareas.php';

    public function test_ampliacion_y_reversion_no_alteran_esquema_ni_filas_anteriores(): void
    {
        foreach (glob(database_path('migrations/*.php')) as $archivo) {
            if (strcmp(basename($archivo), '2026_11_29') < 0) {
                $this->artisan('migrate', ['--path' => 'database/migrations/'.basename($archivo)])->assertSuccessful();
            }
        }
        // Filas previas insertadas directamente: los modelos de órdenes, actividades y recursos ya no existen. Las tablas
        // de esos módulos siguen en esta etapa de la historia y se comparan igual (esquema y filas).
        $responsable = DB::table('users')->insertGetId(['name' => 'Supervisora', 'email' => 'sup@ejemplo.test', 'password' => 'x',
            'rol' => 'supervisor', 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
        $area = DB::table('areas')->insertGetId(['codigo' => 'AREA-01', 'nombre' => 'Área previa', 'activo' => true,
            'responsable_id' => $responsable, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('area_supervisor')->insert(['area_id' => $area, 'user_id' => $responsable]);
        DB::table('eventos_auditoria')->insert(['accion' => 'anterior.conservada', 'campos' => '[]', 'created_at' => now()]);
        $tablas = ['users', 'areas', 'area_supervisor', 'operaciones', 'actividades', 'tareas', 'evidencias', 'recursos', 'reservas_recursos', 'eventos_auditoria'];
        $antes = [];
        foreach ($tablas as $tabla) {
            $antes[$tabla] = [Schema::getColumnListing($tabla), DB::table($tabla)->get()->toArray()];
        }
        $this->artisan('migrate', ['--path' => self::RUTA])->assertSuccessful();
        foreach ($tablas as $tabla) {
            $this->assertEquals($antes[$tabla], [Schema::getColumnListing($tabla), DB::table($tabla)->get()->toArray()]);
        }
        $this->assertFalse(Schema::hasColumn('operaciones', 'proceso_id'));
        $this->assertDatabaseCount('procesos', 0);
        $this->assertDatabaseCount('subareas', 0);
        $this->assertDatabaseCount('proceso_usuario', 0);
        // Datos NUEVOS descartables únicamente en :memory:, para probar orden del down y FK.
        $p = DB::table('procesos')->insertGetId(['codigo' => 'PR-01', 'nombre' => 'Proceso', 'area_id' => $area]);
        DB::table('subareas')->insert(['proceso_id' => $p, 'codigo' => 'SUB-01', 'nombre' => 'Subárea']);
        DB::table('proceso_usuario')->insert(['proceso_id' => $p, 'user_id' => $responsable]);
        $this->artisan('migrate:rollback', ['--path' => self::RUTA, '--step' => 1])->assertSuccessful();
        foreach (['procesos', 'subareas', 'proceso_usuario'] as $tabla) {
            $this->assertFalse(Schema::hasTable($tabla));
        }
        foreach ($tablas as $tabla) {
            $this->assertEquals($antes[$tabla], [Schema::getColumnListing($tabla), DB::table($tabla)->get()->toArray()]);
        }
        $this->artisan('migrate', ['--path' => self::RUTA])->assertSuccessful();
        $this->assertDatabaseCount('procesos', 0);
    }

    public function test_base_impone_unicidad_y_restricciones_de_integridad(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $id = DB::table('procesos')->insertGetId(['codigo' => 'PR-01', 'nombre' => 'Proceso']);
        $usuario = User::factory()->create();
        DB::table('subareas')->insert(['proceso_id' => $id, 'codigo' => 'SUB-01', 'nombre' => 'Subárea']);
        DB::table('proceso_usuario')->insert(['proceso_id' => $id, 'user_id' => $usuario->id]);
        foreach ([
            fn () => DB::table('procesos')->insert(['codigo' => 'PR-01', 'nombre' => 'Duplicado']),
            fn () => DB::table('subareas')->insert(['proceso_id' => $id, 'codigo' => 'SUB-01', 'nombre' => 'Duplicado']),
            fn () => DB::table('subareas')->insert(['proceso_id' => 99999, 'codigo' => 'SUB-02', 'nombre' => 'Huérfano']),
            fn () => DB::table('proceso_usuario')->insert(['proceso_id' => $id, 'user_id' => $usuario->id]),
            fn () => DB::table('proceso_usuario')->insert(['proceso_id' => $id, 'user_id' => 99999]),
            fn () => DB::table('procesos')->insert(['codigo' => 'PR-02', 'nombre' => 'Huérfano', 'area_id' => 99999]),
            fn () => DB::table('procesos')->where('id', $id)->delete(),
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
