<?php

namespace Tests\Feature\Concurrencia;

use Exception;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use PDOException;
use ReflectionProperty;

/**
 * E2.3B: excepciones de MySQL construidas como las produce pdo_mysql (código SQLSTATE en getCode() y errorInfo con
 * SQLSTATE, código del servidor y mensaje). Son SIMULACIONES deterministas para las clasificaciones; los errores
 * reales 1213/1205 se certifican aparte contra Percona 8.4 por HTTP.
 *
 * La conexión «mysql_lab» solo existe en la configuración (driver mysql): nunca se abre.
 */
trait SimulaErroresMysql
{
    protected const SQL_INTERNO = 'insert into "eventos_auditoria" ("valores") values (?)';

    protected const DATO_ENLAZADO = 'dato-secreto-enlazado';

    protected function configurarConexionMysqlSimulada(): void
    {
        config(['database.connections.mysql_lab' => [
            'driver' => 'mysql', 'host' => '203.0.113.10', 'port' => 3306, 'database' => 'base_interna_lab',
            'username' => 'usuario_lab', 'password' => 'clave_no_usada', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]]);
    }

    protected function errorMysql(string $sqlstate, int $codigo, string $mensaje, string $conexion = 'mysql_lab', string $clase = QueryException::class): QueryException
    {
        $pdo = new PDOException("SQLSTATE[{$sqlstate}]: {$mensaje}");
        (new ReflectionProperty(Exception::class, 'code'))->setValue($pdo, $sqlstate);
        $pdo->errorInfo = [$sqlstate, $codigo, $mensaje];

        return new $clase($conexion, self::SQL_INTERNO, [self::DATO_ENLAZADO], $pdo);
    }

    protected function interbloqueo(string $conexion = 'mysql_lab'): QueryException
    {
        return $this->errorMysql('40001', 1213, 'Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', $conexion);
    }

    protected function esperaAgotada(): QueryException
    {
        return $this->errorMysql('HY000', 1205, 'General error: 1205 Lock wait timeout exceeded; try restarting transaction');
    }

    protected function claveForanea(): QueryException
    {
        return $this->errorMysql('23000', 1452, 'Integrity constraint violation: 1452 Cannot add or update a child row: a foreign key constraint fails');
    }

    protected function unicidad(): QueryException
    {
        return $this->errorMysql('23000', 1062, "Integrity constraint violation: 1062 Duplicate entry 'x' for key 'reservas_token_envio_unique'",
            clase: UniqueConstraintViolationException::class);
    }

    protected function sintaxis(): QueryException
    {
        return $this->errorMysql('42000', 1064, 'Syntax error or access violation: 1064 You have an error in your SQL syntax');
    }

    /**
     * Lanza $error las primeras $veces que se ejecuta una inserción en $tabla (la sentencia ya se ejecutó: debe
     * revertirla la transacción). Devuelve un contador de inyecciones.
     */
    protected function inyectarEnInsercion(string $tabla, int $veces, QueryException $error): callable
    {
        $inyecciones = 0;
        DB::listen(function (QueryExecuted $consulta) use (&$inyecciones, $tabla, $veces, $error): void {
            if ($inyecciones < $veces && str_starts_with(strtolower(ltrim($consulta->sql)), 'insert') && str_contains($consulta->sql, '"'.$tabla.'"')) {
                $inyecciones++;
                throw $error;
            }
        });

        return static function () use (&$inyecciones): int {
            return $inyecciones;
        };
    }

    /** Nada interno en la respuesta: ni SQL, ni valores enlazados, ni datos de conexión, ni rutas del servidor. */
    protected function assertSinDetallesInternos(string $contenido): void
    {
        foreach (['insert into', 'eventos_auditoria', self::DATO_ENLAZADO, 'SQLSTATE', '1213', '1205', 'Deadlock', 'Lock wait',
            'base_interna_lab', 'usuario_lab', '203.0.113.10', 'mysql_lab', 'vendor', base_path()] as $fragmento) {
            $this->assertStringNotContainsStringIgnoringCase($fragmento, $contenido, "La respuesta expone «{$fragmento}».");
        }
    }
}
