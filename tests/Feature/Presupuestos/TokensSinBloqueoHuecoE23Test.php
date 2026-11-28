<?php

namespace Tests\Feature\Presupuestos;

use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\PartidaPresupuesto;
use App\Models\Presupuesto;
use App\Models\VersionPresupuesto;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * E2.3A: el token de envío y la unicidad «un presupuesto por orden» ya no se consultan con FOR UPDATE sobre filas
 * inexistentes (bloqueo de hueco que interbloqueaba órdenes independientes en InnoDB). Las reglas no cambian: la
 * operación bloqueada serializa los reenvíos de la misma orden y los índices UNIQUE deciden cualquier otra carrera.
 *
 * Límite: SQLite usa una sola conexión; la colisión se simula insertando la fila competidora entre la lectura y la
 * inserción (DB::listen). La concurrencia real se certifica en Percona 8.4 (E2.3A).
 */
class TokensSinBloqueoHuecoE23Test extends TestCase
{
    use ContextoPresupuestos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
    }

    private function otraOrden(): Operacion
    {
        return Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)
            ->create(['proceso_id' => $this->procesoOrden->id, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
    }

    private function crearEn(Operacion $orden, string $token)
    {
        return $this->actingAs($this->laura)->from(route('operaciones.presupuesto.show', $orden))
            ->post(route('operaciones.presupuesto.store', $orden), ['moneda_id' => $this->moneda->id, 'token_envio' => $token]);
    }

    private function eventos(string $accion): int
    {
        return DB::table('eventos_auditoria')->where('accion', $accion)->count();
    }

    public function test_token_reutilizado_en_otra_orden_se_rechaza_por_el_token_sin_crear_nada(): void
    {
        $token = (string) Str::uuid();
        $this->crear(null, ['token_envio' => $token])->assertSessionHasNoErrors();
        $otra = $this->otraOrden();

        $this->crearEn($otra, $token)->assertSessionHasErrors('token_envio');

        $this->assertSame(0, Presupuesto::query()->where('operacion_id', $otra->id)->count());
        $this->assertSame([1, 1, 1], [Presupuesto::query()->count(), VersionPresupuesto::query()->count(), $this->eventos('presupuesto.creado')]);
    }

    public function test_reenvio_identico_devuelve_el_mismo_presupuesto_sin_duplicar_auditoria(): void
    {
        $token = (string) Str::uuid();
        $this->crear(null, ['token_envio' => $token])->assertSessionHasNoErrors();
        $this->crear(null, ['token_envio' => $token])->assertSessionHasNoErrors();

        $this->assertSame([1, 1, 1], [Presupuesto::query()->count(), VersionPresupuesto::query()->count(), $this->eventos('presupuesto.creado')]);
        $this->assertSame($token, $this->presupuesto()->token_envio);
    }

    public function test_colision_unica_de_la_orden_entre_lectura_e_insercion_se_rechaza_sin_escrituras_parciales(): void
    {
        // Otro proceso crea el presupuesto de la misma orden justo después de la comprobación sin bloqueo.
        $hecho = false;
        DB::listen(function (QueryExecuted $consulta) use (&$hecho) {
            if (! $hecho && str_contains($consulta->sql, 'from "presupuestos" where "operacion_id"')) {
                $hecho = true;
                DB::table('presupuestos')->insert(['operacion_id' => $this->operacion->id, 'moneda_id' => $this->moneda->id, 'token_envio' => (string) Str::uuid(),
                    'huella_envio' => str_repeat('0', 64), 'creado_por_id' => $this->sofia->id, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->crear()->assertSessionHasErrors('presupuesto');

        $this->assertTrue($hecho, 'La simulación no se intercaló.');
        // La transacción de la acción se revirtió entera (incluida la fila simulada en la misma conexión): nada a medias.
        $this->assertSame([0, 0, 0], [Presupuesto::query()->count(), VersionPresupuesto::query()->count(), $this->eventos('presupuesto.creado')]);
    }

    public function test_colision_unica_del_token_entre_lectura_e_insercion_se_rechaza_por_el_token(): void
    {
        $token = (string) Str::uuid();
        $otra = $this->otraOrden();
        // Otro proceso usa el mismo token en otra orden justo después de la lectura del token.
        $hecho = false;
        DB::listen(function (QueryExecuted $consulta) use (&$hecho, $token, $otra) {
            if (! $hecho && str_contains($consulta->sql, 'from "presupuestos" where "token_envio"')) {
                $hecho = true;
                DB::table('presupuestos')->insert(['operacion_id' => $otra->id, 'moneda_id' => $this->moneda->id, 'token_envio' => $token,
                    'huella_envio' => str_repeat('0', 64), 'creado_por_id' => $this->sofia->id, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->crear(null, ['token_envio' => $token])->assertSessionHasErrors();

        $this->assertTrue($hecho, 'La simulación no se intercaló.');
        $this->assertSame([0, 0, 0], [Presupuesto::query()->count(), VersionPresupuesto::query()->count(), $this->eventos('presupuesto.creado')]);
    }

    public function test_token_de_partida_reutilizado_en_otra_version_se_rechaza_y_reenvio_identico_no_duplica(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $otra = $this->otraOrden();
        $this->crearEn($otra, (string) Str::uuid())->assertSessionHasNoErrors();
        $otraVersion = Presupuesto::query()->where('operacion_id', $otra->id)->sole()->versiones()->sole();

        $token = (string) Str::uuid();
        $this->partida(['token_envio' => $token])->assertSessionHasNoErrors();
        $this->partida(['token_envio' => $token])->assertSessionHasNoErrors();
        $this->assertSame([1, 1], [PartidaPresupuesto::query()->count(), $this->eventos('presupuesto.partida_agregada')]);

        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.partidas.store', [$otra, $otraVersion->id]), [
            'categoria_presupuestaria_id' => $this->materiales->id, 'concepto' => 'Cable THHN', 'cantidad' => '1', 'precio_unitario' => '100', 'token_envio' => $token,
        ])->assertSessionHasErrors('token_envio');

        $this->assertSame(0, PartidaPresupuesto::query()->where('version_presupuesto_id', $otraVersion->id)->count());
        $this->assertSame('0.00', (string) $otraVersion->fresh()->total_estimado);
        $this->assertSame([1, 1], [PartidaPresupuesto::query()->count(), $this->eventos('presupuesto.partida_agregada')]);
    }

    public function test_colision_unica_del_token_de_partida_se_rechaza_sin_recalcular_el_total(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $version = $this->vigente();
        $token = (string) Str::uuid();
        $hecho = false;
        DB::listen(function (QueryExecuted $consulta) use (&$hecho, $token, $version) {
            if (! $hecho && str_contains($consulta->sql, 'from "partidas_presupuesto" where "token_envio"')) {
                $hecho = true;
                DB::table('partidas_presupuesto')->insert(['version_presupuesto_id' => $version->id, 'categoria_presupuestaria_id' => $this->materiales->id,
                    'concepto' => 'Otra', 'cantidad' => '1.000', 'precio_unitario' => '1.0000', 'importe' => '1.00', 'orden' => 99, 'token_envio' => $token,
                    'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->partida(['token_envio' => $token])->assertSessionHasErrors('token_envio');

        $this->assertTrue($hecho, 'La simulación no se intercaló.');
        $this->assertSame([0, 0], [PartidaPresupuesto::query()->count(), $this->eventos('presupuesto.partida_agregada')]);
        $this->assertSame('0.00', (string) $version->fresh()->total_estimado);
    }
}
