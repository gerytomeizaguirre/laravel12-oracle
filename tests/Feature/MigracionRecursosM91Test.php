<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * M9.1: migración aditiva sobre `recursos` (SQLite en memoria; Percona 8.4 no verificado aquí).
 * Conserva los recursos del M5 preliminar, revierte solo si no hay datos M9.1 y la base impone
 * capacidad, modalidad, contexto e inactivación coherentes.
 */
class MigracionRecursosM91Test extends TestCase
{
    private const M91 = 'database/migrations/2027_07_01_000001_ampliar_catalogo_recursos_m91.php';

    private const COLUMNAS = ['proceso_id', 'subarea_id', 'activo_id', 'observaciones', 'version', 'token_envio',
        'inactivado_por_id', 'inactivado_at', 'motivo_inactivacion'];

    private function migrarHastaM85(): void
    {
        foreach (glob(database_path('migrations/*.php')) as $archivo) {
            if (strcmp(basename($archivo), basename(self::M91)) < 0) {
                $this->artisan('migrate', ['--path' => 'database/migrations/'.basename($archivo)])->assertSuccessful();
            }
        }
    }

    /** @return array{area: int, otra_area: int, actor: int, proceso: int, otro_proceso: int, subarea: int, activo: int, activo_otro: int} */
    private function contexto(): array
    {
        $area = DB::table('areas')->insertGetId(['codigo' => 'AREA-MNT', 'nombre' => 'Mantenimiento', 'activo' => true]);
        $otraArea = DB::table('areas')->insertGetId(['codigo' => 'AREA-LOG', 'nombre' => 'Logística', 'activo' => true]);
        $actor = DB::table('users')->insertGetId(['name' => 'A', 'email' => 'a@example.test', 'password' => 'h', 'rol' => 'administrador', 'activo' => true]);
        $proceso = DB::table('procesos')->insertGetId(['codigo' => 'HIDRO', 'nombre' => 'Hidro', 'area_id' => $area, 'activo' => true]);
        $otroProceso = DB::table('procesos')->insertGetId(['codigo' => 'ELEC', 'nombre' => 'Eléctrico', 'area_id' => $area, 'activo' => true]);
        $subarea = DB::table('subareas')->insertGetId(['proceso_id' => $proceso, 'codigo' => 'BOMB', 'nombre' => 'Bombeo', 'activo' => true]);
        $tipo = DB::table('tipos_activo')->insertGetId(['codigo' => 'BOMBA', 'nombre' => 'Bomba', 'activo' => true]);
        $activo = fn (int $procesoId, string $codigo) => DB::table('activos')->insertGetId(['codigo' => $codigo, 'nombre' => 'Equipo', 'proceso_id' => $procesoId,
            'tipo_activo_id' => $tipo, 'estado_tecnico' => 'operativo', 'activo' => true]);

        return ['area' => $area, 'otra_area' => $otraArea, 'actor' => $actor, 'proceso' => $proceso, 'otro_proceso' => $otroProceso,
            'subarea' => $subarea, 'activo' => $activo($proceso, 'ACT-1'), 'activo_otro' => $activo($otroProceso, 'ACT-2')];
    }

    private function recurso(int $area, array $cambios = []): array
    {
        return $cambios + ['codigo' => 'EQ-'.fake()->unique()->numerify('#####'), 'nombre' => 'Recurso', 'categoria' => 'equipos', 'tipo' => 'individual',
            'cantidad_total' => 1, 'estado' => 'disponible', 'area_id' => $area];
    }

    private function assertLanza(callable $insercion): void
    {
        try {
            $insercion();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('La base debía rechazar la fila.');
    }

    public function test_la_migracion_conserva_recursos_previos_revierte_vacia_y_se_reaplica(): void
    {
        $this->migrarHastaM85();
        $c = $this->contexto();
        $previo = DB::table('recursos')->insertGetId($this->recurso($c['area'], ['codigo' => 'EQ-00001', 'nombre' => 'Taladro', 'marca_modelo' => 'Bosch']));
        $porCantidad = DB::table('recursos')->insertGetId($this->recurso($c['area'], ['codigo' => 'IN-00002', 'tipo' => 'cantidad', 'cantidad_total' => 10, 'unidad' => 'cuerpos']));

        $this->artisan('migrate', ['--path' => self::M91])->assertSuccessful();
        $this->assertTrue(Schema::hasColumns('recursos', self::COLUMNAS));
        $fila = DB::table('recursos')->find($previo);
        $this->assertSame(['EQ-00001', 'Taladro', 'Bosch', 1, null, null], [$fila->codigo, $fila->nombre, $fila->marca_modelo, (int) $fila->version, $fila->proceso_id, $fila->inactivado_at]);
        $this->assertSame(10, (int) DB::table('recursos')->where('id', $porCantidad)->value('cantidad_total'));

        // Sin datos M9.1 la reversión es limpia y conserva los recursos previos.
        $this->artisan('migrate:rollback', ['--path' => self::M91])->assertSuccessful();
        foreach (self::COLUMNAS as $columna) {
            $this->assertFalse(Schema::hasColumn('recursos', $columna), $columna);
        }
        $this->assertSame(['EQ-00001', 'IN-00002'], DB::table('recursos')->orderBy('id')->pluck('codigo')->all());

        // Reaplicar: las reglas vuelven a regir (disparadores recreados tras la reconstrucción de la tabla).
        $this->artisan('migrate', ['--path' => self::M91])->assertSuccessful();
        $this->assertLanza(fn () => DB::table('recursos')->insert($this->recurso($c['area'], ['cantidad_total' => 3])));
        DB::table('recursos')->where('id', $previo)->update(['proceso_id' => $c['proceso'], 'version' => 2]);

        // Con datos M9.1 la reversión se niega y no pierde nada.
        try {
            $this->artisan('migrate:rollback', ['--path' => self::M91])->run();
            $this->fail('La reversión debía negarse.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No se revierte M9.1', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumns('recursos', self::COLUMNAS));
        $this->assertSame($c['proceso'], (int) DB::table('recursos')->where('id', $previo)->value('proceso_id'));
    }

    public function test_la_base_impone_capacidad_modalidad_contexto_e_inactivacion_coherentes(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $c = $this->contexto();
        $r = fn (array $cambios = []) => $this->recurso($c['area'], $cambios);

        // Filas válidas: individual con activo del mismo proceso y subárea; por cantidad con unidad; inactivo completo.
        DB::table('recursos')->insert($r(['proceso_id' => $c['proceso'], 'subarea_id' => $c['subarea'], 'activo_id' => $c['activo']]));
        DB::table('recursos')->insert($r(['tipo' => 'cantidad', 'cantidad_total' => 40, 'unidad' => 'unidades']));
        $inactivo = DB::table('recursos')->insertGetId($r(['estado' => 'inactivo', 'inactivado_por_id' => $c['actor'], 'inactivado_at' => now(), 'motivo_inactivacion' => 'Baja']));

        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['cantidad_total' => 2])));                       // individual ≠ 1
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['unidad' => 'kg'])));                            // individual con unidad
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['tipo' => 'cantidad', 'cantidad_total' => 0, 'unidad' => 'u'])));
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['tipo' => 'cantidad', 'cantidad_total' => 5])));  // sin unidad
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['tipo' => 'lote'])));
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['estado' => 'reservado'])));
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['version' => 0])));
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['estado' => 'inactivo'])));                       // sin datos de inactivación
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['motivo_inactivacion' => 'x'])));                 // datos sin estado inactivo
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['subarea_id' => $c['subarea']])));                // subárea sin proceso
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['activo_id' => $c['activo_otro']])));             // activo sin proceso
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['tipo' => 'cantidad', 'cantidad_total' => 2, 'unidad' => 'u',
            'proceso_id' => $c['otro_proceso'], 'activo_id' => $c['activo_otro']])));                                   // activo en recurso por cantidad
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['proceso_id' => $c['proceso'], 'activo_id' => $c['activo_otro']]))); // activo de otro proceso (FK compuesta)
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['proceso_id' => $c['otro_proceso'], 'subarea_id' => $c['subarea']]))); // subárea de otro proceso
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['proceso_id' => $c['proceso'], 'activo_id' => $c['activo']])));       // activo ya representado
        $this->assertLanza(fn () => DB::table('recursos')->insert($r(['proceso_id' => 9999])));
        $this->assertLanza(fn () => DB::table('recursos')->where('id', $inactivo)->update(['motivo_inactivacion' => null]));
        // El usuario que inactivó y el proceso referenciado no se borran.
        $this->assertLanza(fn () => DB::table('users')->where('id', $c['actor'])->delete());
        $this->assertLanza(fn () => DB::table('procesos')->where('id', $c['proceso'])->delete());
        $this->assertSame(3, DB::table('recursos')->count());
    }
}
