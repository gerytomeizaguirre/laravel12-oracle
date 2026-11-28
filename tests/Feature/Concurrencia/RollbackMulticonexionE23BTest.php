<?php

namespace Tests\Feature\Concurrencia;

use App\Support\Concurrencia\ErrorConcurrencia;
use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use RuntimeException;
use Tests\TestCase;

/** Simula un fallo al revertir; no se conecta a MySQL ni lee credenciales. */
class ConexionConRollbackFallidoE23B extends SQLiteConnection
{
    public bool $desconectada = false;

    public function rollBack($toLevel = null): void
    {
        throw new RuntimeException('SQL y parámetros privados del fallo simulado');
    }

    public function disconnect(): void
    {
        $this->desconectada = true;
        parent::disconnect();
    }
}

class ConexionConDesconexionFallidaE23B extends ConexionConRollbackFallidoE23B
{
    private bool $primerIntento = true;

    public function disconnect(): void
    {
        if ($this->primerIntento) {
            $this->primerIntento = false;
            throw new RuntimeException('Fallo privado al desconectar');
        }

        parent::disconnect();
    }
}

/** Dos PDO SQLite independientes; la conexión llamada mysql_lab solo simula la clasificación del error 1213/1205. */
class RollbackMulticonexionE23BTest extends TestCase
{
    use SimulaErroresMysql;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('CREATE TABLE marcas (id INTEGER PRIMARY KEY, valor TEXT NOT NULL)');
        $this->configurarConexionMysqlSimulada();
        DB::getFacadeRoot()->extend('mysql_lab', static fn (array $config, string $nombre): Connection => new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', $config + ['name' => $nombre]));
    }

    private function conexionError(): Connection
    {
        $conexion = DB::connection('mysql_lab');
        $conexion->statement('CREATE TABLE marcas (id INTEGER PRIMARY KEY, valor TEXT NOT NULL)');

        return $conexion;
    }

    private function abrir(Connection $conexion, string $valor, ?callable $despues = null): void
    {
        $conexion->beginTransaction();
        $conexion->table('marcas')->insert(['valor' => $valor]);
        if ($despues !== null) {
            $conexion->afterCommit($despues);
        }
    }

    public function test_1205_revierte_la_conexion_del_error_y_cancela_after_commit(): void
    {
        $conexion = $this->conexionError();
        $avisos = 0;
        $this->abrir($conexion, 'pendiente', static function () use (&$avisos): void {
            $avisos++;
        });

        $this->assertSame(503, ErrorConcurrencia::responder($this->esperaAgotada(), request())->getStatusCode());

        $this->assertSame(0, $conexion->transactionLevel());
        $this->assertSame(0, $conexion->table('marcas')->count());
        $this->assertSame(0, $avisos);
    }

    public function test_1213_revierte_la_conexion_del_error(): void
    {
        $conexion = $this->conexionError();
        $this->abrir($conexion, 'pendiente');

        $this->assertSame(503, ErrorConcurrencia::responder($this->interbloqueo(), request())->getStatusCode());
        $this->assertSame([0, 0], [$conexion->transactionLevel(), $conexion->table('marcas')->count()]);
    }

    public function test_revierte_ambas_conexiones_aunque_el_error_solo_nazca_en_una(): void
    {
        $mysqlSimulada = $this->conexionError();
        $sqlite = DB::connection();
        $avisos = 0;
        $callback = static function () use (&$avisos): void {
            $avisos++;
        };
        $this->abrir($mysqlSimulada, 'finanzas', $callback);
        $this->abrir($sqlite, 'recursos', $callback);

        $this->assertSame(503, ErrorConcurrencia::responder($this->esperaAgotada(), request())->getStatusCode());

        $this->assertSame([0, 0], [$mysqlSimulada->transactionLevel(), $sqlite->transactionLevel()]);
        $this->assertSame([0, 0, 0], [$mysqlSimulada->table('marcas')->count(), $sqlite->table('marcas')->count(), $avisos]);
    }

    public function test_transaccion_anidada_retrocede_hasta_nivel_cero_y_descarta_callbacks(): void
    {
        $conexion = $this->conexionError();
        $avisos = 0;
        $this->abrir($conexion, 'exterior', static function () use (&$avisos): void {
            $avisos++;
        });
        $this->abrir($conexion, 'interior', static function () use (&$avisos): void {
            $avisos++;
        });
        $this->assertSame(2, $conexion->transactionLevel());

        ErrorConcurrencia::responder($this->interbloqueo(), request());

        $this->assertSame([0, 0, 0], [$conexion->transactionLevel(), $conexion->table('marcas')->count(), $avisos]);
    }

    public function test_fallo_del_rollback_purga_conexion_y_cancela_callbacks_sin_filtrar_el_error(): void
    {
        DB::getFacadeRoot()->extend('mysql_lab', static fn (array $config, string $nombre): Connection => new ConexionConRollbackFallidoE23B(new PDO('sqlite::memory:'), ':memory:', '', $config + ['name' => $nombre]));
        $conexion = $this->conexionError();
        $avisos = 0;
        $this->abrir($conexion, 'pendiente', static function () use (&$avisos): void {
            $avisos++;
        });
        Log::spy();

        $respuesta = ErrorConcurrencia::responder($this->esperaAgotada(), request());

        $this->assertSame(503, $respuesta->getStatusCode());
        $this->assertTrue($conexion->desconectada);
        $this->assertArrayNotHasKey('mysql_lab', DB::getConnections());
        $this->assertSame(0, $avisos);
        $this->assertCount(0, app('db.transactions')->getPendingTransactions());
        $this->assertStringNotContainsString('parámetros privados', $respuesta->getContent());
        Log::shouldHaveReceived('critical')->withArgs(static function (string $mensaje, array $contexto): bool {
            return $contexto['conexion'] === 'mysql_lab'
                && ! str_contains($mensaje.json_encode($contexto), 'parámetros privados');
        })->once();
    }

    public function test_registro_del_rollback_multiconexion_no_incluye_sql_ni_parametros(): void
    {
        $mysqlSimulada = $this->conexionError();
        $this->abrir($mysqlSimulada, 'finanzas');
        $this->abrir(DB::connection(), 'recursos');
        Log::spy();
        $error = $this->esperaAgotada();

        $this->assertFalse(ErrorConcurrencia::reportar($error));
        ErrorConcurrencia::responder($error, request());

        Log::shouldHaveReceived('warning')->withArgs(static fn (string $mensaje, array $contexto): bool => $contexto['codigo'] === 1205 && ! str_contains($mensaje.json_encode($contexto), self::DATO_ENLAZADO))->once();
        Log::shouldHaveReceived('error')->withArgs(static function (string $mensaje, array $contexto): bool {
            $registro = $mensaje.json_encode($contexto);

            return ! str_contains($registro, self::DATO_ENLAZADO)
                && ! str_contains($registro, 'insert into');
        })->twice();
    }

    public function test_si_tambien_falla_desconectar_no_responde_503_ni_conserva_el_pdo(): void
    {
        DB::getFacadeRoot()->extend('mysql_lab', static fn (array $config, string $nombre): Connection => new ConexionConDesconexionFallidaE23B(new PDO('sqlite::memory:'), ':memory:', '', $config + ['name' => $nombre]));
        $conexion = $this->conexionError();
        $avisos = 0;
        $this->abrir($conexion, 'pendiente', static function () use (&$avisos): void {
            $avisos++;
        });

        try {
            ErrorConcurrencia::responder($this->esperaAgotada(), request());
            $this->fail('No debe emitirse 503 si el cierre seguro falló.');
        } catch (RuntimeException $error) {
            $this->assertSame('No se pudo aislar una conexión tras fallar el rollback.', $error->getMessage());
        }

        $this->assertNull($conexion->getRawPdo());
        $this->assertSame(0, $avisos);
        $this->assertCount(0, app('db.transactions')->getPendingTransactions());
    }

    public function test_error_no_relacionado_con_concurrencia_no_toca_ninguna_conexion(): void
    {
        $mysqlSimulada = $this->conexionError();
        $sqlite = DB::connection();
        $this->abrir($mysqlSimulada, 'finanzas');
        $this->abrir($sqlite, 'recursos');

        $this->assertNull(ErrorConcurrencia::responder($this->sintaxis(), request()));
        $this->assertSame([1, 1], [$mysqlSimulada->transactionLevel(), $sqlite->transactionLevel()]);
        $this->assertSame([1, 1], [$mysqlSimulada->table('marcas')->count(), $sqlite->table('marcas')->count()]);
        $mysqlSimulada->rollBack();
        $sqlite->rollBack();
    }
}
