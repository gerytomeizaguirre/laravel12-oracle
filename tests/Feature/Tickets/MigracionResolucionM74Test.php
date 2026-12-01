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

class MigracionResolucionM74Test extends TestCase
{
    use ContextoActivos;

    private function ticket(int $procesoId, int $actorId): Ticket
    {
        return Ticket::query()->forceCreate([
            'codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Falla', 'descripcion' => 'Falla detectada en prueba',
            'proceso_id' => $procesoId, 'creado_por_id' => $actorId, 'estado' => 'en_atencion', 'version' => 1,
        ]);
    }

    private function evidencia(Ticket $ticket, int $actorId): int
    {
        $seguimiento = DB::table('seguimientos_ticket')->insertGetId([
            'ticket_id' => $ticket->id, 'user_id' => $actorId, 'token_envio' => (string) Str::uuid(),
            'tipo' => 'actuacion', 'nota' => 'Actuación de prueba', 'created_at' => now(),
        ]);

        return DB::table('evidencias_ticket')->insertGetId([
            'ticket_id' => $ticket->id, 'seguimiento_ticket_id' => $seguimiento, 'user_id' => $actorId,
            'nombre_original' => 'prueba.pdf', 'ruta' => 'tickets/'.Str::uuid().'.pdf', 'mime' => 'application/pdf',
            'tamano' => 10, 'created_at' => now(),
        ]);
    }

    private function fallaInsercion(callable $insertar, string $motivo): void
    {
        try {
            $insertar();
            $this->fail($motivo);
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_restricciones_de_resoluciones_verificaciones_referencias_y_reversion_protegida(): void
    {
        $ruta = 'database/migrations/2027_03_01_000001_resoluciones_verificaciones_ticket_m74.php';
        $this->artisan('migrate')->assertSuccessful();
        $this->assertTrue(Schema::hasColumn('tickets', 'cerrado_at'));
        $actor = User::factory()->create();
        $proceso = $this->proceso(['area_id' => Area::factory()->create()->id]);
        $ticket = $this->ticket($proceso->id, $actor->id);
        $otro = $this->ticket($proceso->id, $actor->id);
        $evidenciaAjena = $this->evidencia($otro, $actor->id);
        $evidenciaPropia = $this->evidencia($ticket, $actor->id);
        $resolucion = fn (int $numero, ?int $ticketId = null) => [
            'ticket_id' => $ticketId ?? $ticket->id, 'numero' => $numero, 'token_envio' => (string) Str::uuid(),
            'propuesta_por_id' => $actor->id, 'solucion' => 'Solución aplicada', 'resultado' => 'Resuelto', 'created_at' => now(),
        ];

        $primera = DB::table('resoluciones_ticket')->insertGetId($resolucion(1));
        $this->fallaInsercion(fn () => DB::table('resoluciones_ticket')->insert($resolucion(1)), 'El número de propuesta es único por ticket.');

        // Referencias: solo evidencias del mismo ticket (clave compuesta), sin duplicados.
        DB::table('evidencias_resolucion_ticket')->insert(['resolucion_ticket_id' => $primera, 'ticket_id' => $ticket->id, 'evidencia_ticket_id' => $evidenciaPropia]);
        $this->fallaInsercion(fn () => DB::table('evidencias_resolucion_ticket')->insert(
            ['resolucion_ticket_id' => $primera, 'ticket_id' => $ticket->id, 'evidencia_ticket_id' => $evidenciaAjena]), 'No se cita una evidencia de otro ticket.');
        $this->fallaInsercion(fn () => DB::table('evidencias_resolucion_ticket')->insert(
            ['resolucion_ticket_id' => $primera, 'ticket_id' => $otro->id, 'evidencia_ticket_id' => $evidenciaAjena]), 'La propuesta pertenece a otro ticket.');

        // Una decisión por propuesta, de su mismo ticket.
        $decision = fn (int $resolucionId, int $ticketId) => ['ticket_id' => $ticketId, 'resolucion_ticket_id' => $resolucionId,
            'verificada_por_id' => $actor->id, 'decision' => 'devuelta', 'motivo' => 'Falta prueba', 'created_at' => now()];
        $this->fallaInsercion(fn () => DB::table('verificaciones_ticket')->insert($decision($primera, $otro->id)), 'La decisión no se asocia a otro ticket.');
        DB::table('verificaciones_ticket')->insert($decision($primera, $ticket->id));
        // B-28: una decisión por ciclo. Repetir el ciclo de la propuesta falla en la base; un ciclo nuevo (tras una
        // rectificación autorizada, que exige la Action) conserva la decisión anterior.
        $this->fallaInsercion(fn () => DB::table('verificaciones_ticket')->insert($decision($primera, $ticket->id)), 'Una propuesta solo admite una decisión por ciclo.');
        DB::table('verificaciones_ticket')->insert(['ciclo' => 2] + $decision($primera, $ticket->id));
        $this->fallaInsercion(fn () => DB::table('verificaciones_ticket')->insert(['ciclo' => 2] + $decision($primera, $ticket->id)), 'El ciclo nuevo tampoco admite dos decisiones.');
        $this->assertSame([1, 2], DB::table('verificaciones_ticket')->where('resolucion_ticket_id', $primera)->orderBy('ciclo')->pluck('ciclo')->map(fn ($c) => (int) $c)->all());
        $this->fallaInsercion(fn () => DB::table('resoluciones_ticket')->where('id', $primera)->delete(), 'La propuesta decidida no se borra.');

        $migracion = require base_path($ruta);
        try {
            $migracion->down();
            $this->fail('La reversión debe proteger resoluciones y decisiones históricas.');
        } catch (\RuntimeException) {
            $this->assertTrue(Schema::hasTable('verificaciones_ticket'));
        }
        DB::table('verificaciones_ticket')->delete();
        DB::table('evidencias_resolucion_ticket')->delete();
        DB::table('resoluciones_ticket')->delete();
        (require base_path('database/migrations/2028_07_01_000002_rectificaciones_verificacion_ticket_b28.php'))->down();
        $this->artisan('migrate:rollback', ['--path' => $ruta])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('resoluciones_ticket'));
        $this->assertFalse(Schema::hasColumn('tickets', 'cerrado_at'));
        $this->assertSame(2, DB::table('evidencias_ticket')->count());
    }
}
