<?php

namespace Tests\Feature\Activos;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigracionActivosTest extends TestCase
{
    private const RUTA = 'database/migrations/2026_11_30_000001_crear_tipos_activo_y_activos.php';

    public function test_ampliacion_y_reversion_no_alteran_esquema_ni_filas_anteriores(): void
    {
        foreach (glob(database_path('migrations/*.php')) as $archivo) {
            if (strcmp(basename($archivo), '2026_11_30') < 0) {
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
        $proceso = DB::table('procesos')->insertGetId(['codigo' => 'PR-01', 'nombre' => 'Proceso']);
        DB::table('subareas')->insert(['proceso_id' => $proceso, 'codigo' => 'SUB-01', 'nombre' => 'Subárea']);
        DB::table('proceso_usuario')->insert(['proceso_id' => $proceso, 'user_id' => $responsable]);
        DB::table('eventos_auditoria')->insert(['accion' => 'anterior.conservada', 'campos' => '[]', 'created_at' => now()]);
        $tablas = ['users', 'areas', 'area_supervisor', 'operaciones', 'actividades', 'tareas', 'evidencias', 'recursos',
            'reservas_recursos', 'procesos', 'subareas', 'proceso_usuario', 'eventos_auditoria'];
        $antes = [];
        foreach ($tablas as $tabla) {
            $antes[$tabla] = [Schema::getColumnListing($tabla), DB::table($tabla)->get()->toArray()];
        }

        $this->artisan('migrate', ['--path' => self::RUTA])->assertSuccessful();
        foreach ($tablas as $tabla) {
            $this->assertEquals($antes[$tabla], [Schema::getColumnListing($tabla), DB::table($tabla)->get()->toArray()]);
        }
        foreach (['tipos_activo', 'proceso_tipo_activo', 'activos'] as $tabla) {
            $this->assertDatabaseCount($tabla, 0);
        }
        $this->assertFalse(Schema::hasColumn('operaciones', 'activo_id'));
        $this->assertFalse(Schema::hasColumn('recursos', 'activo_id'));

        // Datos NUEVOS descartables únicamente en :memory:, para probar el orden del down y las FK.
        $tipo = DB::table('tipos_activo')->insertGetId(['codigo' => 'GEN', 'nombre' => 'Generadores']);
        DB::table('proceso_tipo_activo')->insert(['proceso_id' => $proceso, 'tipo_activo_id' => $tipo]);
        DB::table('activos')->insert(['codigo' => 'GEN-01', 'nombre' => 'Generador', 'tipo_activo_id' => $tipo, 'proceso_id' => $proceso]);
        $this->artisan('migrate:rollback', ['--path' => self::RUTA, '--step' => 1])->assertSuccessful();
        foreach (['tipos_activo', 'proceso_tipo_activo', 'activos'] as $tabla) {
            $this->assertFalse(Schema::hasTable($tabla));
        }
        foreach ($tablas as $tabla) {
            $this->assertEquals($antes[$tabla], [Schema::getColumnListing($tabla), DB::table($tabla)->get()->toArray()]);
        }
        $this->artisan('migrate', ['--path' => self::RUTA])->assertSuccessful();
        $this->assertDatabaseCount('activos', 0);
    }

    public function test_base_impone_unicidad_valores_por_defecto_y_restricciones_de_integridad(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $proceso = DB::table('procesos')->insertGetId(['codigo' => 'PR-01', 'nombre' => 'Proceso']);
        $subarea = DB::table('subareas')->insertGetId(['proceso_id' => $proceso, 'codigo' => 'SUB-01', 'nombre' => 'Subárea']);
        $tipo = DB::table('tipos_activo')->insertGetId(['codigo' => 'GEN', 'nombre' => 'Generadores']);
        DB::table('proceso_tipo_activo')->insert(['proceso_id' => $proceso, 'tipo_activo_id' => $tipo]);
        $activo = DB::table('activos')->insertGetId(['codigo' => 'GEN-01', 'nombre' => 'Generador', 'tipo_activo_id' => $tipo,
            'proceso_id' => $proceso, 'subarea_id' => $subarea]);
        $fila = DB::table('activos')->find($activo);
        $this->assertSame(['operativo', 1], [$fila->estado_tecnico, (int) $fila->activo]);
        $this->assertSame(1, (int) DB::table('proceso_tipo_activo')->value('activo'));
        $base = ['nombre' => 'X', 'tipo_activo_id' => $tipo, 'proceso_id' => $proceso];
        foreach ([
            fn () => DB::table('tipos_activo')->insert(['codigo' => 'GEN', 'nombre' => 'Duplicado']),
            fn () => DB::table('proceso_tipo_activo')->insert(['proceso_id' => $proceso, 'tipo_activo_id' => $tipo]),
            fn () => DB::table('proceso_tipo_activo')->insert(['proceso_id' => 99999, 'tipo_activo_id' => $tipo]),
            fn () => DB::table('activos')->insert(['codigo' => 'GEN-01'] + $base),
            fn () => DB::table('activos')->insert(['codigo' => 'GEN-02', 'proceso_id' => 99999] + $base),
            fn () => DB::table('activos')->insert(['codigo' => 'GEN-03', 'tipo_activo_id' => 99999] + $base),
            fn () => DB::table('activos')->insert(['codigo' => 'GEN-04', 'subarea_id' => 99999] + $base),
            fn () => DB::table('activos')->insert(['codigo' => 'GEN-05', 'responsable_id' => 99999] + $base),
            fn () => DB::table('activos')->insert(['codigo' => 'GEN-06', 'nombre' => 'Sin proceso', 'tipo_activo_id' => $tipo]),
            fn () => DB::table('tipos_activo')->where('id', $tipo)->delete(),
            fn () => DB::table('procesos')->where('id', $proceso)->delete(),
            fn () => DB::table('subareas')->where('id', $subarea)->delete(),
            fn () => DB::table('activos')->where('id', $activo)->update(['subarea_id' => 99997]),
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
