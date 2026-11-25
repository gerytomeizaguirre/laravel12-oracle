<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\TestCase;

/** M6.1: la migración de planes es aditiva, impone coherencia de alcance y versión en la base y no se revierte con datos. */
class MigracionesM6Test extends TestCase
{
    use ContextoCatalogo;

    private const RUTA = 'database/migrations/2026_12_30_000001_crear_planes_mantenimiento.php';

    public function test_migracion_aditiva_reversible_sin_datos_y_claves_compuestas(): void
    {
        // Solo SQLite en memoria (TestCase lo exige); nunca la base local.
        $this->artisan('migrate')->assertSuccessful();
        $this->assertTrue(Schema::hasTable('planes_mantenimiento'));

        $elec = $this->proceso();
        $hidro = $this->proceso();
        $salaHidro = $this->subarea($hidro);
        $tipo = $this->tipo([$elec, $hidro]);
        $bomba = $this->activo($hidro, $tipo);
        $a = $this->plantilla('A');
        $b = $this->plantilla('B');
        $responsable = User::factory()->rol('operador')->create();
        $plan = fn (array $cambios = []) => $cambios + ['codigo' => 'PM-1', 'nombre' => 'Plan', 'proceso_id' => $elec->id,
            'catalogo_actividad_id' => $a->id, 'version_catalogo_actividad_id' => $a->versionActual()->value('id'),
            'responsable_id' => $responsable->id, 'periodicidad' => 'tiempo', 'tiempo_intervalo' => 1, 'tiempo_unidad' => 'meses',
            'fecha_inicio' => '2027-01-10'];

        $id = DB::table('planes_mantenimiento')->insertGetId($plan());
        $this->assertSame(0, (int) DB::table('planes_mantenimiento')->where('id', $id)->value('activo'));
        $this->assertLanza(fn () => DB::table('planes_mantenimiento')->insert($plan()));
        // Subárea o activo de otro proceso, y versión de otra plantilla: rechazados por la base.
        $this->assertLanza(fn () => DB::table('planes_mantenimiento')->insert($plan(['codigo' => 'PM-2', 'subarea_id' => $salaHidro->id])));
        $this->assertLanza(fn () => DB::table('planes_mantenimiento')->insert($plan(['codigo' => 'PM-3', 'activo_id' => $bomba->id])));
        $this->assertLanza(fn () => DB::table('planes_mantenimiento')->insert($plan(['codigo' => 'PM-4', 'version_catalogo_actividad_id' => $b->versionActual()->value('id')])));
        // No se borra una plantilla o un responsable con planes.
        $this->assertLanza(fn () => DB::table('catalogo_actividades')->where('id', $a->id)->delete());
        $this->assertLanza(fn () => DB::table('users')->where('id', $responsable->id)->delete());

        // Con planes registrados, la reversión se niega; sin planes, revierte solo su tabla.
        $migracion = require base_path(self::RUTA);
        try {
            $migracion->down();
            $this->fail('La reversión debía negarse con planes registrados.');
        } catch (\RuntimeException) {
            $this->assertTrue(Schema::hasTable('planes_mantenimiento'));
        }
        DB::table('planes_mantenimiento')->delete();
        $this->artisan('migrate:rollback', ['--path' => self::RUTA])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('planes_mantenimiento'));
        $this->assertTrue(Schema::hasTable('catalogo_actividades'));
        $this->assertSame(2, DB::table('catalogo_actividades')->count());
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
