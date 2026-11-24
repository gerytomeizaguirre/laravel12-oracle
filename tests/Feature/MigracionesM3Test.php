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

    public function test_la_base_impone_codigo_unico_y_claves_foraneas(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $userId = DB::table('users')->insertGetId(['name' => 'S', 'email' => 's@example.test', 'password' => 'h', 'rol' => 'supervisor', 'activo' => true]);
        $areaId = DB::table('areas')->insertGetId(['codigo' => 'AREA-MNT', 'nombre' => 'Mantenimiento', 'activo' => true]);
        $fila = fn (array $cambios = []) => $cambios + [
            'codigo' => 'OP-2026-00001', 'nombre' => 'X', 'objetivo' => 'Objetivo', 'area_id' => $areaId, 'supervisor_id' => $userId,
            'prioridad' => 'media', 'estado' => 'borrador', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-02',
        ];
        $opId = DB::table('operaciones')->insertGetId($fila());

        $this->assertLanza(fn () => DB::table('operaciones')->insert($fila()));
        $this->assertLanza(fn () => DB::table('operaciones')->insert($fila(['codigo' => 'OP-2', 'area_id' => 999])));
        $this->assertLanza(fn () => DB::table('operaciones')->insert($fila(['codigo' => 'OP-3', 'supervisor_id' => 999])));
        $this->assertLanza(fn () => DB::table('operacion_transiciones')->insert(['operacion_id' => 999, 'estado_nuevo' => 'borrador']));
        $this->assertLanza(fn () => DB::table('operacion_reprogramaciones')->insert([
            'operacion_id' => 999, 'estado' => 'en_ejecucion', 'fecha_inicio_anterior' => '2026-12-01', 'fecha_limite_anterior' => '2026-12-02',
            'fecha_inicio_nueva' => '2026-12-01', 'fecha_limite_nueva' => '2026-12-05',
        ]));
        // No se borran áreas ni operaciones con historia.
        $this->assertLanza(fn () => DB::table('areas')->where('id', $areaId)->delete());
        DB::table('operacion_transiciones')->insert(['operacion_id' => $opId, 'estado_nuevo' => 'borrador']);
        $this->assertLanza(fn () => DB::table('operaciones')->where('id', $opId)->delete());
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
