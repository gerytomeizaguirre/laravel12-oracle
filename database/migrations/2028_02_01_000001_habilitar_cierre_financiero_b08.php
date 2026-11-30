<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * B-08 (D-05 §3.5 y §3.6): cierre financiero confirmado por un conciliador independiente.
 * - Añade la decisión (`confirmado_por_id`, `confirmado_at`, `token_decision`, `huella_decision`), la marca única del
 *   cierre confirmado de la orden (`cerrada_operacion_id`) y la justificación del «no aplica» que prepara el gestor.
 * - Estados: pendiente_autorizacion → desactualizado | retirado | confirmado | devuelto. Confirmado es definitivo e inmutable:
 *   la reapertura financiera y el ajuste poscierre (§3.7) no tienen mecanismo ratificado y no se habilitan.
 * - D-19: el conciliador independiente devuelve la solicitud con motivo obligatorio (devuelto, terminal, sin rechazo
 *   definitivo); el gestor puede presentar una nueva. Quien confirma o devuelve nunca es quien solicitó (también en la base).
 * - Una solicitud nace sobre una evaluación «conciliado» o, con justificación, sobre una «no aplica» de la misma orden.
 * Ampliación compatible: no modifica filas existentes. Sustituye los triggers/CHECK de M10.5 por su versión ampliada.
 */
return new class extends Migration
{
    // Incluye el de no borrado: en SQLite, añadir la clave foránea reconstruye la tabla y elimina sus triggers.
    private const TRIGGERS_M105 = ['cierres_financieros_m105_insert', 'cierres_financieros_m105_update',
        'cierres_financieros_m105_alta', 'cierres_financieros_m105_historia', 'cierres_financieros_m105_no_delete'];

    public function up(): void
    {
        Schema::table('cierres_financieros', function (Blueprint $table) {
            $table->text('justificacion_no_aplica')->nullable()->after('huella');
            $table->foreignId('confirmado_por_id')->nullable()->after('huella_retiro')->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmado_at')->nullable()->after('confirmado_por_id');
            $table->uuid('token_decision')->nullable()->unique()->after('confirmado_at');
            $table->char('huella_decision', 64)->nullable()->after('token_decision');
            $table->unsignedBigInteger('cerrada_operacion_id')->nullable()->unique()->after('huella_decision');
            $table->foreignId('devuelto_por_id')->nullable()->after('cerrada_operacion_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('devuelto_at')->nullable()->after('devuelto_por_id');
            $table->text('motivo_devolucion')->nullable()->after('devuelto_at');
            $table->uuid('token_devolucion')->nullable()->unique()->after('motivo_devolucion');
        });
        $this->restricciones(true);
    }

    /** Reversión con conservación: se niega si existe algún cierre confirmado o devuelto, o alguna solicitud «no aplica». */
    public function down(): void
    {
        if (DB::table('cierres_financieros')->where(fn ($q) => $q->whereNotNull('confirmado_por_id')
            ->orWhereNotNull('justificacion_no_aplica')->orWhereNotNull('devuelto_por_id')->orWhereIn('estado', ['confirmado', 'devuelto']))->exists()) {
            throw new RuntimeException('La reversión eliminaría cierres financieros confirmados o devueltos, o solicitudes «no aplica». Usa una migración correctiva hacia delante.');
        }
        // Primero se retiran las reglas que nombran las columnas nuevas; al final se recrean (SQLite reconstruye la tabla).
        foreach (self::TRIGGERS_M105 as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
        $mysql = in_array(DB::connection($this->getConnection())->getDriverName(), ['mysql', 'mariadb'], true);
        if ($mysql) {
            DB::statement('ALTER TABLE cierres_financieros DROP CHECK cierres_financieros_m105_check');
        }
        Schema::table('cierres_financieros', function (Blueprint $table) {
            $table->dropUnique(['token_decision']);
            $table->dropUnique(['cerrada_operacion_id']);
            $table->dropUnique(['token_devolucion']);
            $table->dropConstrainedForeignId('confirmado_por_id');
            $table->dropConstrainedForeignId('devuelto_por_id');
            $table->dropColumn(['justificacion_no_aplica', 'confirmado_at', 'token_decision', 'huella_decision', 'cerrada_operacion_id',
                'devuelto_at', 'motivo_devolucion', 'token_devolucion']);
        });
        if ($mysql) {
            DB::statement("ALTER TABLE cierres_financieros ADD CONSTRAINT cierres_financieros_m105_check CHECK (estado IN ('pendiente_autorizacion','desactualizado','retirado'))");
        }
        $this->restricciones(false);
    }

    private function restricciones(bool $b08): void
    {
        $driver = DB::connection($this->getConnection())->getDriverName();
        $mysql = in_array($driver, ['mysql', 'mariadb'], true);
        if (! $mysql && $driver !== 'sqlite') {
            throw new RuntimeException('Motor no soportado para el cierre financiero.');
        }
        // Comparación exacta de textos, como en M10.5 (E2.3D P6).
        $exacto = static fn (string $expr): string => $mysql ? "CAST({$expr} AS BINARY)" : $expr;
        [$viejo, $nuevo] = [$exacto('OLD.estado'), $exacto('NEW.estado')];
        $estados = $b08 ? "'pendiente_autorizacion','desactualizado','retirado','confirmado','devuelto'" : "'pendiente_autorizacion','desactualizado','retirado'";
        $check = "{$exacto('NEW.estado')} IN ({$estados})";
        if ($b08) {
            // Confirmado exige decisión completa y la marca única de su orden; devuelto, su devolución motivada. Ningún otro
            // estado lleva esos datos, y quien decide nunca es quien solicitó (D5, también en la base).
            $estado = $exacto('NEW.estado');
            $sinConfirmacion = 'NEW.confirmado_por_id IS NULL AND NEW.confirmado_at IS NULL AND NEW.token_decision IS NULL'
                .' AND NEW.huella_decision IS NULL AND NEW.cerrada_operacion_id IS NULL';
            $sinDevolucion = 'NEW.devuelto_por_id IS NULL AND NEW.devuelto_at IS NULL AND NEW.motivo_devolucion IS NULL AND NEW.token_devolucion IS NULL';
            $check .= " AND (({$estado} = 'confirmado' AND NEW.confirmado_por_id IS NOT NULL AND NEW.confirmado_at IS NOT NULL"
                .' AND NEW.token_decision IS NOT NULL AND NEW.huella_decision IS NOT NULL AND NEW.cerrada_operacion_id = NEW.operacion_id'
                ." AND NEW.confirmado_por_id <> NEW.solicitado_por_id AND {$sinDevolucion})"
                ." OR ({$estado} = 'devuelto' AND NEW.devuelto_por_id IS NOT NULL AND NEW.devuelto_at IS NOT NULL"
                .' AND NEW.motivo_devolucion IS NOT NULL AND NEW.token_devolucion IS NOT NULL'
                ." AND NEW.devuelto_por_id <> NEW.solicitado_por_id AND {$sinConfirmacion})"
                ." OR ({$estado} NOT IN ('confirmado', 'devuelto') AND {$sinConfirmacion} AND {$sinDevolucion}))";
        }

        foreach (self::TRIGGERS_M105 as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
        if ($driver === 'sqlite') {
            foreach (['INSERT', 'UPDATE'] as $evento) {
                DB::unprepared('CREATE TRIGGER cierres_financieros_m105_'.strtolower($evento)." BEFORE {$evento} ON cierres_financieros"
                    ." WHEN NOT ({$check}) BEGIN SELECT RAISE(ABORT, 'cierre financiero inconsistente'); END");
            }
        } else {
            DB::statement('ALTER TABLE cierres_financieros DROP CHECK cierres_financieros_m105_check');
            DB::statement('ALTER TABLE cierres_financieros ADD CONSTRAINT cierres_financieros_m105_check CHECK ('.str_replace('NEW.', '', $check).')');
        }

        $resultadoFoto = "(SELECT {$exacto('c.resultado')} FROM conciliaciones_financieras c WHERE c.id = NEW.conciliacion_financiera_id)";
        $alta = "{$nuevo} <> 'pendiente_autorizacion'"
            .' OR NEW.abierta_operacion_id IS NULL OR NEW.abierta_operacion_id <> NEW.operacion_id'
            .' OR (SELECT c.operacion_id FROM conciliaciones_financieras c WHERE c.id = NEW.conciliacion_financiera_id) <> NEW.operacion_id'
            .($b08
                ? " OR NOT (({$resultadoFoto} = 'conciliado' AND NEW.justificacion_no_aplica IS NULL)"
                    ." OR ({$resultadoFoto} = 'no_aplica' AND NEW.justificacion_no_aplica IS NOT NULL))"
                : " OR {$resultadoFoto} <> 'conciliado'");
        $distinto = static fn (string $campo): string => "({$exacto("OLD.{$campo}")} <> {$exacto("NEW.{$campo}")}"
            ." OR (OLD.{$campo} IS NULL AND NEW.{$campo} IS NOT NULL) OR (OLD.{$campo} IS NOT NULL AND NEW.{$campo} IS NULL))";
        $historia = "{$viejo} <> 'pendiente_autorizacion'"
            .' OR NEW.operacion_id <> OLD.operacion_id OR NEW.conciliacion_financiera_id <> OLD.conciliacion_financiera_id'
            ." OR {$exacto('NEW.huella')} <> {$exacto('OLD.huella')} OR {$exacto('NEW.token_envio')} <> {$exacto('OLD.token_envio')}"
            .' OR NEW.solicitado_por_id <> OLD.solicitado_por_id'
            ." OR (OLD.codigo IS NOT NULL AND (NEW.codigo IS NULL OR {$exacto('NEW.codigo')} <> {$exacto('OLD.codigo')}))"
            ." OR ({$nuevo} = 'pendiente_autorizacion' AND (NEW.abierta_operacion_id IS NULL OR NEW.abierta_operacion_id <> NEW.operacion_id))"
            ." OR ({$nuevo} <> 'pendiente_autorizacion' AND NEW.abierta_operacion_id IS NOT NULL)"
            .($b08 ? " OR {$distinto('justificacion_no_aplica')}" : '');
        $reglas = [
            ['cierres_financieros_m105_alta', 'BEFORE INSERT ON cierres_financieros', $alta, 'solicitud de cierre inconsistente'],
            ['cierres_financieros_m105_historia', 'BEFORE UPDATE ON cierres_financieros', $historia, 'solicitud de cierre inmutable'],
            ['cierres_financieros_m105_no_delete', 'BEFORE DELETE ON cierres_financieros', '1 = 1', 'historial financiero protegido'],
        ];
        foreach ($reglas as [$nombre, $momento, $condicion, $mensaje]) {
            if ($driver === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$nombre} {$momento} WHEN {$condicion} BEGIN SELECT RAISE(ABORT, '{$mensaje}'); END");
            } else {
                DB::unprepared("CREATE TRIGGER {$nombre} {$momento} FOR EACH ROW BEGIN IF {$condicion} THEN "
                    ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$mensaje}'; END IF; END");
            }
        }
    }
};
