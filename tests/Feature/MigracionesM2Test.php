<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigracionesM2Test extends TestCase
{
    private const M2 = [
        'database/migrations/2026_11_25_000001_crear_areas.php',
        'database/migrations/2026_11_25_000002_vincular_usuarios_con_areas.php',
        'database/migrations/2026_11_25_000003_ampliar_auditoria_con_entidad.php',
    ];

    private function migrarHastaM1(): void
    {
        // Solo las migraciones anteriores a M2, en orden; las posteriores (M3…) no intervienen.
        foreach (glob(database_path('migrations/*.php')) as $archivo) {
            if (strcmp(basename($archivo), '2026_11_25') < 0) {
                $this->artisan('migrate', ['--path' => 'database/migrations/'.basename($archivo)])->assertSuccessful();
            }
        }
    }

    private function migrarM2(): void
    {
        foreach (self::M2 as $ruta) {
            $this->artisan('migrate', ['--path' => $ruta])->assertSuccessful();
        }
    }

    public function test_las_migraciones_de_areas_conservan_cuentas_existentes_y_son_reversibles(): void
    {
        // Solo SQLite en memoria (TestCase lo exige); nunca la base local.
        $this->migrarHastaM1();
        DB::table('users')->insert([
            ['name' => 'Admin inicial', 'email' => 'admin@example.test', 'password' => 'hash', 'rol' => 'administrador', 'activo' => true],
            ['name' => 'Operador previo', 'email' => 'op@example.test', 'password' => 'hash', 'rol' => 'operador', 'activo' => true],
        ]);
        DB::table('eventos_auditoria')->insert(['accion' => 'acceso.iniciado', 'campos' => '[]', 'created_at' => now()]);

        $this->migrarM2();

        $this->assertTrue(Schema::hasTable('areas'));
        $this->assertTrue(Schema::hasTable('area_supervisor'));
        $this->assertTrue(Schema::hasColumn('users', 'area_id'));
        $this->assertTrue(Schema::hasColumns('eventos_auditoria', ['entidad_tipo', 'entidad_id']));
        $admin = DB::table('users')->where('email', 'admin@example.test')->first();
        $this->assertSame(['administrador', 1, null], [$admin->rol, (int) $admin->activo, $admin->area_id]);
        $this->assertSame(2, DB::table('users')->whereNull('area_id')->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->whereNull('entidad_tipo')->count());

        $this->artisan('migrate:rollback', ['--step' => 3])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('areas'));
        $this->assertFalse(Schema::hasTable('area_supervisor'));
        $this->assertFalse(Schema::hasColumn('users', 'area_id'));
        $this->assertFalse(Schema::hasColumn('eventos_auditoria', 'entidad_tipo'));
        $this->assertSame(2, DB::table('users')->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->count());
    }

    public function test_la_base_impone_codigo_unico_y_claves_foraneas(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        DB::table('areas')->insert(['codigo' => 'AREA-MNT', 'nombre' => 'Mantenimiento', 'activo' => true]);

        $this->assertLanza(fn () => DB::table('areas')->insert(['codigo' => 'AREA-MNT', 'nombre' => 'Otra', 'activo' => true]));
        $this->assertLanza(fn () => DB::table('users')->insert([
            'name' => 'X', 'email' => 'x@example.test', 'password' => 'h', 'rol' => 'operador', 'activo' => true, 'area_id' => 999,
        ]));
        $this->assertLanza(fn () => DB::table('area_supervisor')->insert(['area_id' => 999, 'user_id' => 999]));
    }

    private function assertLanza(callable $operacion): void
    {
        try {
            $operacion();
            $this->fail('La base debía rechazar la operación.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
