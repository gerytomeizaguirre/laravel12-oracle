<?php

namespace Tests\Feature\Concurrencia;

use App\Support\Concurrencia\ErrorConcurrencia;
use App\Support\Concurrencia\FalloAislamientoSesion;
use App\Support\Concurrencia\TransaccionAcotada;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class RestauracionSesionE23B21Test extends TestCase
{
    use SimulaErroresMysql;

    /** @return array<string, array{bool, bool, bool}> */
    public static function escenarios(): array
    {
        return [
            'operación correcta y restauración correcta' => [false, false, false],
            'operación fallida y restauración correcta' => [true, false, false],
            'operación fallida y purga correcta' => [true, true, false],
            'operación correcta y purga correcta' => [false, true, false],
            'operación fallida y purga fallida' => [true, true, true],
            'operación correcta y purga fallida' => [false, true, true],
        ];
    }

    #[DataProvider('escenarios')]
    public function test_restauracion_y_aislamiento_conservan_el_error_original(bool $operacionFalla, bool $restauracionFalla, bool $purgaFalla): void
    {
        $this->configurarConexionMysqlSimulada();
        $db = new ConexionSesionSimulada;
        $db->fallarRestauracion = $restauracionFalla;
        $original = $this->esperaAgotada();
        $db->errorOperacion = $operacionFalla ? $original : null;
        DB::shouldReceive('connection')->once()->with(null)->andReturn($db);
        if ($restauracionFalla) {
            DB::shouldReceive('purge')->once()->with('mysql_lab')->andReturnUsing(function () use ($db, $purgaFalla): void {
                if ($purgaFalla) {
                    throw new RuntimeException('error de purga con datos sensibles');
                }
                $db->disconnect();
            });
            Log::shouldReceive('warning')->once()->withArgs(fn ($mensaje, $contexto) => ! str_contains(json_encode([$mensaje, $contexto]), self::DATO_ENLAZADO)
                && ! str_contains(json_encode([$mensaje, $contexto]), 'datos sensibles'));
            if ($purgaFalla) {
                Log::shouldReceive('error')->once()->withArgs(fn ($mensaje, $contexto) => ! str_contains(json_encode([$mensaje, $contexto]), self::DATO_ENLAZADO)
                    && ! str_contains(json_encode([$mensaje, $contexto]), 'datos sensibles'));
            }
        }

        $capturado = null;
        try {
            $this->assertSame('confirmado', TransaccionAcotada::ejecutar(fn () => 'confirmado', 3, 5));
        } catch (Throwable $e) {
            $capturado = $e;
        }

        if ($purgaFalla) {
            $this->assertInstanceOf(FalloAislamientoSesion::class, $capturado);
            $this->assertSame($operacionFalla ? $original : 'error de purga con datos sensibles',
                $operacionFalla ? $capturado->getPrevious() : $capturado->getPrevious()?->getMessage());
            $this->assertNull($db->getRawPdo(), 'El PDO inseguro no debe permanecer reutilizable.');
            $this->assertNull($db->getReadPdo());
            $this->assertNull(ErrorConcurrencia::clasificar($capturado), 'Una purga fallida no puede producir un 503 controlado.');
            $this->assertTrue($capturado->report(), 'Laravel no debe registrar la causa SQL encadenada.');
            foreach ([Request::create('/prueba'), Request::create('/prueba', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json'])] as $peticion) {
                $respuesta = $capturado->render($peticion);
                $this->assertSame(500, $respuesta->getStatusCode());
                $this->assertStringNotContainsString(self::DATO_ENLAZADO, $respuesta->getContent());
                $this->assertStringNotContainsString('datos sensibles', $respuesta->getContent());
                $this->assertStringNotContainsString('conflicto_concurrencia', $respuesta->getContent());
            }
        } elseif ($operacionFalla) {
            $this->assertSame($original, $capturado);
            $this->assertSame(ErrorConcurrencia::ESPERA_AGOTADA, ErrorConcurrencia::clasificar($capturado));
        } else {
            $this->assertNull($capturado);
        }
        if ($restauracionFalla && ! $purgaFalla) {
            $this->assertNull($db->getRawPdo(), 'La purga satisfactoria desconecta el PDO.');
        }
        $this->assertSame(2, $db->sentencias);
    }
}

final class ConexionSesionSimulada extends Connection
{
    public bool $fallarRestauracion = false;

    public ?Throwable $errorOperacion = null;

    public int $sentencias = 0;

    public function __construct()
    {
        parent::__construct(new PDO('sqlite::memory:'), 'test', '', ['driver' => 'mysql', 'name' => 'mysql_lab']);
    }

    public function selectOne($query, $bindings = [], $useReadPdo = true)
    {
        return (object) ['valor' => 50];
    }

    public function statement($query, $bindings = [])
    {
        $this->sentencias++;
        if ($this->sentencias === 2 && $this->fallarRestauracion) {
            throw new RuntimeException('error de restauración con datos sensibles');
        }

        return true;
    }

    public function transaction(Closure $callback, $attempts = 1)
    {
        if ($this->errorOperacion !== null) {
            throw $this->errorOperacion;
        }

        return $callback($this);
    }
}
