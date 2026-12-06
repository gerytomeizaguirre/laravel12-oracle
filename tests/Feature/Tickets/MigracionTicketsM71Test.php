<?php

namespace Tests\Feature\Tickets;

use App\Models\Area;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

class MigracionTicketsM71Test extends TestCase
{
    use ContextoActivos;

    public function test_migracion_aditiva_unicidad_relaciones_y_reversion_protegida(): void
    {
        $ruta = 'database/migrations/2027_02_01_000001_crear_tickets_m71.php';
        // Se migra la historia hasta M7.1 incluida (TestCase fuerza SQLite :memory:): las migraciones posteriores retiran
        // tablas del ciclo anterior de tickets y no se revierten.
        foreach (glob(database_path('migrations/*.php')) as $archivo) {
            if (strcmp(basename($archivo), '2027_02_01_000002') < 0) {
                $this->artisan('migrate', ['--path' => 'database/migrations/'.basename($archivo)])->assertSuccessful();
            }
        }
        $this->assertTrue(Schema::hasTable('tickets'));
        $this->assertTrue(Schema::hasTable('asignaciones_ticket'));
        $usuario = User::factory()->create();
        $proceso = $this->proceso(['area_id' => Area::factory()->create()->id]);
        $otro = $this->proceso(['area_id' => Area::factory()->create()->id]);
        $subareaAjena = $this->subarea($otro);
        $datos = ['codigo' => 'TCK-PRUEBA', 'token_envio' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'tipo' => 'falla', 'titulo' => 'Falla', 'descripcion' => 'Descripción', 'proceso_id' => $proceso->id,
            'creado_por_id' => $usuario->id, 'estado' => 'pendiente_clasificacion'];
        $id = DB::table('tickets')->insertGetId($datos);
        $this->assertSame(1, DB::table('tickets')->count());
        foreach ([
            $datos + ['codigo' => 'OTRO'],
            array_replace($datos, ['token_envio' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb']),
            array_replace($datos, ['codigo' => 'TCK-OTRO', 'token_envio' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'subarea_id' => $subareaAjena->id]),
        ] as $invalido) {
            try {
                DB::table('tickets')->insert($invalido);
                $this->fail('Se esperaba restricción de la base.');
            } catch (QueryException) {
                $this->assertSame(1, DB::table('tickets')->count());
            }
        }
        $migracion = require base_path($ruta);
        try {
            $migracion->down();
            $this->fail('La reversión debía proteger los tickets.');
        } catch (\RuntimeException) {
            $this->assertTrue(Schema::hasTable('tickets'));
        }
        DB::table('tickets')->where('id', $id)->delete();
        $this->artisan('migrate:rollback', ['--path' => $ruta])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('tickets'));
        $this->assertTrue(Schema::hasTable('operaciones'));
    }
}
