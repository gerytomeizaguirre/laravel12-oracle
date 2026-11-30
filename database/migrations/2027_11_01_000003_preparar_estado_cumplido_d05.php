<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Prepara el estado cumplido sin decidir automáticamente obligaciones ni liberar su importe ejecutado. */
return new class extends Migration
{
    public function up(): void
    {
        $this->restricciones(true);
    }

    public function down(): void
    {
        if (DB::table('compromisos_presupuestarios')->exists()) {
            throw new RuntimeException('No se revierten reglas de compromisos con historia económica.');
        }
        $this->restricciones(false);
    }

    private function restricciones(bool $permitirCumplido): void
    {
        $driver = DB::connection($this->getConnection())->getDriverName();
        $mysql = in_array($driver, ['mysql', 'mariadb'], true);
        if (! $mysql && $driver !== 'sqlite') {
            throw new RuntimeException('Motor de compromisos no soportado.');
        }
        $exacto = static fn (string $valor): string => $mysql ? "CAST({$valor} AS BINARY)" : $valor;
        $fila = $driver === 'sqlite' ? 'NEW.' : '';
        $estado = $exacto($fila.'estado');
        $estados = $permitirCumplido ? "'propuesto', 'activo', 'cumplido', 'liberado', 'cancelado'" : "'propuesto', 'activo', 'liberado', 'cancelado'";
        $check = "{$fila}importe_original > 0 AND {$fila}importe_vigente >= 0 AND {$estado} IN ({$estados})"
            ." AND ({$estado} NOT IN ('liberado', 'cancelado') OR {$fila}importe_vigente = 0)"
            ." AND ({$estado} <> 'propuesto' OR ({$fila}importe_vigente = {$fila}importe_original AND {$fila}version_autorizada_id IS NULL AND {$fila}activado_at IS NULL))"
            ." AND ({$estado} <> 'activo' OR ({$fila}importe_vigente > 0 AND {$fila}version_autorizada_id IS NOT NULL AND {$fila}activado_at IS NOT NULL))"
            ." AND ({$estado} NOT IN ('liberado', 'cancelado') OR ({$fila}cerrado_at IS NOT NULL AND {$fila}cerrado_por_id IS NOT NULL AND {$fila}motivo_cierre IS NOT NULL))"
            ." AND ({$estado} <> 'liberado' OR {$fila}version_autorizada_id IS NOT NULL)"
            ." AND (({$fila}contrato_id IS NULL AND {$fila}contrato_version IS NULL) OR ({$fila}contrato_id IS NOT NULL AND {$fila}contrato_version IS NOT NULL))";
        if ($permitirCumplido) {
            $check .= " AND ({$estado} <> 'cumplido' OR ({$fila}importe_vigente > 0 AND {$fila}version_autorizada_id IS NOT NULL"
                ." AND {$fila}activado_at IS NOT NULL AND {$fila}cerrado_at IS NOT NULL AND {$fila}cerrado_por_id IS NOT NULL"
                ." AND {$fila}motivo_cierre IS NOT NULL))";
        }
        if ($driver === 'sqlite') {
            foreach (['compromisos_m102_insert', 'compromisos_m102_update', 'compromisos_m102_inmutables'] as $nombre) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$nombre}");
            }
            foreach (['INSERT', 'UPDATE'] as $evento) {
                $nombre = 'compromisos_m102_'.strtolower($evento);
                DB::unprepared("CREATE TRIGGER {$nombre} BEFORE {$evento} ON compromisos_presupuestarios WHEN NOT ({$check})"
                    ." BEGIN SELECT RAISE(ABORT, 'compromiso inconsistente'); END");
            }
        } else {
            DB::statement('ALTER TABLE compromisos_presupuestarios DROP CHECK compromisos_m102_check');
            DB::statement("ALTER TABLE compromisos_presupuestarios ADD CONSTRAINT compromisos_m102_check CHECK ({$check})");
            DB::unprepared('DROP TRIGGER IF EXISTS compromisos_m102_inmutables');
        }

        $distinto = static fn (string $campo, bool $texto = false): string => '('.($texto
            ? $exacto("OLD.{$campo}").' <> '.$exacto("NEW.{$campo}") : "OLD.{$campo} <> NEW.{$campo}")
            ." OR (OLD.{$campo} IS NULL AND NEW.{$campo} IS NOT NULL) OR (OLD.{$campo} IS NOT NULL AND NEW.{$campo} IS NULL))";
        $viejo = $exacto('OLD.estado');
        $nuevo = $exacto('NEW.estado');
        $terminales = $permitirCumplido ? "'cumplido', 'liberado', 'cancelado'" : "'liberado', 'cancelado'";
        $destinos = $permitirCumplido ? "'activo', 'cumplido', 'liberado', 'cancelado'" : "'activo', 'liberado', 'cancelado'";
        $inmutable = 'NEW.importe_original <> OLD.importe_original OR NEW.operacion_id <> OLD.operacion_id OR NEW.presupuesto_id <> OLD.presupuesto_id'
            ." OR {$distinto('moneda_id')} OR {$distinto('responsable_id')} OR {$distinto('partida_presupuesto_id')} OR {$distinto('created_at')}"
            ." OR {$distinto('concepto', true)} OR {$distinto('referencia', true)} OR {$distinto('token_envio', true)} OR {$distinto('huella_envio', true)}"
            ." OR (OLD.codigo IS NOT NULL AND {$distinto('codigo', true)})"
            ." OR (OLD.contrato_id IS NOT NULL AND ({$distinto('contrato_id')} OR {$distinto('contrato_version')}))"
            ." OR (OLD.activado_at IS NOT NULL AND {$distinto('activado_at')})"
            .' OR (OLD.version_autorizada_id IS NOT NULL AND NEW.version_autorizada_id IS NULL)'
            ." OR ({$viejo} IN ({$terminales}))"
            ." OR ({$viejo} = 'propuesto' AND ({$nuevo} IS NULL OR {$nuevo} NOT IN ('propuesto', 'activo', 'cancelado')))"
            ." OR ({$viejo} = 'activo' AND ({$nuevo} IS NULL OR {$nuevo} NOT IN ({$destinos})))"
            ." OR (OLD.importe_vigente <> NEW.importe_vigente AND NOT (({$viejo} = 'activo' AND {$nuevo} = 'activo') OR {$nuevo} IN ('liberado', 'cancelado')))";
        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER compromisos_m102_inmutables BEFORE UPDATE ON compromisos_presupuestarios WHEN {$inmutable}"
                ." BEGIN SELECT RAISE(ABORT, 'el historial de compromisos no se modifica'); END");
        } else {
            DB::unprepared('CREATE TRIGGER compromisos_m102_inmutables BEFORE UPDATE ON compromisos_presupuestarios FOR EACH ROW'
                ." BEGIN IF {$inmutable} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'el historial de compromisos no se modifica'; END IF; END");
        }
    }
};
