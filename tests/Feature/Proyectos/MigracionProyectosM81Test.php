<?php

namespace Tests\Feature\Proyectos;

use App\Models\Operacion;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/** M8.1: migración aditiva sobre SQLite :memory:; la reversión se niega si hay proyectos registrados. */
class MigracionProyectosM81Test extends TestCase
{
    use RefreshDatabase;

    private function migracion(): object
    {
        return require database_path('migrations/2027_04_01_000001_crear_proyectos_m81.php');
    }

    public function test_crea_tablas_con_claves_unicas_e_indices(): void
    {
        $this->assertTrue(Schema::hasColumns('proyectos', ['codigo', 'token_envio', 'operacion_id', 'alcance', 'modalidad', 'coordinador_id', 'creado_por_id', 'version']));
        $this->assertTrue(Schema::hasColumns('versiones_proyecto', ['proyecto_id', 'version', 'nombre', 'objetivo', 'alcance', 'modalidad', 'motivo', 'registrada_por_id']));
        $indices = collect(Schema::getIndexes('proyectos'));
        $this->assertTrue($indices->contains(fn ($i) => $i['unique'] && $i['columns'] === ['operacion_id']));
        $this->assertTrue($indices->contains(fn ($i) => $i['unique'] && $i['columns'] === ['codigo']));
        $this->assertTrue($indices->contains(fn ($i) => $i['unique'] && $i['columns'] === ['token_envio']));
        $this->assertTrue(collect(Schema::getIndexes('versiones_proyecto'))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['proyecto_id', 'version']));
        $foraneas = collect(Schema::getForeignKeys('proyectos'))->pluck('foreign_table', 'columns.0');
        $this->assertSame('operaciones', $foraneas['operacion_id']);
        $this->assertSame('users', $foraneas['coordinador_id']);
    }

    public function test_conserva_datos_existentes_y_revierte_solo_sin_proyectos(): void
    {
        $operacion = Operacion::factory()->create();
        $migracion = $this->migracion();

        // Sin proyectos: se revierte y se vuelve a aplicar sin tocar las órdenes existentes.
        $migracion->down();
        $this->assertFalse(Schema::hasTable('proyectos'));
        $this->assertTrue(Operacion::query()->whereKey($operacion->id)->exists());
        $migracion->up();
        $this->assertTrue(Schema::hasTable('proyectos'));

        $usuario = User::factory()->create();
        DB::table('proyectos')->insert(['token_envio' => (string) Str::uuid(), 'operacion_id' => $operacion->id, 'alcance' => 'Alcance', 'modalidad' => 'interna',
            'creado_por_id' => $usuario->id, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);

        try {
            $migracion->down();
            $this->fail('La reversión debía negarse con proyectos registrados.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No se revierte M8.1', $e->getMessage());
        }
        $this->assertSame(1, DB::table('proyectos')->count());
    }

    public function test_no_permite_borrar_una_orden_con_proyecto(): void
    {
        $operacion = Operacion::factory()->create();
        DB::table('proyectos')->insert(['token_envio' => (string) Str::uuid(), 'operacion_id' => $operacion->id, 'alcance' => 'Alcance', 'modalidad' => 'interna',
            'creado_por_id' => User::factory()->create()->id, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->expectException(QueryException::class);
        DB::table('operaciones')->where('id', $operacion->id)->delete();
    }
}
