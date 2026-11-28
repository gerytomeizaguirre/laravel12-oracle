<?php

namespace App\Support\Concurrencia;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * E2.3B (P2): errores transitorios de concurrencia de MySQL/Percona que llegan sin resolver al límite HTTP.
 *
 * Solo se reconocen por los códigos estructurados del driver (errorInfo de PDO), nunca por el texto del mensaje:
 * 1213 / SQLSTATE 40001 (interbloqueo) y 1205 / SQLSTATE HY000 (espera de bloqueo agotada), y solo si la excepción
 * pertenece a una conexión configurada con driver mysql o mariadb. Cualquier otra excepción (integridad, unicidad,
 * permisos, sintaxis, conexión, SQLite...) sigue el manejo habitual de Laravel.
 *
 * Una transacción de nivel superior ya revierte antes de propagar (DB::transaction). Una anidada propaga
 * DeadlockException (con la QueryException original) a su propietario, que también revierte. Aun así, antes de
 * responder se comprueba que ninguna conexión conserve una transacción abierta: en el límite HTTP ya no queda
 * propietario, y un 1205 en InnoDB revierte solo la sentencia afectada (innodb_rollback_on_timeout=OFF).
 * La solicitud fallida no conserva trabajo sin confirmar de ningún módulo ni motor, aunque el error haya nacido en
 * otra conexión. No es una transacción distribuida: cambios ya confirmados antes del error no se pueden deshacer.
 */
final class ErrorConcurrencia
{
    public const INTERBLOQUEO = 'interbloqueo';

    public const ESPERA_AGOTADA = 'espera_agotada';

    private const DRIVERS = ['mysql', 'mariadb'];

    public const MENSAJE = 'La operación no se completó porque otra persona estaba modificando los mismos datos al mismo tiempo. '
        .'Actualiza la página y comprueba el estado actual antes de volver a intentarlo.';

    /** Tipo de conflicto transitorio, o null si la excepción no lo es. */
    public static function clasificar(Throwable $error): ?string
    {
        $consulta = self::consulta($error);
        if ($consulta === null) {
            return null;
        }
        [$sqlstate, $codigo] = self::codigos($consulta);

        return match (true) {
            $codigo === 1213 && $sqlstate === '40001' => self::INTERBLOQUEO,
            $codigo === 1205 && $sqlstate === 'HY000' => self::ESPERA_AGOTADA,
            default => null,
        };
    }

    /**
     * Registro sin SQL, valores enlazados ni mensaje del servidor. Devuelve false para que Laravel no registre además
     * la excepción completa; null deja el registro habitual para cualquier otra excepción.
     */
    public static function reportar(Throwable $error): ?bool
    {
        $tipo = self::clasificar($error);
        if ($tipo === null) {
            return null;
        }
        $consulta = self::consulta($error);
        [$sqlstate, $codigo] = self::codigos($consulta);
        Log::warning('Conflicto de concurrencia no resuelto en la solicitud.', [
            'tipo' => $tipo, 'codigo' => $codigo, 'sqlstate' => $sqlstate, 'conexion' => $consulta->connectionName,
            'anidada' => $error instanceof DeadlockException,
        ]);

        return false;
    }

    /** Respuesta 503 controlada (HTML o JSON), o null para el manejo habitual. */
    public static function responder(Throwable $error, Request $request): ?Response
    {
        $tipo = self::clasificar($error);
        if ($tipo === null) {
            return null;
        }
        self::cerrarTransaccionesAbiertas($tipo);

        $cabeceras = ['Cache-Control' => 'no-store, private'];
        if ($request->expectsJson()) {
            return response()->json(['message' => self::MENSAJE, 'codigo' => 'conflicto_concurrencia', 'tipo' => $tipo], 503, $cabeceras);
        }

        return response()->view('errors.concurrencia', ['volver' => self::volver($request)], 503, $cabeceras);
    }

    private static function consulta(Throwable $error): ?QueryException
    {
        $consulta = match (true) {
            $error instanceof QueryException => $error,
            $error instanceof DeadlockException && $error->getPrevious() instanceof QueryException => $error->getPrevious(),
            default => null,
        };
        $driver = $consulta === null ? null : config("database.connections.{$consulta->connectionName}.driver");

        return in_array($driver, self::DRIVERS, true) ? $consulta : null;
    }

    /** @return array{0: string, 1: int} SQLSTATE y código del servidor según el driver. */
    private static function codigos(QueryException $consulta): array
    {
        $info = is_array($consulta->errorInfo) ? $consulta->errorInfo : [];

        return [(string) ($info[0] ?? ''), (int) ($info[1] ?? 0)];
    }

    /**
     * Política del límite HTTP: revertir todas las transacciones todavía abiertas de esta solicitud, incluida la
     * conexión del error, las de otros módulos y las de otros motores. No adivinar que una transacción abierta ajena al
     * error es independiente y se puede confirmar después de responder 503. rollBack(0) también elimina los callbacks
     * afterCommit de todos los niveles anidados. Si falla, purgar la conexión y limpiar sus callbacks; si tampoco se
     * puede purgar, no devolver un 503 como si el cierre seguro estuviera garantizado.
     */
    private static function cerrarTransaccionesAbiertas(string $tipo): void
    {
        foreach (DB::getConnections() as $nombre => $conexion) {
            $nivel = $conexion->transactionLevel();
            if ($nivel === 0) {
                continue;
            }
            Log::error('Transacción abierta al llegar un conflicto de concurrencia al límite HTTP: se revierte.', [
                'tipo' => $tipo, 'conexion' => $nombre, 'nivel' => $nivel,
            ]);
            try {
                $conexion->rollBack(0);
            } catch (Throwable) {
                Log::critical('Falló la reversión de una transacción al terminar la solicitud; se purga la conexión.', [
                    'tipo' => $tipo, 'conexion' => $nombre, 'nivel' => $nivel,
                ]);
                try {
                    DB::purge($nombre);
                } catch (Throwable) {
                    // Incluso si un adaptador personalizado falla al desconectar, no conservar el PDO transaccional.
                    $conexion->setPdo(null)->setReadPdo(null);
                    throw new RuntimeException('No se pudo aislar una conexión tras fallar el rollback.');
                } finally {
                    app('db.transactions')->rollback($nombre, 0);
                }
            }
        }
    }

    /** Solo la página previa de la propia aplicación (sesión); nunca la cabecera Referer. */
    private static function volver(Request $request): string
    {
        $previa = $request->hasSession() ? $request->session()->previousUrl() : null;
        $base = rtrim(url('/'), '/').'/';

        return is_string($previa) && str_starts_with($previa, $base) ? $previa : route('perfil.edit');
    }
}
