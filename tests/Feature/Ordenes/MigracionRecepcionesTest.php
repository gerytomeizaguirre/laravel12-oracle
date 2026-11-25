<?php

namespace Tests\Feature\Ordenes;

use App\Models\Operacion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigracionRecepcionesTest extends TestCase
{
    public function test_amplia_sin_cambiar_ordenes_y_revierte_solo_sin_historial(): void
    {
        foreach (glob(database_path('migrations/*.php')) as $archivo) {
            if (basename($archivo) < '2026_12_23') {
                $this->artisan('migrate', ['--path' => 'database/migrations/'.basename($archivo)])->assertSuccessful();
            }
        }
        $orden = Operacion::factory()->create();
        $antes = DB::table('operaciones')->get()->toJson();
        $migracion = require database_path('migrations/2026_12_23_000001_crear_recepciones_de_ordenes.php');
        $migracion->up();
        $this->assertSame($antes, DB::table('operaciones')->get()->toJson());
        $migracion->down();
        $this->assertFalse(Schema::hasTable('recepciones_orden'));
        $migracion->up();
        $orden->recepciones()->forceCreate(['numero' => 1, 'estado' => 'pendiente', 'huella' => str_repeat('a', 64),
            'resumen' => [], 'solicitada_por_id' => User::factory()->create()->id]);
        try {
            $migracion->down();
            $this->fail('No debe borrarse el historial.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('contiene historial', $e->getMessage());
        }
        $this->assertDatabaseCount('recepciones_orden', 1);
        $this->assertSame($antes, DB::table('operaciones')->get()->toJson());
    }
}
