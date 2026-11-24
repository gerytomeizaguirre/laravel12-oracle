<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigracionesM4Test extends TestCase
{
    private const M4 = [
        'database/migrations/2026_11_27_000001_crear_actividades.php',
        'database/migrations/2026_11_27_000002_crear_actividad_transiciones.php',
        'database/migrations/2026_11_27_000003_crear_tareas.php',
        'database/migrations/2026_11_27_000004_crear_actividad_notas.php',
        'database/migrations/2026_11_27_000005_crear_evidencias.php',
        'database/migrations/2026_11_27_000006_crear_actividad_reprogramaciones.php',
    ];

    private const TABLAS = ['actividades', 'actividad_transiciones', 'tareas', 'actividad_notas', 'evidencias', 'actividad_reprogramaciones'];

    public function test_las_migraciones_de_actividades_conservan_datos_y_son_reversibles(): void
    {
        // Solo SQLite en memoria (TestCase lo exige); nunca la base local.
        foreach (glob(database_path('migrations/*.php')) as $archivo) {
            if (strcmp(basename($archivo), '2026_11_27') < 0) {
                $this->artisan('migrate', ['--path' => 'database/migrations/'.basename($archivo)])->assertSuccessful();
            }
        }
        [$areaId, $supervisorId, $opId] = $this->datosM3();

        foreach (self::M4 as $ruta) {
            $this->artisan('migrate', ['--path' => $ruta])->assertSuccessful();
        }
        foreach (self::TABLAS as $tabla) {
            $this->assertTrue(Schema::hasTable($tabla), $tabla);
        }
        $this->assertSame(['OP-2026-00001', 'planificada'], [DB::table('operaciones')->value('codigo'), DB::table('operaciones')->value('estado')]);
        $this->assertSame(1, DB::table('operacion_transiciones')->count());

        $this->artisan('migrate:rollback', ['--step' => count(self::M4)])->assertSuccessful();
        foreach (self::TABLAS as $tabla) {
            $this->assertFalse(Schema::hasTable($tabla), $tabla);
        }
        $this->assertSame([3, 1, 1, 1], [DB::table('users')->count(), DB::table('areas')->count(), DB::table('operaciones')->count(), DB::table('operacion_transiciones')->count()]);
        $this->assertSame($opId, (int) DB::table('operaciones')->value('id'));
    }

    public function test_la_base_impone_codigo_unico_claves_foraneas_y_conserva_la_historia(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        [, , $opId, $operadorId] = $this->datosM3();
        $fila = fn (array $cambios = []) => $cambios + [
            'codigo' => 'ACT-2026-00001', 'operacion_id' => $opId, 'nombre' => 'X', 'descripcion' => 'Descripción', 'responsable_id' => $operadorId,
            'prioridad' => 'media', 'estado' => 'pendiente', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-02',
        ];
        $actId = DB::table('actividades')->insertGetId($fila());

        $this->assertLanza(fn () => DB::table('actividades')->insert($fila()));
        $this->assertLanza(fn () => DB::table('actividades')->insert($fila(['codigo' => 'ACT-2', 'operacion_id' => 999])));
        $this->assertLanza(fn () => DB::table('actividades')->insert($fila(['codigo' => 'ACT-3', 'responsable_id' => 999])));
        $this->assertLanza(fn () => DB::table('tareas')->insert(['actividad_id' => 999, 'titulo' => 'T', 'orden' => 1, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-01']));
        $this->assertLanza(fn () => DB::table('actividad_transiciones')->insert(['actividad_id' => 999, 'estado_nuevo' => 'pendiente']));
        $this->assertLanza(fn () => DB::table('actividad_notas')->insert(['actividad_id' => 999, 'contenido' => 'x']));
        $this->assertLanza(fn () => DB::table('evidencias')->insert(['actividad_id' => 999, 'nombre_original' => 'a.pdf', 'ruta' => 'r', 'mime' => 'application/pdf', 'tamano' => 1]));
        DB::table('evidencias')->insert(['actividad_id' => $actId, 'nombre_original' => 'a.pdf', 'ruta' => 'evidencias/x.pdf', 'mime' => 'application/pdf', 'tamano' => 1]);
        $this->assertLanza(fn () => DB::table('evidencias')->insert(['actividad_id' => $actId, 'nombre_original' => 'b.pdf', 'ruta' => 'evidencias/x.pdf', 'mime' => 'application/pdf', 'tamano' => 1]));
        $reprogramacion = ['estado' => 'pendiente', 'fecha_inicio_anterior' => '2026-12-01', 'fecha_limite_anterior' => '2026-12-02',
            'fecha_inicio_nueva' => '2026-12-01', 'fecha_limite_nueva' => '2026-12-03'];
        $this->assertLanza(fn () => DB::table('actividad_reprogramaciones')->insert(['actividad_id' => 999] + $reprogramacion));
        DB::table('actividad_reprogramaciones')->insert(['actividad_id' => $actId, 'user_id' => $operadorId] + $reprogramacion);

        // No se borran operaciones, actividades ni responsables con historia.
        DB::table('tareas')->insert(['actividad_id' => $actId, 'titulo' => 'T', 'orden' => 1, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-01']);
        $this->assertLanza(fn () => DB::table('actividades')->where('id', $actId)->delete());
        $this->assertLanza(fn () => DB::table('operaciones')->where('id', $opId)->delete());
        $this->assertLanza(fn () => DB::table('users')->where('id', $operadorId)->delete());
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} */
    private function datosM3(): array
    {
        $supervisorId = DB::table('users')->insertGetId(['name' => 'S', 'email' => 's@example.test', 'password' => 'h', 'rol' => 'supervisor', 'activo' => true]);
        $areaId = DB::table('areas')->insertGetId(['codigo' => 'AREA-MNT', 'nombre' => 'Mantenimiento', 'activo' => true]);
        $operadorId = DB::table('users')->insertGetId(['name' => 'O', 'email' => 'o@example.test', 'password' => 'h', 'rol' => 'operador', 'activo' => true, 'area_id' => $areaId]);
        DB::table('users')->insert(['name' => 'A', 'email' => 'a@example.test', 'password' => 'h', 'rol' => 'administrador', 'activo' => true]);
        $opId = DB::table('operaciones')->insertGetId([
            'codigo' => 'OP-2026-00001', 'nombre' => 'Op', 'objetivo' => 'Objetivo', 'area_id' => $areaId, 'supervisor_id' => $supervisorId,
            'prioridad' => 'media', 'estado' => 'planificada', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31',
        ]);
        DB::table('operacion_transiciones')->insert(['operacion_id' => $opId, 'estado_nuevo' => 'borrador']);

        return [$areaId, $supervisorId, $opId, $operadorId];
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
