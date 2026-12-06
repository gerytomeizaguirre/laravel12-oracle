<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigracionesM3Test extends TestCase
{
    private const M3 = [
        'database/migrations/2026_11_26_000001_crear_operaciones.php',
        'database/migrations/2026_11_26_000002_crear_operacion_transiciones.php',
        'database/migrations/2026_11_26_000003_crear_operacion_reprogramaciones.php',
    ];

    public function test_las_migraciones_de_operaciones_conservan_datos_y_son_reversibles(): void
    {
        // Solo SQLite en memoria (TestCase lo exige); nunca la base local.
        foreach (glob(database_path('migrations/*.php')) as $archivo) {
            if (strcmp(basename($archivo), '2026_11_26') < 0) {
                $this->artisan('migrate', ['--path' => 'database/migrations/'.basename($archivo)])->assertSuccessful();
            }
        }
        DB::table('users')->insert(['name' => 'Admin inicial', 'email' => 'admin@example.test', 'password' => 'hash', 'rol' => 'administrador', 'activo' => true]);
        DB::table('areas')->insert(['codigo' => 'AREA-MNT', 'nombre' => 'Mantenimiento', 'activo' => true]);

        foreach (self::M3 as $ruta) {
            $this->artisan('migrate', ['--path' => $ruta])->assertSuccessful();
        }
        $this->assertTrue(Schema::hasTable('operaciones'));
        $this->assertTrue(Schema::hasTable('operacion_transiciones'));
        $this->assertTrue(Schema::hasTable('operacion_reprogramaciones'));
        $this->assertSame(['administrador', 1], [DB::table('users')->value('rol'), (int) DB::table('users')->value('activo')]);

        $this->artisan('migrate:rollback', ['--step' => 3])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('operaciones'));
        $this->assertFalse(Schema::hasTable('operacion_transiciones'));
        $this->assertFalse(Schema::hasTable('operacion_reprogramaciones'));
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame(1, DB::table('areas')->count());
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
