<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M10.5 (RF-084, RF-086, UX-48): conciliación económica y solicitud de cierre financiero. Aditiva: no modifica
 * presupuestos, compromisos, gastos, pagos ni contratos.
 * - conciliaciones_financieras: fotografía inmutable de cada evaluación (importes, comprobaciones y huella).
 * - cierres_financieros: solicitud de revisión del cierre sobre una evaluación «conciliado». Estados admitidos:
 *   pendiente_autorizacion → desactualizado | retirado. No existe un estado «cerrado»: la facultad institucional de
 *   confirmación no está definida (D-04/D-05) y la base de datos lo rechaza hasta que una migración posterior lo habilite.
 *   abierta_operacion_id (único) garantiza a lo sumo una solicitud pendiente por orden.
 */
return new class extends Migration
{
    private const TRIGGERS = ['conciliaciones_financieras_m105_insert', 'cierres_financieros_m105_insert', 'cierres_financieros_m105_update',
        'cierres_financieros_m105_alta', 'cierres_financieros_m105_historia', 'conciliaciones_financieras_m105_no_update',
        'conciliaciones_financieras_m105_no_delete', 'cierres_financieros_m105_no_delete'];

    public function up(): void
    {
        Schema::create('conciliaciones_financieras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operacion_id')->constrained('operaciones')->restrictOnDelete();
            $table->foreignId('presupuesto_id')->nullable()->constrained('presupuestos')->restrictOnDelete();
            $table->foreignId('moneda_id')->nullable()->constrained('monedas')->restrictOnDelete();
            $table->foreignId('version_autorizada_id')->nullable()->constrained('versiones_presupuesto')->restrictOnDelete();
            $table->string('resultado', 30);
            $table->decimal('autorizado', 15, 2)->nullable();
            $table->decimal('comprometido', 15, 2);
            $table->decimal('gastado', 15, 2);
            $table->decimal('pagado', 15, 2);
            $table->decimal('pendiente_pago', 15, 2);
            $table->decimal('remanente_compromisos', 15, 2);
            $table->decimal('desviacion', 16, 2)->nullable();
            $table->decimal('desviacion_pct', 14, 2)->nullable();
            $table->text('comprobaciones');
            $table->char('huella', 64);
            $table->uuid('token_envio')->unique();
            $table->char('huella_envio', 64);
            $table->foreignId('evaluado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['operacion_id', 'id']);
        });
        Schema::create('cierres_financieros', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 24)->nullable()->unique();
            $table->foreignId('operacion_id')->constrained('operaciones')->restrictOnDelete();
            $table->foreignId('conciliacion_financiera_id')->unique()->constrained('conciliaciones_financieras')->restrictOnDelete();
            $table->unsignedBigInteger('abierta_operacion_id')->nullable()->unique();
            $table->string('estado', 30);
            $table->char('huella', 64);
            $table->uuid('token_envio')->unique();
            $table->foreignId('solicitado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('solicitado_at');
            $table->foreignId('conciliacion_posterior_id')->nullable()->constrained('conciliaciones_financieras')->restrictOnDelete();
            $table->timestamp('desactualizado_at')->nullable();
            $table->foreignId('retirado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('retirado_at')->nullable();
            $table->uuid('token_retiro')->nullable()->unique();
            $table->char('huella_retiro', 64)->nullable();
            $table->timestamps();
            $table->index(['operacion_id', 'id']);
        });

        $driver = DB::getDriverName();
        $mysql = in_array($driver, ['mysql', 'mariadb'], true);
        // E2.3D (P6): comparación exacta de textos. SQLite ya compara bytes (colación BINARY); en MySQL/MariaDB las
        // columnas usan utf8mb4_unicode_ci, que iguala mayúsculas, tildes, formas NFC/NFD y espacios finales. CAST …
        // AS BINARY compara bytes sin colación ni relleno. En SQLite no se usa: CAST AS BINARY daría afinidad NUMERIC.
        $exacto = static fn (string $expr): string => $mysql ? "CAST({$expr} AS BINARY)" : $expr;
        $checks = [
            'conciliaciones_financieras' => "{$exacto('NEW.resultado')} IN ('no_aplica','pendiente_conciliacion','bloqueado','conciliado')"
                .' AND NEW.comprometido >= 0 AND NEW.gastado >= 0 AND NEW.pagado >= 0 AND NEW.pendiente_pago >= 0 AND NEW.remanente_compromisos >= 0',
            'cierres_financieros' => "{$exacto('NEW.estado')} IN ('pendiente_autorizacion','desactualizado','retirado')",
        ];
        [$viejo, $nuevo] = [$exacto('OLD.estado'), $exacto('NEW.estado')];
        foreach ($checks as $tabla => $regla) {
            if ($driver === 'sqlite') {
                foreach (['INSERT', 'UPDATE'] as $evento) {
                    if ($tabla === 'conciliaciones_financieras' && $evento === 'UPDATE') {
                        continue;
                    }
                    DB::unprepared("CREATE TRIGGER {$tabla}_m105_".strtolower($evento)." BEFORE {$evento} ON {$tabla} WHEN NOT ({$regla}) BEGIN SELECT RAISE(ABORT, 'cierre financiero inconsistente'); END");
                }
            } elseif ($mysql) {
                DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$tabla}_m105_check CHECK (".str_replace('NEW.', '', $regla).')');
            }
        }

        // Estados, resultado, huella, token y código comparados de forma exacta (E2.3D P6).
        $reglas = [
            // Una solicitud nace pendiente, abierta para su orden y sobre una evaluación «conciliado» de la misma orden.
            ['cierres_financieros_m105_alta', 'BEFORE INSERT ON cierres_financieros', "{$nuevo} <> 'pendiente_autorizacion'"
                .' OR NEW.abierta_operacion_id IS NULL OR NEW.abierta_operacion_id <> NEW.operacion_id'
                .' OR (SELECT c.operacion_id FROM conciliaciones_financieras c WHERE c.id = NEW.conciliacion_financiera_id) <> NEW.operacion_id'
                ." OR (SELECT {$exacto('c.resultado')} FROM conciliaciones_financieras c WHERE c.id = NEW.conciliacion_financiera_id) <> 'conciliado'"],
            // Solo una solicitud pendiente cambia; desactualizada y retirada son definitivas. Identidad e instantáneas inmutables.
            ['cierres_financieros_m105_historia', 'BEFORE UPDATE ON cierres_financieros', "{$viejo} <> 'pendiente_autorizacion'"
                .' OR NEW.operacion_id <> OLD.operacion_id OR NEW.conciliacion_financiera_id <> OLD.conciliacion_financiera_id'
                ." OR {$exacto('NEW.huella')} <> {$exacto('OLD.huella')} OR {$exacto('NEW.token_envio')} <> {$exacto('OLD.token_envio')}"
                .' OR NEW.solicitado_por_id <> OLD.solicitado_por_id'
                ." OR (OLD.codigo IS NOT NULL AND (NEW.codigo IS NULL OR {$exacto('NEW.codigo')} <> {$exacto('OLD.codigo')}))"
                ." OR ({$nuevo} = 'pendiente_autorizacion' AND (NEW.abierta_operacion_id IS NULL OR NEW.abierta_operacion_id <> NEW.operacion_id))"
                ." OR ({$nuevo} <> 'pendiente_autorizacion' AND NEW.abierta_operacion_id IS NOT NULL)"],
            ['conciliaciones_financieras_m105_no_update', 'BEFORE UPDATE ON conciliaciones_financieras', '1 = 1'],
            ['conciliaciones_financieras_m105_no_delete', 'BEFORE DELETE ON conciliaciones_financieras', '1 = 1'],
            ['cierres_financieros_m105_no_delete', 'BEFORE DELETE ON cierres_financieros', '1 = 1'],
        ];
        $mensajes = ['cierres_financieros_m105_alta' => 'solicitud de cierre inconsistente', 'cierres_financieros_m105_historia' => 'solicitud de cierre inmutable'];
        foreach ($reglas as [$nombre, $momento, $condicion]) {
            $mensaje = $mensajes[$nombre] ?? 'historial financiero protegido';
            if ($driver === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$nombre} {$momento} WHEN {$condicion} BEGIN SELECT RAISE(ABORT, '{$mensaje}'); END");
            } elseif ($mysql) {
                DB::unprepared("CREATE TRIGGER {$nombre} {$momento} FOR EACH ROW BEGIN IF {$condicion} THEN "
                    ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$mensaje}'; END IF; END");
            }
        }
    }

    /** Reversión con conservación: solo sin evaluaciones ni solicitudes registradas. */
    public function down(): void
    {
        foreach (['conciliaciones_financieras', 'cierres_financieros'] as $tabla) {
            if (Schema::hasTable($tabla) && DB::table($tabla)->exists()) {
                throw new RuntimeException('La reversión eliminaría conciliaciones o solicitudes de cierre históricas. Usa una migración correctiva hacia delante.');
            }
        }
        $driver = DB::getDriverName();
        if ($driver === 'sqlite' || in_array($driver, ['mysql', 'mariadb'], true)) {
            foreach (self::TRIGGERS as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        }
        Schema::dropIfExists('cierres_financieros');
        Schema::dropIfExists('conciliaciones_financieras');
    }
};
