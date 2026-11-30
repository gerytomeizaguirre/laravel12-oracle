<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * B-07 (D-09, D-13 y D-16 del diseño de B-06–B-08), solo para compromisos sin contrato:
 * - La solicitud de cierre de compromiso (D-14) admite el tipo «cumplimiento», con el importe que libera en el mismo acto
 *   (cero si lo ejecutado iguala lo vigente). La reducción conserva su importe obligatorio y positivo.
 * - Movimientos nuevos: «cumplimiento» (el compromiso pasa a cumplido sin cambiar su vigente) y «liberacion_complementaria»
 *   (un compromiso cumplido cuyo gasto se anuló libera parte del remanente y sigue cumplido). Un cumplido sin ejecución
 *   restante puede liberarse por completo («liberacion»: cumplido → liberado).
 * - Compromiso cumplido: solo cumplido → cumplido con vigente menor, o cumplido → liberado con vigente cero; los datos de
 *   la declaración de cumplimiento (fecha, actor, motivo) no se reescriben.
 * Ampliación compatible: no modifica filas existentes. Sustituye triggers/CHECK de M10.2, D-05 y D-14.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->solicitudes(true);
        $this->movimientos(true);
        $this->compromisos(true);
    }

    public function down(): void
    {
        if (DB::table('solicitudes_cierre_compromiso')->where('tipo', 'cumplimiento')->exists()
            || DB::table('movimientos_compromiso')->whereIn('tipo', ['cumplimiento', 'liberacion_complementaria'])->exists()
            || DB::table('compromisos_presupuestarios')->where('estado', 'cumplido')->exists()) {
            throw new RuntimeException('Hay cumplimientos o liberaciones complementarias registrados: no se revierte B-07.');
        }
        $this->solicitudes(false);
        $this->movimientos(false);
        $this->compromisos(false);
    }

    private function mysql(): bool
    {
        $driver = DB::connection($this->getConnection())->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            throw new RuntimeException('Motor no soportado para el cumplimiento de compromisos.');
        }

        return $driver !== 'sqlite';
    }

    private function exacto(string $expr): string
    {
        return $this->mysql() ? "CAST({$expr} AS BINARY)" : $expr;
    }

    private function crear(string $nombre, string $momento, string $condicion, string $mensaje): void
    {
        DB::unprepared("DROP TRIGGER IF EXISTS {$nombre}");
        if ($this->mysql()) {
            DB::unprepared("CREATE TRIGGER {$nombre} {$momento} FOR EACH ROW BEGIN IF {$condicion} THEN "
                ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$mensaje}'; END IF; END");
        } else {
            DB::unprepared("CREATE TRIGGER {$nombre} {$momento} WHEN {$condicion} BEGIN SELECT RAISE(ABORT, '{$mensaje}'); END");
        }
    }

    private function check(string $tabla, string $nombreCheck, string $prefijoTriggers, string $regla, string $mensaje): void
    {
        if ($this->mysql()) {
            DB::statement("ALTER TABLE {$tabla} DROP CHECK {$nombreCheck}");
            DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$nombreCheck} CHECK (".str_replace('NEW.', '', $regla).')');

            return;
        }
        foreach (['INSERT', 'UPDATE'] as $evento) {
            $trigger = $prefijoTriggers.'_'.strtolower($evento);
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            DB::unprepared("CREATE TRIGGER {$trigger} BEFORE {$evento} ON {$tabla} WHEN NOT ({$regla}) BEGIN SELECT RAISE(ABORT, '{$mensaje}'); END");
        }
    }

    /** Misma regla de estados que D-14, con el tipo «cumplimiento» y su importe liberado (≥ 0). */
    private function solicitudes(bool $b07): void
    {
        $e = fn (string $x) => $this->exacto($x);
        $estado = $e('NEW.estado');
        $tipo = $e('NEW.tipo');
        $columna = 'compromiso_presupuestario_id';
        $sinDecision = 'NEW.autorizado_por_id IS NULL AND NEW.autorizado_at IS NULL AND NEW.token_decision IS NULL';
        $sinRetiro = 'NEW.retirado_por_id IS NULL AND NEW.retirado_at IS NULL AND NEW.token_retiro IS NULL';
        $tipos = $b07
            ? "{$tipo} IN ('liberacion','cancelacion','reduccion','cumplimiento')"
                ." AND (({$tipo} = 'reduccion' AND NEW.importe IS NOT NULL AND NEW.importe > 0)"
                ." OR ({$tipo} = 'cumplimiento' AND NEW.importe IS NOT NULL AND NEW.importe >= 0)"
                ." OR ({$tipo} IN ('liberacion','cancelacion') AND NEW.importe IS NULL))"
            : "{$tipo} IN ('liberacion','cancelacion','reduccion')"
                ." AND (({$tipo} = 'reduccion' AND NEW.importe IS NOT NULL AND NEW.importe > 0)"
                ." OR ({$tipo} <> 'reduccion' AND NEW.importe IS NULL))";
        $check = "{$estado} IN ('solicitada','autorizada','retirada') AND {$tipos}"
            ." AND (({$estado} = 'solicitada' AND NEW.abierta_{$columna} = NEW.{$columna} AND {$sinDecision} AND {$sinRetiro})"
            ." OR ({$estado} = 'autorizada' AND NEW.abierta_{$columna} IS NULL AND NEW.autorizado_por_id IS NOT NULL"
            ." AND NEW.autorizado_at IS NOT NULL AND NEW.token_decision IS NOT NULL AND NEW.autorizado_por_id <> NEW.solicitado_por_id AND {$sinRetiro})"
            ." OR ({$estado} = 'retirada' AND NEW.abierta_{$columna} IS NULL AND NEW.retirado_por_id IS NOT NULL"
            ." AND NEW.retirado_at IS NOT NULL AND NEW.token_retiro IS NOT NULL AND {$sinDecision}))";
        $this->check('solicitudes_cierre_compromiso', 'solicitudes_cierre_compromiso_check', 'solicitudes_cierre_compromiso_estado', $check,
            'solicitud de autorizacion inconsistente');
    }

    private function movimientos(bool $b07): void
    {
        $e = fn (string $x) => $this->exacto($x);
        $mysql = $this->mysql();
        $fila = $mysql ? '' : 'NEW.';
        $tipos = "'creacion', 'activacion', 'incremento', 'reduccion', 'liberacion', 'cancelacion', 'vinculo_contrato'"
            .($b07 ? ", 'cumplimiento', 'liberacion_complementaria'" : '');
        $regla = "{$fila}importe >= 0 AND {$fila}importe_resultante >= 0 AND ".$e($fila.'tipo')." IN ({$tipos})";
        if ($mysql) {
            DB::statement('ALTER TABLE movimientos_compromiso DROP CHECK movimientos_m102_check');
            DB::statement("ALTER TABLE movimientos_compromiso ADD CONSTRAINT movimientos_m102_check CHECK ({$regla})");
        } else {
            foreach (['INSERT', 'UPDATE'] as $evento) {
                $trigger = 'movimientos_m102_'.strtolower($evento);
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
                DB::unprepared("CREATE TRIGGER {$trigger} BEFORE {$evento} ON movimientos_compromiso WHEN NOT ({$regla}) BEGIN SELECT RAISE(ABORT, 'compromiso inconsistente'); END");
            }
        }

        // Historial encadenado de M10.2 con los tipos nuevos de B-07.
        $difiere = static fn (string $a, string $b): string => "ABS(({$a}) - ({$b})) >= 0.005";
        $aprobada = $e('v.estado')." = 'aprobada'";
        $compromiso = static fn (string $columna): string => "(SELECT {$columna} FROM compromisos_presupuestarios c WHERE c.id = NEW.compromiso_presupuestario_id)";
        $estado = $compromiso($e('c.estado'));
        $anterior = '(SELECT m.importe_resultante FROM movimientos_compromiso m WHERE m.compromiso_presupuestario_id = NEW.compromiso_presupuestario_id ORDER BY m.id DESC LIMIT 1)';
        $hay = '(EXISTS (SELECT 1 FROM movimientos_compromiso m WHERE m.compromiso_presupuestario_id = NEW.compromiso_presupuestario_id))';
        $tipo = $e('NEW.tipo');
        $historial = "({$difiere('NEW.importe_resultante', $compromiso('c.importe_vigente'))}"
            .' OR (NEW.version_presupuesto_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM versiones_presupuesto v'
            ." WHERE v.id = NEW.version_presupuesto_id AND v.presupuesto_id = {$compromiso('c.presupuesto_id')} AND {$aprobada}))"
            ." OR ({$tipo} = 'creacion' AND {$hay}) OR ({$tipo} <> 'creacion' AND NOT {$hay})"
            ." OR ({$tipo} = 'creacion' AND ({$estado} <> 'propuesto' OR {$difiere('NEW.importe', $compromiso('c.importe_original'))}))"
            ." OR ({$tipo} = 'activacion' AND ({$estado} <> 'activo' OR NEW.version_presupuesto_id IS NULL"
            ." OR {$difiere('NEW.importe', $anterior)} OR {$difiere('NEW.importe_resultante', $anterior)}))"
            ." OR ({$tipo} = 'incremento' AND ({$estado} <> 'activo' OR NEW.version_presupuesto_id IS NULL OR NEW.importe <= 0"
            ." OR {$difiere($anterior.' + NEW.importe', 'NEW.importe_resultante')}))"
            ." OR ({$tipo} = 'reduccion' AND ({$estado} <> 'activo' OR NEW.version_presupuesto_id IS NULL OR NEW.importe <= 0 OR NEW.importe_resultante <= 0"
            ." OR {$difiere($anterior.' - NEW.importe', 'NEW.importe_resultante')}))"
            ." OR ({$tipo} IN ('liberacion', 'cancelacion') AND ({$estado} <> (CASE WHEN {$tipo} = 'liberacion' THEN 'liberado' ELSE 'cancelado' END)"
            ." OR {$difiere('NEW.importe', $anterior)} OR {$difiere('NEW.importe_resultante', '0')}))"
            ." OR ({$tipo} = 'vinculo_contrato' AND ({$compromiso('c.contrato_id')} IS NULL OR {$difiere('NEW.importe', '0')}"
            ." OR {$difiere('NEW.importe_resultante', $anterior)}))";
        if ($b07) {
            $historial .= " OR ({$tipo} = 'cumplimiento' AND ({$estado} <> 'cumplido' OR NEW.version_presupuesto_id IS NULL"
                ." OR {$difiere('NEW.importe', $anterior)} OR {$difiere('NEW.importe_resultante', $anterior)}))"
                ." OR ({$tipo} = 'liberacion_complementaria' AND ({$estado} <> 'cumplido' OR NEW.version_presupuesto_id IS NULL"
                ." OR NEW.importe <= 0 OR NEW.importe_resultante <= 0 OR {$difiere($anterior.' - NEW.importe', 'NEW.importe_resultante')}))";
        }
        $historial .= ')';
        $this->crear('movimientos_m102_historial', 'BEFORE INSERT ON movimientos_compromiso', $historial,
            'el compromiso no es coherente con su orden, presupuesto o historial');
    }

    /** Inmutabilidad de compromisos de D-05 (000003) con las transiciones de B-07 desde «cumplido». */
    private function compromisos(bool $b07): void
    {
        $e = fn (string $x) => $this->exacto($x);
        $mysql = $this->mysql();
        $distinto = static fn (string $campo, bool $texto = false): string => '('.($texto
            ? $e("OLD.{$campo}").' <> '.$e("NEW.{$campo}") : "OLD.{$campo} <> NEW.{$campo}")
            ." OR (OLD.{$campo} IS NULL AND NEW.{$campo} IS NOT NULL) OR (OLD.{$campo} IS NOT NULL AND NEW.{$campo} IS NULL))";
        [$viejo, $nuevo] = [$e('OLD.estado'), $e('NEW.estado')];
        $inmutable = 'NEW.importe_original <> OLD.importe_original OR NEW.operacion_id <> OLD.operacion_id OR NEW.presupuesto_id <> OLD.presupuesto_id'
            ." OR {$distinto('moneda_id')} OR {$distinto('responsable_id')} OR {$distinto('partida_presupuesto_id')} OR {$distinto('created_at')}"
            ." OR {$distinto('concepto', true)} OR {$distinto('referencia', true)} OR {$distinto('token_envio', true)} OR {$distinto('huella_envio', true)}"
            ." OR (OLD.codigo IS NOT NULL AND {$distinto('codigo', true)})"
            ." OR (OLD.contrato_id IS NOT NULL AND ({$distinto('contrato_id')} OR {$distinto('contrato_version')}))"
            ." OR (OLD.activado_at IS NOT NULL AND {$distinto('activado_at')})"
            .' OR (OLD.version_autorizada_id IS NOT NULL AND NEW.version_autorizada_id IS NULL)'
            ." OR ({$viejo} = 'propuesto' AND ({$nuevo} IS NULL OR {$nuevo} NOT IN ('propuesto', 'activo', 'cancelado')))"
            ." OR ({$viejo} = 'activo' AND ({$nuevo} IS NULL OR {$nuevo} NOT IN ('activo', 'cumplido', 'liberado', 'cancelado')))";
        if ($b07) {
            $inmutable .= " OR ({$viejo} IN ('liberado', 'cancelado'))"
                ." OR ({$viejo} = 'cumplido' AND ({$nuevo} IS NULL OR {$nuevo} NOT IN ('cumplido', 'liberado')"
                ." OR {$distinto('cerrado_at')} OR {$distinto('cerrado_por_id')} OR {$distinto('motivo_cierre', true)}"
                ." OR {$distinto('contrato_id')}))"
                ." OR (OLD.importe_vigente <> NEW.importe_vigente AND NOT (({$viejo} = 'activo' AND {$nuevo} = 'activo')"
                ." OR ({$viejo} = 'cumplido' AND {$nuevo} = 'cumplido' AND NEW.importe_vigente < OLD.importe_vigente)"
                ." OR {$nuevo} IN ('liberado', 'cancelado')))";
        } else {
            $inmutable .= " OR ({$viejo} IN ('cumplido', 'liberado', 'cancelado'))"
                ." OR (OLD.importe_vigente <> NEW.importe_vigente AND NOT (({$viejo} = 'activo' AND {$nuevo} = 'activo') OR {$nuevo} IN ('liberado', 'cancelado')))";
        }
        $this->crear('compromisos_m102_inmutables', 'BEFORE UPDATE ON compromisos_presupuestarios', $inmutable, 'el historial de compromisos no se modifica');
    }
};
