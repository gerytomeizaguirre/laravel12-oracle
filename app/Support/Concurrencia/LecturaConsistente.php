<?php

namespace App\Support\Concurrencia;

use Illuminate\Support\Facades\DB;

/**
 * E2.3C.2 (P5-C1): una sola fotografía de lectura para cálculos que combinan varias consultas (huella financiera).
 *
 * Sin transacción, cada sentencia SELECT de InnoDB ve su propio instante: si otra conexión confirma un cambio entre dos
 * consultas, el cálculo mezcla datos de antes y de después (huella híbrida). Dentro de una transacción REPEATABLE READ
 * todas las lecturas consistentes (sin FOR UPDATE) usan la vista creada en la primera de ellas.
 *
 * - Sin transacción abierta en la conexión: abre una transacción breve, la declara solo lectura y REPEATABLE READ solo
 *   para esa transacción (SET TRANSACTION sin SESSION ni GLOBAL: no cambia el aislamiento de la sesión ni el global),
 *   ejecuta la lectura y confirma. No toma bloqueos de fila ni impide que otras conexiones confirmen; una escritura
 *   dentro de ella falla en MySQL/Percona (error 1792), lo que garantiza que no se escribe ni se audita.
 * - Con una transacción ya abierta: la ejecuta dentro, sin anidar ni crear otra fotografía (un SAVEPOINT no crea una
 *   vista nueva). El propietario exterior decide aislamiento, bloqueos y confirmación; si esa transacción ya leyó
 *   datos, las lecturas usan su vista existente, y las lecturas FOR UPDATE del propietario ven lo último confirmado.
 * - SQLite (desarrollo y pruebas) no admite SET TRANSACTION; su transacción ya es serializable.
 *
 * El llamador debe devolver datos ya materializados (arreglos, colecciones cargadas) y generar HTML, PDF o XLSX
 * después: la transacción no debe quedar abierta durante la generación ni el envío de la respuesta.
 */
final class LecturaConsistente
{
    private const DRIVERS = ['mysql', 'mariadb'];

    /**
     * Valores calculados dentro de la fotografía que esta clase abrió (null fuera de ella). Solo se conservan mientras
     * dura esa transacción de solo lectura, en la que los datos leídos no pueden cambiar; nunca dentro de una
     * transacción ajena, cuyo propietario podría escribir entre dos lecturas.
     *
     * @var array<string, mixed>|null
     */
    private static ?array $memoria = null;

    /**
     * @template T
     *
     * @param  callable(): T  $lectura
     * @return T
     */
    public static function ejecutar(callable $lectura, ?string $conexion = null): mixed
    {
        $db = DB::connection($conexion);
        if ($db->transactionLevel() > 0) {
            return $lectura();
        }
        if (in_array($db->getDriverName(), self::DRIVERS, true)) {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        }
        self::$memoria = [];
        try {
            return $db->transaction(fn () => $lectura());
        } finally {
            self::$memoria = null;
        }
    }

    /**
     * Reutiliza dentro de la misma fotografía valores ya calculados por clave (p. ej., la huella de cada orden al
     * generar totales y filas de un reporte). Fuera de una fotografía propia calcula siempre.
     *
     * @param  list<int|string>  $claves
     * @param  callable(list<int|string>): array<int|string, mixed>  $calcular  recibe las claves que faltan
     * @return array<int|string, mixed>
     */
    public static function recordarVarios(string $espacio, array $claves, callable $calcular): array
    {
        if (self::$memoria === null) {
            return $calcular($claves);
        }
        $faltan = array_values(array_filter($claves, fn ($c) => ! array_key_exists("{$espacio}:{$c}", self::$memoria)));
        if ($faltan !== []) {
            foreach ($calcular($faltan) as $clave => $valor) {
                self::$memoria["{$espacio}:{$clave}"] = $valor;
            }
        }
        $valores = [];
        foreach ($claves as $clave) {
            if (array_key_exists("{$espacio}:{$clave}", self::$memoria)) {
                $valores[$clave] = self::$memoria["{$espacio}:{$clave}"];
            }
        }

        return $valores;
    }
}
