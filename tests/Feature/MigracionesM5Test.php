<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigracionesM5Test extends TestCase
{
    private const M5 = [
        'database/migrations/2026_11_28_000001_crear_recursos.php',
        'database/migrations/2026_11_28_000002_crear_reservas_recursos.php',
    ];

    public function test_las_migraciones_de_recursos_conservan_datos_previos_y_son_reversibles(): void
    {
        // Solo SQLite en memoria (TestCase lo exige); nunca la base local.
        foreach (glob(database_path('migrations/*.php')) as $archivo) {
            if (strcmp(basename($archivo), '2026_11_28') < 0) {
                $this->artisan('migrate', ['--path' => 'database/migrations/'.basename($archivo)])->assertSuccessful();
            }
        }
        [, , $opId, $operadorId] = $this->datosPrevios();
        $actId = DB::table('actividades')->insertGetId($this->actividad($opId, $operadorId));

        foreach (self::M5 as $ruta) {
            $this->artisan('migrate', ['--path' => $ruta])->assertSuccessful();
        }
        $this->assertTrue(Schema::hasTable('recursos'));
        $this->assertTrue(Schema::hasTable('reservas_recursos'));
        $this->assertSame(['OP-2026-00001', 'ACT-2026-00001'], [DB::table('operaciones')->value('codigo'), DB::table('actividades')->value('codigo')]);

        $this->artisan('migrate:rollback', ['--step' => count(self::M5)])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('recursos'));
        $this->assertFalse(Schema::hasTable('reservas_recursos'));
        $this->assertSame([3, 1, 1, 1], [DB::table('users')->count(), DB::table('areas')->count(), DB::table('operaciones')->count(), DB::table('actividades')->count()]);
        $this->assertSame($actId, (int) DB::table('actividades')->value('id'));
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} */
    private function datosPrevios(): array
    {
        $supervisorId = DB::table('users')->insertGetId(['name' => 'S', 'email' => 's@example.test', 'password' => 'h', 'rol' => 'supervisor', 'activo' => true]);
        $areaId = DB::table('areas')->insertGetId(['codigo' => 'AREA-MNT', 'nombre' => 'Mantenimiento', 'activo' => true]);
        $operadorId = DB::table('users')->insertGetId(['name' => 'O', 'email' => 'o@example.test', 'password' => 'h', 'rol' => 'operador', 'activo' => true, 'area_id' => $areaId]);
        DB::table('users')->insert(['name' => 'A', 'email' => 'a@example.test', 'password' => 'h', 'rol' => 'administrador', 'activo' => true]);
        $opId = DB::table('operaciones')->insertGetId([
            'codigo' => 'OP-2026-00001', 'nombre' => 'Op', 'objetivo' => 'Objetivo', 'area_id' => $areaId, 'supervisor_id' => $supervisorId,
            'prioridad' => 'media', 'estado' => 'planificada', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31',
        ]);

        return [$areaId, $supervisorId, $opId, $operadorId];
    }

    private function actividad(int $opId, int $operadorId): array
    {
        return ['codigo' => 'ACT-2026-00001', 'operacion_id' => $opId, 'nombre' => 'X', 'descripcion' => 'Descripción', 'responsable_id' => $operadorId,
            'prioridad' => 'media', 'estado' => 'pendiente', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-02'];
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
