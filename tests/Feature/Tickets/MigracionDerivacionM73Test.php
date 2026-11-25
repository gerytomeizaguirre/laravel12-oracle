<?php

namespace Tests\Feature\Tickets;

use App\Models\Area;
use App\Models\Operacion;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

class MigracionDerivacionM73Test extends TestCase
{
    use ContextoActivos;

    public function test_unicidad_clave_foranea_y_reversion_protegida_en_sqlite_temporal(): void
    {
        $ruta = 'database/migrations/2027_02_20_000001_vincular_correctivos_con_tickets_m73.php';
        $this->artisan('migrate')->assertSuccessful();
        $area = Area::factory()->create();
        $actor = User::factory()->create();
        $proceso = $this->proceso(['area_id' => $area->id]);
        $ticket = Ticket::query()->forceCreate([
            'codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Falla', 'descripcion' => 'Falla detectada en prueba',
            'proceso_id' => $proceso->id, 'creado_por_id' => $actor->id,
            'estado' => 'pendiente_clasificacion', 'version' => 1,
        ]);
        $primera = Operacion::factory()->create();
        $segunda = Operacion::factory()->create();
        $datos = fn (int $operacionId, int $ticketId) => [
            'operacion_id' => $operacionId, 'origen' => 'ticket', 'ticket_id' => $ticketId,
            'falla_reportada' => 'Falla reportada', 'fecha_reporte' => now(),
            'reportado_por_id' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
        ];
        try {
            DB::table('ordenes_correctivas')->insert($datos($primera->id, $ticket->id + 1000));
            $this->fail('La clave foránea debe impedir tickets inexistentes.');
        } catch (QueryException) {
            $this->assertSame(0, DB::table('ordenes_correctivas')->count());
        }
        DB::table('ordenes_correctivas')->insert($datos($primera->id, $ticket->id));
        try {
            DB::table('ordenes_correctivas')->insert($datos($segunda->id, $ticket->id));
            $this->fail('La unicidad debe impedir dos correctivos para el mismo ticket.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('ordenes_correctivas')->count());
        }
        $migracion = require base_path($ruta);
        try {
            $migracion->down();
            $this->fail('La reversión debe proteger vínculos históricos.');
        } catch (\RuntimeException) {
            $this->assertTrue(Schema::hasColumn('ordenes_correctivas', 'ticket_id'));
        }
        DB::table('ordenes_correctivas')->delete();
        $this->artisan('migrate:rollback', ['--path' => $ruta])->assertSuccessful();
        $this->assertTrue(Schema::hasTable('ordenes_correctivas'));
    }
}
