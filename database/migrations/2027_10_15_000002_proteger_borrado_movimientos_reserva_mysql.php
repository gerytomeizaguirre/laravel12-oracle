<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * E2.2B.1: equipara en MySQL/MariaDB la protección del historial de reservas que M9.3 ya aplica en SQLite.
 *
 * Causa: 2027_07_03_000001_movimientos_reservas_m93 crea `movimientos_m93_sin_borrado` (BEFORE DELETE) solo en la
 * rama SQLite; en Percona 8.4 un DELETE directo sobre movimientos_reserva se aceptaba (laboratorio E2.2B). Ninguna
 * restricción declarativa lo impide: CHECK, UNIQUE y FK validan filas escritas, no el borrado de la propia fila.
 *
 * Alcance deliberadamente mínimo: solo DELETE, con el mismo nombre y mensaje que el trigger de SQLite. No cambia el
 * UPDATE (la entrega/devolución asigna `codigo` con un UPDATE inmediato tras el INSERT y SQLite tampoco lo bloquea),
 * ni el INSERT (ya cubierto por movimientos_m93_check y la FK compuesta), ni ningún registro existente.
 * En SQLite no hace nada: el trigger de M9.3 ya existe y su reversión no debe tocarlo.
 * Requiere, como el resto de triggers MySQL, poder crear triggers con binlog (log_bin_trust_function_creators).
 *
 * E2.2B.2: si la migración está pendiente y ya existe un trigger con ese nombre, se detiene sin tocarlo: su origen y
 * su regla efectiva no constan en la historia de migraciones, aunque parezca equivalente. La reversión tampoco retira
 * la protección mientras haya historial: prevalece la conservación de los movimientos.
 */
return new class extends Migration
{
    public const TRIGGER = 'movimientos_m93_sin_borrado';

    public const SENTENCIA_MYSQL = 'CREATE TRIGGER movimientos_m93_sin_borrado BEFORE DELETE ON movimientos_reserva FOR EACH ROW '
        ."BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'el historial de movimientos no se elimina'; END";

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        if (! $this->esMysql($db)) {
            return;
        }
        $existente = $db->selectOne('SELECT action_timing AS momento, event_manipulation AS evento, event_object_table AS tabla '
            .'FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name = ?', [self::TRIGGER]);
        if ($existente !== null) {
            throw new RuntimeException('Ya existe el trigger '.self::TRIGGER." ({$existente->momento} {$existente->evento} ON {$existente->tabla}) "
                .'aunque esta migración no consta como ejecutada. No se modifica ni se reemplaza: revisa su origen y su definición '
                .'(SHOW CREATE TRIGGER '.self::TRIGGER.') y decide con el DBA antes de volver a migrar.');
        }
        $db->unprepared(self::SENTENCIA_MYSQL);
    }

    /** En SQLite no se toca el trigger, que pertenece a M9.3. En MySQL no se retira la protección si hay historial. */
    public function down(): void
    {
        $db = DB::connection($this->getConnection());
        if (! $this->esMysql($db)) {
            return;
        }
        if ($db->selectOne('SELECT 1 AS hay FROM movimientos_reserva LIMIT 1') !== null) {
            throw new RuntimeException('Hay movimientos de reservas registrados: la protección '.self::TRIGGER
                .' no se retira para conservar el historial.');
        }
        $db->unprepared('DROP TRIGGER IF EXISTS '.self::TRIGGER);
    }

    private function esMysql(Connection $db): bool
    {
        return in_array($db->getDriverName(), ['mysql', 'mariadb'], true);
    }
};
