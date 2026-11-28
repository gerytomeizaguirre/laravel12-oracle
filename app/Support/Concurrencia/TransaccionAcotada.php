<?php

namespace App\Support\Concurrencia;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * E2.3B.2: transacción con reintento solo ante interbloqueo y espera de bloqueo acotada por sesión.
 *
 * Laravel 12 (`DB::transaction($cb, $intentos)`) repite cualquier error que su detector considere de concurrencia,
 * incluido 1205: con innodb_lock_wait_timeout=50, tres esperas agotadas suman unos 150 s (medido en Percona 8.4).
 * Cambiar ese detector afectaría a todas las Actions, así que aquí cada intento es `DB::transaction($cb)` con UN
 * intento (Laravel revierte completo antes de propagar) y solo se repite si:
 *   - el error es 1213 / SQLSTATE 40001 de una conexión MySQL (ErrorConcurrencia, por código, nunca por texto);
 *   - la llamada no está dentro de otra transacción;
 *   - la conexión volvió al nivel 0 (nada quedó abierto de este intento).
 * Un 1205 o cualquier otro error se propaga en el primer intento. Es el mismo bucle de Laravel con un criterio más
 * estricto, no un segundo sistema de reintentos: los callbacks afterCommit de un intento revertido se descartan.
 *
 * En MySQL/MariaDB y solo en el nivel superior, innodb_lock_wait_timeout se fija para la sesión durante la llamada y
 * se restaura al valor previo de esa misma sesión (no al global), tanto si termina bien como si falla. Si no se puede
 * restaurar, la conexión se purga para que no se reutilice con el valor reducido.
 *
 * Dentro de una transacción externa no se reintenta ni se cambia la sesión: el error (DeadlockException de Laravel,
 * también para 1205) llega a su propietario, que decide revertir o no; la espera es la que tenga esa sesión.
 */
final class TransaccionAcotada
{
    private const DRIVERS = ['mysql', 'mariadb'];

    /**
     * @template T
     *
     * @param  Closure(): T  $operacion
     * @return T
     */
    public static function ejecutar(Closure $operacion, int $intentosInterbloqueo, int $esperaBloqueoSegundos, ?string $conexion = null): mixed
    {
        $db = DB::connection($conexion);
        $exterior = $db->transactionLevel() > 0;
        $previa = $exterior ? null : self::fijarEspera($db, max(1, $esperaBloqueoSegundos));

        $falloOperacion = null;
        try {
            for ($intento = 1; ; $intento++) {
                try {
                    return $db->transaction($operacion);
                } catch (Throwable $error) {
                    $repetir = ! $exterior && $intento < max(1, $intentosInterbloqueo) && $db->transactionLevel() === 0
                        && ErrorConcurrencia::clasificar($error) === ErrorConcurrencia::INTERBLOQUEO;
                    if (! $repetir) {
                        throw $error;
                    }
                }
            }
        } catch (Throwable $error) {
            $falloOperacion = $error;
            throw $error;
        } finally {
            if ($previa !== null) {
                self::restaurarEspera($db, $previa, $falloOperacion);
            }
        }
    }

    /** Valor previo de la sesión, o null si el motor no es MySQL/MariaDB o ya tenía el valor pedido. */
    private static function fijarEspera(Connection $db, int $segundos): ?int
    {
        if (! in_array($db->getDriverName(), self::DRIVERS, true)) {
            return null;
        }
        // Conexión de escritura: la misma que ejecutará la transacción.
        $previa = (int) $db->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS valor', [], false)->valor;
        if ($previa === $segundos) {
            return null;
        }
        $db->statement('SET SESSION innodb_lock_wait_timeout = '.$segundos);

        return $previa;
    }

    private static function restaurarEspera(Connection $db, int $previa, ?Throwable $falloOperacion): void
    {
        try {
            $db->statement('SET SESSION innodb_lock_wait_timeout = '.$previa);
        } catch (Throwable $error) {
            // No dejar una conexión reutilizable con la espera reducida; sin ocultar el error original de la operación.
            Log::warning('No se pudo restaurar innodb_lock_wait_timeout de la sesión; se purga la conexión.', [
                'conexion' => $db->getName(), 'error' => class_basename($error),
            ]);
            try {
                DB::purge($db->getName());
            } catch (Throwable $falloPurga) {
                // purge() desconecta antes de retirar la conexión de la caché. Si falla,
                // separar el PDO evita reutilizar la sesión con el timeout desconocido.
                $db->setPdo(null)->setReadPdo(null);
                Log::error('No se pudo purgar la conexión tras fallar la restauración de sesión.', [
                    'conexion' => $db->getName(), 'error' => class_basename($falloPurga),
                ]);

                throw new FalloAislamientoSesion(
                    'No se pudo aislar la conexión después de restaurar la sesión.',
                    0,
                    $falloOperacion ?? $falloPurga,
                );
            }
        }
    }
}
