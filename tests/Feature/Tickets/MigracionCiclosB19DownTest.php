<?php

namespace Tests\Feature\Tickets;

use App\Models\Area;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

class MigracionCiclosB19DownTest extends TestCase
{
    use ContextoActivos;

    private function preparar(): Ticket
    {
        $this->artisan('migrate')->assertSuccessful();
        $usuario = User::factory()->create();
        $area = Area::factory()->create();
        $proceso = $this->proceso(['area_id' => $area->id]);
        $ticket = Ticket::query()->forceCreate([
            'codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Historial ordinario', 'descripcion' => 'Conservación en reversión',
            'proceso_id' => $proceso->id, 'creado_por_id' => $usuario->id,
            'estado' => 'cerrado', 'version' => 3, 'cerrado_at' => now(),
        ]);
        $resolucion = $ticket->resoluciones()->forceCreate([
            'numero' => 1, 'token_envio' => (string) Str::uuid(), 'propuesta_por_id' => $usuario->id,
            'solucion' => 'Solución histórica', 'resultado' => 'Resultado histórico',
        ]);
        $ticket->verificaciones()->forceCreate([
            'resolucion_ticket_id' => $resolucion->id, 'verificada_por_id' => $usuario->id,
            'decision' => 'conforme',
        ]);
        $ticket->seguimientos()->forceCreate([
            'token_envio' => (string) Str::uuid(), 'user_id' => $usuario->id,
            'tipo' => 'verificacion', 'nota' => 'Seguimiento histórico',
        ]);

        return $ticket;
    }

    private function migracion(string $sufijo): object
    {
        return require database_path('migrations/2028_07_01_00000'.$sufijo);
    }

    public function test_down_sin_datos_b19_conserva_ticket_y_referencias_ordinarias(): void
    {
        $ticket = $this->preparar();
        $this->migracion('2_rectificaciones_verificacion_ticket_b28.php')->down();
        $this->migracion('1_reapertura_solicitante_cierre_sin_intervencion_b19_b20.php')->down();

        $this->assertTrue(Ticket::query()->whereKey($ticket->id)->exists());
        $this->assertSame(1, $ticket->resoluciones()->count());
        $this->assertSame(1, $ticket->verificaciones()->count());
        $this->assertSame(1, $ticket->seguimientos()->count());
        $this->assertFalse(Schema::hasTable('reaperturas_ticket'));
        $this->assertFalse(Schema::hasColumn('tickets', 'ticket_anterior_id'));
        $this->assertFalse(Schema::hasColumn('resoluciones_ticket', 'sin_intervencion'));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_down_en_transaccion_externa_se_rechaza_antes_de_modificar_esquema(): void
    {
        $ticket = $this->preparar();
        $this->migracion('2_rectificaciones_verificacion_ticket_b28.php')->down();
        DB::beginTransaction();
        try {
            $this->migracion('1_reapertura_solicitante_cierre_sin_intervencion_b19_b20.php')->down();
            $this->fail('La reversión no debe intentar desactivar claves foráneas dentro de otra transacción.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('transacción', $error->getMessage());
        } finally {
            DB::rollBack();
        }
        $this->assertTrue(Schema::hasTable('reaperturas_ticket'));
        $this->assertTrue(Schema::hasColumn('tickets', 'ticket_anterior_id'));
        $this->assertTrue(Ticket::query()->whereKey($ticket->id)->exists());
    }

    public function test_migrador_revierte_las_dos_migraciones_sin_perder_historial_ordinario(): void
    {
        $ticket = $this->preparar();

        // La migración de períodos B-25 y futuras migraciones se revierten antes de B-28/B-19.
        $pasos = DB::table('migrations')->where('migration', '>=', '2028_07_01_000001_reapertura_solicitante_cierre_sin_intervencion_b19_b20')->count();
        $this->artisan('migrate:rollback', ['--step' => $pasos])->assertSuccessful();

        $this->assertTrue(Ticket::query()->whereKey($ticket->id)->exists());
        $this->assertSame(1, $ticket->resoluciones()->count());
        $this->assertSame(1, $ticket->verificaciones()->count());
        $this->assertFalse(Schema::hasTable('reaperturas_ticket'));
        $this->assertFalse(Schema::hasColumn('tickets', 'ticket_anterior_id'));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }
}
