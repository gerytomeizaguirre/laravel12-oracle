<?php

namespace Tests\Feature\Presupuestos;

use App\Models\CompromisoPresupuestario;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/** M10.2 §21: restricciones SQL, inmutabilidad del historial y migración aditiva con reversión conservadora. */
class IntegridadCompromisosM102Test extends TestCase
{
    use ContextoCompromisos, RefreshDatabase;

    private const MIGRACION = '2027_08_15_000001_crear_compromisos_m102.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        $this->autorizado('10000');
    }

    private function rechaza(callable $sentencia): void
    {
        try {
            $sentencia();
            $this->fail('La base debió rechazar la sentencia.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    private function fila(array $cambios = []): array
    {
        return $cambios + ['operacion_id' => $this->operacion->id, 'presupuesto_id' => $this->presupuesto()->id, 'concepto' => 'Directo', 'moneda_id' => $this->moneda->id,
            'importe_original' => '100.00', 'importe_vigente' => '100.00', 'estado' => 'propuesto', 'responsable_id' => $this->laura->id,
            'token_envio' => (string) Str::uuid(), 'huella_envio' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now()];
    }

    public function test_restricciones_de_importes_estados_y_claves(): void
    {
        foreach ([
            ['importe_original' => '0'], ['importe_original' => '-1', 'importe_vigente' => '-1'], ['estado' => 'gastado'], ['estado' => 'pagado'],
            ['estado' => 'activo', 'importe_vigente' => '0'], ['estado' => 'cancelado'], ['importe_vigente' => '50.00'],
            ['operacion_id' => 999999], ['moneda_id' => 999999], ['partida_presupuesto_id' => 999999], ['contrato_id' => 999999],
        ] as $cambios) {
            $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->insert($this->fila($cambios)));
        }
        $token = (string) Str::uuid();
        DB::table('compromisos_presupuestarios')->insert($this->fila(['token_envio' => $token]));
        $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->insert($this->fila(['token_envio' => $token])));
        $this->assertSame(1, CompromisoPresupuestario::query()->count());
    }

    public function test_historial_inmutable_sin_borrados_ni_transiciones_ilegales(): void
    {
        $c = $this->compromisoActivo('3000');
        $tabla = DB::table('compromisos_presupuestarios')->where('id', $c->id);
        $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->where('id', $c->id)->update(['importe_original' => '9000']));
        $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->where('id', $c->id)->update(['operacion_id' => $this->operacion->id + 1]));
        $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->where('id', $c->id)->update(['estado' => 'propuesto']));
        $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->where('id', $c->id)->delete());
        $movimiento = DB::table('movimientos_compromiso')->where('compromiso_presupuestario_id', $c->id)->orderBy('id')->first();
        $this->rechaza(fn () => DB::table('movimientos_compromiso')->where('id', $movimiento->id)->update(['importe' => '1']));
        $this->rechaza(fn () => DB::table('movimientos_compromiso')->where('id', $movimiento->id)->delete());
        $this->rechaza(fn () => DB::table('movimientos_compromiso')->insert(['compromiso_presupuestario_id' => $c->id, 'tipo' => 'pago', 'importe' => '1',
            'importe_resultante' => '1', 'actor_id' => $this->laura->id, 'created_at' => now()]));

        $this->cerrarCompromiso($c)->assertSessionHasNoErrors();
        $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->where('id', $c->id)->update(['estado' => 'activo', 'importe_vigente' => '3000']));
        $this->assertSame('cancelado', $tabla->value('estado'));
        $this->assertSame(3, DB::table('movimientos_compromiso')->where('compromiso_presupuestario_id', $c->id)->count());
    }

    public function test_migracion_aditiva_revierte_vacia_y_rechaza_con_historial(): void
    {
        $migracion = require database_path('migrations/'.self::MIGRACION);
        $this->compromisoPropuesto('100');
        try {
            $migracion->down();
            $this->fail('La reversión debió rechazarse.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('compromisos económicos registrados', $error->getMessage());
        }
        $this->assertTrue(Schema::hasTable('movimientos_compromiso'));
        $this->assertSame(1, CompromisoPresupuestario::query()->count());
    }

    public function test_migracion_sube_y_baja_sin_datos_conservando_tablas_anteriores(): void
    {
        $migracion = require database_path('migrations/'.self::MIGRACION);
        $versiones = DB::table('versiones_presupuesto')->count();
        $migracion->down();
        $this->assertFalse(Schema::hasTable('compromisos_presupuestarios'));
        $this->assertFalse(Schema::hasTable('movimientos_compromiso'));
        $this->assertSame($versiones, DB::table('versiones_presupuesto')->count());
        $this->assertTrue(Schema::hasTable('contratos'));

        $migracion->up();
        $this->assertTrue(Schema::hasColumns('compromisos_presupuestarios', ['codigo', 'importe_original', 'importe_vigente', 'contrato_id', 'version_autorizada_id', 'token_envio']));
        $this->compromisoActivo('250.50');
        $this->assertMontos('250.50', '9749.50');
    }
}
