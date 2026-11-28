<?php

namespace Tests\Feature\Recursos;

use App\Actions\Recursos\CrearReserva;
use App\Enums\EstadoActividad;
use App\Models\Operacion;
use App\Models\Reserva;
use Carbon\CarbonImmutable;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Concurrencia\SimulaErroresMysql;
use Tests\TestCase;

/** SQLite temporal sin transacción envolvente: permite ejercitar el reintento de la transacción superior. */
class ReintentosCrearReservaE231Test extends TestCase
{
    use ContextoActivos, ContextoRecursos, SimulaErroresMysql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->prepararRecursos();
        $this->configurarConexionMysqlSimulada();
    }

    private function crear(?string $token = null): Reserva
    {
        return app(CrearReserva::class)->ejecutar($this->laura, $this->taladro->id,
            $this->datos(['token_envio' => $token ?? (string) Str::uuid()]));
    }

    private function datos(array $cambios): array
    {
        $datos = $this->datosReserva($cambios);
        $datos['inicio'] = CarbonImmutable::parse($datos['inicio'], Operacion::ZONA)->utc();
        $datos['fin'] = CarbonImmutable::parse($datos['fin'], Operacion::ZONA)->utc();

        return $datos;
    }

    /** E2.3B.2: interbloqueo MySQL estructurado (1213 / 40001); un texto «Deadlock» sin código ya no se reintenta. */
    private function inyectarInterbloqueo(int $veces, string $tabla): callable
    {
        $intentos = 0;
        $error = $this->interbloqueo();
        DB::listen(function (QueryExecuted $consulta) use (&$intentos, $veces, $tabla, $error): void {
            if ($intentos < $veces && str_starts_with(strtolower(ltrim($consulta->sql)), 'insert')
                && str_contains($consulta->sql, $tabla)) {
                $intentos++;
                throw $error;
            }
        });

        return static function () use (&$intentos): int {
            return $intentos;
        };
    }

    public function test_reintenta_una_transaccion_revertida_sin_duplicar_reserva_ni_auditoria(): void
    {
        $intentos = $this->inyectarInterbloqueo(1, 'eventos_auditoria');

        $reserva = $this->crear();

        $this->assertSame(1, $intentos());
        $this->assertNotNull($reserva->codigo);
        $this->assertSame(1, Reserva::query()->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_creada')->count());
    }

    public function test_notificacion_se_entrega_una_vez_despues_del_commit_recuperado(): void
    {
        $actividad = $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $intentos = $this->inyectarInterbloqueo(1, 'eventos_auditoria');

        app(CrearReserva::class)->ejecutar($this->laura, $this->taladro->id,
            $this->datos(['actividad_id' => $actividad->id, 'token_envio' => (string) Str::uuid()]));

        $this->assertSame(1, $intentos());
        $this->assertSame(1, Reserva::query()->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_creada')->count());
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $this->pedro->id)->count());
    }

    public function test_agota_tres_intentos_y_no_deja_escrituras_parciales(): void
    {
        $intentos = $this->inyectarInterbloqueo(3, 'eventos_auditoria');

        try {
            $this->crear();
            $this->fail('Debía propagarse el tercer error de concurrencia.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Deadlock found', $e->getMessage());
        }

        $this->assertSame(3, $intentos());
        $this->assertSame(0, Reserva::query()->count());
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_creada')->count());
    }

    public function test_una_validacion_funcional_no_se_reintenta(): void
    {
        $intentos = $this->inyectarInterbloqueo(3, 'eventos_auditoria');
        $this->expectException(ValidationException::class);

        try {
            app(CrearReserva::class)->ejecutar($this->laura, $this->taladro->id,
                $this->datos(['cantidad' => 2, 'token_envio' => (string) Str::uuid()]));
        } finally {
            $this->assertSame(0, $intentos());
            $this->assertSame(0, Reserva::query()->count());
        }
    }

    public function test_no_reintenta_automaticamente_un_deadlock_dentro_de_otra_transaccion(): void
    {
        $intentos = $this->inyectarInterbloqueo(3, 'eventos_auditoria');

        try {
            DB::transaction(fn () => $this->crear());
            $this->fail('El deadlock anidado debía propagarse al propietario de la transacción.');
        } catch (DeadlockException $e) {
            $this->assertStringContainsString('Deadlock found', $e->getMessage());
        }

        $this->assertSame(1, $intentos());
        $this->assertSame(0, Reserva::query()->count());
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_creada')->count());
    }
}
