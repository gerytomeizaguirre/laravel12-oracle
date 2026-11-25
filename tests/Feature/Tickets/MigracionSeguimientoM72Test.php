<?php

namespace Tests\Feature\Tickets;

use App\Models\Area;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

class MigracionSeguimientoM72Test extends TestCase
{
    use ContextoActivos;

    public function test_relaciones_unicidad_y_reversion_protegida_en_sqlite_aislada(): void
    {
        $ruta = 'database/migrations/2027_02_10_000001_crear_seguimientos_ticket_m72.php';
        $this->artisan('migrate')->assertSuccessful();
        $this->assertTrue(Schema::hasTable('seguimientos_ticket'));
        $this->assertTrue(Schema::hasTable('evidencias_ticket'));
        $actor = User::factory()->create();
        $proceso = $this->proceso(['area_id' => Area::factory()->create()->id]);
        $crearTicket = fn () => Ticket::query()->forceCreate([
            'codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Prueba', 'descripcion' => 'Prueba de migración',
            'proceso_id' => $proceso->id, 'creado_por_id' => $actor->id,
            'estado' => 'pendiente_clasificacion', 'version' => 1,
        ]);
        $ticket = $crearTicket();
        $otro = $crearTicket();
        $datos = ['ticket_id' => $ticket->id, 'token_envio' => (string) Str::uuid(),
            'user_id' => $actor->id, 'tipo' => 'actuacion', 'nota' => 'Prueba', 'created_at' => now()];
        $seguimiento = DB::table('seguimientos_ticket')->insertGetId($datos);
        try {
            DB::table('seguimientos_ticket')->insert($datos);
            $this->fail('El token duplicado debía rechazarse.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('seguimientos_ticket')->count());
        }
        $evidencia = ['ticket_id' => $ticket->id, 'seguimiento_ticket_id' => $seguimiento,
            'user_id' => $actor->id, 'nombre_original' => 'prueba.pdf', 'ruta' => 'temporal/prueba.pdf',
            'mime' => 'application/pdf', 'tamano' => 10, 'created_at' => now()];
        try {
            DB::table('evidencias_ticket')->insert(array_replace($evidencia, ['ticket_id' => $otro->id]));
            $this->fail('Una evidencia no puede asociarse a un seguimiento de otro ticket.');
        } catch (QueryException) {
            $this->assertSame(0, DB::table('evidencias_ticket')->count());
        }
        DB::table('evidencias_ticket')->insert($evidencia);
        $migracion = require base_path($ruta);
        try {
            $migracion->down();
            $this->fail('La reversión debía conservar el seguimiento.');
        } catch (\RuntimeException) {
            $this->assertTrue(Schema::hasTable('seguimientos_ticket'));
        }
        DB::table('evidencias_ticket')->delete();
        DB::table('seguimientos_ticket')->delete();
        $this->artisan('migrate:rollback', ['--path' => $ruta])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('evidencias_ticket'));
        $this->assertFalse(Schema::hasTable('seguimientos_ticket'));
        $this->assertTrue(Schema::hasTable('tickets'));
    }
}
