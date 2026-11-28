<?php

namespace Tests\Feature\Recursos;

use App\Actions\Recursos\CrearReserva;
use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\Reserva;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * E2.3A: el token de la reserva ya no se consulta con FOR UPDATE cuando no existe (bloqueo de hueco que interbloqueaba
 * reservas independientes en InnoDB). La capacidad sigue decidiéndose con el recurso bloqueado y lecturas bloqueantes
 * de las reservas vigentes; la unicidad del token la garantiza el índice UNIQUE.
 *
 * Límite: SQLite usa una sola conexión; la colisión se simula entre la lectura del token y la inserción (DB::listen).
 */
class TokensSinBloqueoHuecoReservasE23Test extends TestCase
{
    use ContextoActivos, ContextoRecursos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararRecursos();
    }

    private function crear(string $token, ?int $recursoId = null): array
    {
        $utc = fn (string $local) => CarbonImmutable::parse($local, Operacion::ZONA)->utc();
        try {
            $r = app(CrearReserva::class)->ejecutar($this->laura, $recursoId ?? $this->taladro->id, [
                'operacion_id' => $this->operacion->id, 'actividad_id' => null, 'cantidad' => 1,
                'inicio' => $utc('2026-12-02 08:00'), 'fin' => $utc('2026-12-02 12:00'), 'token_envio' => $token,
            ]);
        } catch (ValidationException $e) {
            return ['errores' => array_keys($e->errors())];
        }

        return ['id' => $r->id, 'nueva' => $r->wasRecentlyCreated];
    }

    private function auditadas(): int
    {
        return DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_creada')->count();
    }

    public function test_reenvio_identico_devuelve_la_misma_reserva_y_otro_recurso_con_el_token_se_rechaza(): void
    {
        $token = (string) Str::uuid();
        $primera = $this->crear($token);
        $segunda = $this->crear($token);
        $this->assertTrue($primera['nueva']);
        $this->assertSame([$primera['id'], false], [$segunda['id'], $segunda['nueva']]);

        $this->assertSame(['errores' => ['token_envio']], $this->crear($token, $this->andamios->id));
        $this->assertSame([1, 1], [Reserva::query()->count(), $this->auditadas()]);
    }

    public function test_colision_unica_del_token_entre_lectura_e_insercion_se_rechaza_sin_escrituras_parciales(): void
    {
        $token = (string) Str::uuid();
        $otra = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnEjecucion)->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        // Otro proceso inserta una reserva con el mismo token (otro recurso y otra orden) tras la lectura sin bloqueo.
        $hecho = false;
        DB::listen(function (QueryExecuted $consulta) use (&$hecho, $token, $otra) {
            if (! $hecho && str_contains($consulta->sql, 'from "reservas_recursos" where "token_envio"')) {
                $hecho = true;
                DB::table('reservas_recursos')->insert(['recurso_id' => $this->andamios->id, 'operacion_id' => $otra->id, 'cantidad' => 1,
                    'inicio' => '2026-12-03 14:00:00', 'fin' => '2026-12-03 18:00:00', 'estado' => 'reservada', 'token_envio' => $token,
                    'huella_envio' => str_repeat('0', 64), 'creado_por_id' => $this->laura->id, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->assertSame(['errores' => ['token_envio']], $this->crear($token));

        $this->assertTrue($hecho, 'La simulación no se intercaló.');
        // La transacción de la acción se revirtió entera: ni reserva, ni código, ni auditoría ficticia.
        $this->assertSame([0, 0], [Reserva::query()->count(), $this->auditadas()]);
    }

    public function test_la_capacidad_sigue_revalidandose_con_lectura_bloqueante_de_las_vigentes(): void
    {
        // Otra reserva del mismo recurso aparece entre la lectura del token y la comprobación de capacidad: se ve y se rechaza.
        $hecho = false;
        DB::listen(function (QueryExecuted $consulta) use (&$hecho) {
            if (! $hecho && str_contains($consulta->sql, 'from "reservas_recursos" where "token_envio"')) {
                $hecho = true;
                $this->reserva($this->taladro, '2026-12-02 09:00', '2026-12-02 10:00');
            }
        });

        $this->assertSame(['errores' => ['cantidad']], $this->crear((string) Str::uuid()));
        $this->assertTrue($hecho, 'La simulación no se intercaló.');
        $this->assertSame(0, $this->auditadas());
    }
}
