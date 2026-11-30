<?php

namespace Tests\Feature;

use App\Models\Area;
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

    public function test_migracion_m62_unicidad_de_ocurrencias_y_reversion_protegida(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $proceso = $this->proceso();
        $plantilla = $this->plantilla('A');
        $responsable = User::factory()->rol('operador')->create();
        $planId = DB::table('planes_mantenimiento')->insertGetId(['codigo' => 'PM-1', 'nombre' => 'Plan', 'proceso_id' => $proceso->id,
            'catalogo_actividad_id' => $plantilla->id, 'version_catalogo_actividad_id' => $plantilla->versionActual()->value('id'),
            'responsable_id' => $responsable->id, 'periodicidad' => 'tiempo', 'tiempo_intervalo' => 1, 'tiempo_unidad' => 'meses', 'fecha_inicio' => '2027-01-10']);
        $ordenes = fn () => DB::table('operaciones')->insertGetId(['nombre' => 'Orden', 'objetivo' => 'Objetivo', 'area_id' => Area::factory()->create()->id,
            'supervisor_id' => User::factory()->rol('supervisor')->create()->id, 'prioridad' => 'media', 'fecha_inicio' => '2027-01-10', 'fecha_limite' => '2027-01-12', 'estado' => 'borrador']);
        $orden = $ordenes();
        $ocurrencia = fn (array $cambios = []) => $cambios + ['plan_mantenimiento_id' => $planId, 'fecha_programada' => '2027-01-10', 'clave_hito' => 'tiempo:2027-01-10',
            'estado' => 'generada', 'origen' => 'programador', 'operacion_id' => $orden];

        DB::table('ocurrencias_mantenimiento')->insert($ocurrencia());
        // Misma fecha del mismo plan, o la misma orden en otra ocurrencia: rechazadas por la base.
        $this->assertLanza(fn () => DB::table('ocurrencias_mantenimiento')->insert($ocurrencia(['operacion_id' => $ordenes()])));
        $this->assertLanza(fn () => DB::table('ocurrencias_mantenimiento')->insert($ocurrencia(['fecha_programada' => '2027-02-10'])));
        $this->assertLanza(fn () => DB::table('ocurrencias_mantenimiento')->insert($ocurrencia(['fecha_programada' => '2027-03-10', 'operacion_id' => 999999])));
        // Ni la orden ni el plan se borran con ocurrencias.
        $this->assertLanza(fn () => DB::table('operaciones')->where('id', $orden)->delete());
        $this->assertLanza(fn () => DB::table('planes_mantenimiento')->where('id', $planId)->delete());

        $migracion = require base_path('database/migrations/2027_01_06_000001_programar_mantenimiento_preventivo.php');
        try {
            $migracion->down();
            $this->fail('La reversión debía negarse con ocurrencias registradas.');
        } catch (\RuntimeException) {
            $this->assertTrue(Schema::hasTable('ocurrencias_mantenimiento'));
        }
        DB::table('ocurrencias_mantenimiento')->delete();
        DB::table('planes_mantenimiento')->update(['plazo_dias' => 3]);
        try {
            $migracion->down();
            $this->fail('La reversión debía negarse con configuración de generación registrada.');
        } catch (\RuntimeException) {
            $this->assertTrue(Schema::hasColumn('planes_mantenimiento', 'plazo_dias'));
        }
        DB::table('planes_mantenimiento')->update(['plazo_dias' => null]);
        $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2027_01_06_000001_programar_mantenimiento_preventivo.php'])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('ocurrencias_mantenimiento'));
        $this->assertFalse(Schema::hasColumn('planes_mantenimiento', 'supervisor_id'));
        $this->assertSame(1, DB::table('planes_mantenimiento')->count());
    }

    public function test_migracion_m63_una_intervencion_por_orden_revisiones_unicas_y_reversion_protegida(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $operador = User::factory()->rol('operador')->create();
        $nuevaOrden = fn () => DB::table('operaciones')->insertGetId(['nombre' => 'Orden', 'objetivo' => 'Objetivo', 'area_id' => Area::factory()->create()->id,
            'supervisor_id' => User::factory()->rol('supervisor')->create()->id, 'prioridad' => 'media', 'fecha_inicio' => '2027-01-10',
            'fecha_limite' => '2027-01-12', 'estado' => 'en_ejecucion']);
        $orden = $nuevaOrden();
        $contenido = ['tipo' => 'correctiva', 'resultado' => 'resuelta', 'inicio_real' => '2027-01-10 14:00:00', 'fin_real' => '2027-01-10 15:00:00',
            'ejecutor_id' => $operador->id, 'diagnostico' => 'Diagnóstico', 'trabajo_realizado' => 'Trabajo'];
        $intervencion = DB::table('intervenciones_mantenimiento')->insertGetId($contenido + ['operacion_id' => $orden,
            'registrada_por_id' => $operador->id, 'actualizada_por_id' => $operador->id]);
        DB::table('revisiones_intervencion')->insert($contenido + ['intervencion_mantenimiento_id' => $intervencion, 'numero' => 1, 'autor_id' => $operador->id]);

        // Segunda intervención de la misma orden, revisión repetida, orden inexistente o borrados con historial: rechazados.
        $this->assertLanza(fn () => DB::table('intervenciones_mantenimiento')->insert($contenido + ['operacion_id' => $orden,
            'registrada_por_id' => $operador->id, 'actualizada_por_id' => $operador->id]));
        $this->assertLanza(fn () => DB::table('revisiones_intervencion')->insert($contenido + ['intervencion_mantenimiento_id' => $intervencion, 'numero' => 1, 'autor_id' => $operador->id]));
        $this->assertLanza(fn () => DB::table('intervenciones_mantenimiento')->insert($contenido + ['operacion_id' => 999999,
            'registrada_por_id' => $operador->id, 'actualizada_por_id' => $operador->id]));
        $this->assertLanza(fn () => DB::table('operaciones')->where('id', $orden)->delete());
        $this->assertLanza(fn () => DB::table('intervenciones_mantenimiento')->where('id', $intervencion)->delete());
        $this->assertLanza(fn () => DB::table('users')->where('id', $operador->id)->delete());

        $migracion = require base_path('database/migrations/2027_01_13_000001_crear_intervenciones_mantenimiento.php');
        try {
            $migracion->down();
            $this->fail('La reversión debía negarse con intervenciones registradas.');
        } catch (\RuntimeException) {
            $this->assertTrue(Schema::hasTable('revisiones_intervencion'));
        }
        DB::table('revisiones_intervencion')->delete();
        DB::table('intervenciones_mantenimiento')->delete();
        $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2027_01_13_000001_crear_intervenciones_mantenimiento.php'])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('intervenciones_mantenimiento'));
        $this->assertFalse(Schema::hasTable('revisiones_intervencion'));
        $this->assertTrue(Schema::hasTable('ocurrencias_mantenimiento'));
    }

    public function test_migracion_m64_un_correctivo_por_orden_falla_detectada_y_reversion_protegida(): void
    {
        $ruta = 'database/migrations/2027_01_20_000001_crear_ordenes_correctivas.php';
        $this->artisan('migrate')->assertSuccessful();
        $this->assertTrue(Schema::hasColumn('intervenciones_mantenimiento', 'falla_detectada'));
        $this->assertTrue(Schema::hasColumn('revisiones_intervencion', 'falla_detectada'));
        $autor = User::factory()->rol('supervisor')->create();
        $orden = DB::table('operaciones')->insertGetId(['nombre' => 'Orden', 'objetivo' => 'Objetivo', 'area_id' => Area::factory()->create()->id,
            'supervisor_id' => $autor->id, 'prioridad' => 'alta', 'fecha_inicio' => '2027-01-20', 'fecha_limite' => '2027-01-21', 'estado' => 'borrador']);
        $correctivo = fn (array $cambios = []) => $cambios + ['operacion_id' => $orden, 'origen' => 'manual', 'falla_reportada' => 'No arranca',
            'fecha_reporte' => '2027-01-20 14:00:00', 'reportado_por_id' => $autor->id];

        DB::table('ordenes_correctivas')->insert($correctivo());
        $this->assertNull(DB::table('ordenes_correctivas')->value('ticket_id'));
        // Segundo correctivo de la misma orden, orden o autor inexistentes y borrados con historial: rechazados.
        $this->assertLanza(fn () => DB::table('ordenes_correctivas')->insert($correctivo()));
        $this->assertLanza(fn () => DB::table('ordenes_correctivas')->insert($correctivo(['operacion_id' => 999999])));
        $this->assertLanza(fn () => DB::table('ordenes_correctivas')->insert($correctivo(['reportado_por_id' => 999999])));
        $this->assertLanza(fn () => DB::table('operaciones')->where('id', $orden)->delete());
        $this->assertLanza(fn () => DB::table('users')->where('id', $autor->id)->delete());

        $migracion = require base_path($ruta);
        try {
            $migracion->down();
            $this->fail('La reversión debía negarse con correctivos registrados.');
        } catch (\RuntimeException) {
            $this->assertTrue(Schema::hasTable('ordenes_correctivas'));
        }
        DB::table('ordenes_correctivas')->delete();
        $operador = User::factory()->rol('operador')->create();
        DB::table('operaciones')->where('id', $orden)->update(['estado' => 'en_ejecucion']);
        $intervencion = DB::table('intervenciones_mantenimiento')->insertGetId(['operacion_id' => $orden, 'tipo' => 'correctiva', 'resultado' => 'resuelta',
            'inicio_real' => '2027-01-20 15:00:00', 'fin_real' => '2027-01-20 16:00:00', 'ejecutor_id' => $operador->id, 'diagnostico' => 'Diagnóstico',
            'trabajo_realizado' => 'Trabajo', 'falla_detectada' => 'Relé quemado', 'registrada_por_id' => $operador->id, 'actualizada_por_id' => $operador->id]);
        try {
            $migracion->down();
            $this->fail('La reversión debía negarse con fallas detectadas registradas.');
        } catch (\RuntimeException) {
            $this->assertTrue(Schema::hasColumn('intervenciones_mantenimiento', 'falla_detectada'));
        }
        DB::table('intervenciones_mantenimiento')->where('id', $intervencion)->update(['falla_detectada' => null]);
        $this->artisan('migrate:rollback', ['--path' => $ruta])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('ordenes_correctivas'));
        $this->assertFalse(Schema::hasColumn('intervenciones_mantenimiento', 'falla_detectada'));
        // La reversión conserva la intervención y la orden existentes.
        $this->assertSame([1, 1], [DB::table('intervenciones_mantenimiento')->count(), DB::table('operaciones')->count()]);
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
