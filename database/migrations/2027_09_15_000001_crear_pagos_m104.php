<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M10.4 (RF-083, RF-068): pagos sobre gastos confirmados. Aditiva: no modifica datos de presupuestos, compromisos,
 * gastos ni contratos; solo añade un trigger que impide anular un gasto con pagos registrados.
 */
return new class extends Migration
{
    private const TRIGGERS = ['pagos_m104_insert', 'pagos_m104_update', 'movimientos_pago_m104_insert', 'movimientos_pago_m104_update',
        'pagos_m104_alta', 'pagos_m104_historia', 'pagos_m104_saldo', 'pagos_m104_gasto_confirmado', 'gastos_m104_con_pagos',
        'pagos_m104_no_delete', 'comprobantes_pago_m104_no_delete', 'movimientos_pago_m104_no_delete',
        'comprobantes_pago_m104_no_update', 'movimientos_pago_m104_no_update'];

    public function up(): void
    {
        Schema::create('pagos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 24)->nullable()->unique();
            $table->foreignId('operacion_id')->constrained('operaciones')->restrictOnDelete();
            $table->foreignId('presupuesto_id')->constrained('presupuestos')->restrictOnDelete();
            $table->foreignId('gasto_id')->constrained('gastos')->restrictOnDelete();
            $table->foreignId('compromiso_presupuestario_id')->nullable()->constrained('compromisos_presupuestarios')->restrictOnDelete();
            $table->foreignId('contrato_id')->nullable()->constrained('contratos')->restrictOnDelete();
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->restrictOnDelete();
            $table->foreignId('moneda_id')->constrained('monedas')->restrictOnDelete();
            $table->decimal('importe', 15, 2);
            $table->date('fecha_pago');
            $table->string('metodo', 20);
            $table->string('referencia', 60)->nullable();
            // Huella del desembolso (método + moneda + referencia normalizada + beneficiario o, sin él, la orden); solo al registrar.
            $table->char('huella_referencia', 64)->nullable()->unique();
            $table->text('observacion')->nullable();
            $table->string('estado', 20)->default('borrador');
            $table->unsignedInteger('version')->default(1);
            $table->uuid('token_envio')->unique();
            $table->char('huella_envio', 64);
            $table->uuid('token_ultima_edicion')->nullable()->unique();
            $table->char('huella_ultima_edicion', 64)->nullable();
            $table->foreignId('editado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('registrado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('registrado_at')->nullable();
            $table->foreignId('cancelado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelado_at')->nullable();
            $table->string('motivo_cancelacion', 500)->nullable();
            $table->timestamps();
            $table->index(['gasto_id', 'estado']);
            $table->index(['operacion_id', 'estado', 'fecha_pago']);
            $table->index(['contrato_id', 'estado']);
        });
        Schema::create('comprobantes_pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pago_id')->constrained('pagos')->restrictOnDelete();
            $table->uuid('token_envio')->unique();
            $table->string('tipo', 30);
            $table->string('nombre_original', 255);
            $table->string('ruta', 255)->unique();
            $table->string('mime', 100);
            $table->unsignedBigInteger('tamano');
            $table->char('sha256', 64);
            $table->foreignId('registrado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['pago_id', 'id']);
            $table->index('sha256');
        });
        Schema::create('movimientos_pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pago_id')->constrained('pagos')->restrictOnDelete();
            $table->string('tipo', 20);
            $table->uuid('token_envio')->nullable()->unique();
            $table->char('huella', 64);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['pago_id', 'tipo']);
        });

        $driver = DB::getDriverName();
        $mysql = in_array($driver, ['mysql', 'mariadb'], true);
        // E2.3D (P6): comparación exacta de textos. SQLite ya compara bytes (colación BINARY); en MySQL/MariaDB las
        // columnas usan utf8mb4_unicode_ci, que iguala mayúsculas, tildes, formas NFC/NFD y espacios finales. CAST …
        // AS BINARY compara bytes sin colación ni relleno. En SQLite no se usa: CAST AS BINARY daría afinidad NUMERIC.
        $exacto = static fn (string $expr): string => $mysql ? "CAST({$expr} AS BINARY)" : $expr;
        $checks = [
            'pagos' => "NEW.importe > 0 AND NEW.version >= 1 AND {$exacto('NEW.estado')} IN ('borrador','registrado','cancelado')"
                ." AND {$exacto('NEW.metodo')} IN ('transferencia','cheque','efectivo','otro')",
            'movimientos_pago' => "{$exacto('NEW.tipo')} IN ('registro','cancelacion')",
        ];
        foreach ($checks as $tabla => $regla) {
            if ($driver === 'sqlite') {
                foreach (['INSERT', 'UPDATE'] as $evento) {
                    DB::unprepared("CREATE TRIGGER {$tabla}_m104_".strtolower($evento)." BEFORE {$evento} ON {$tabla} WHEN NOT ({$regla}) BEGIN SELECT RAISE(ABORT, 'pago inconsistente'); END");
                }
            } elseif ($mysql) {
                DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$tabla}_m104_check CHECK (".str_replace('NEW.', '', $regla).')');
            }
        }

        // Transiciones: borrador → borrador | registrado | cancelado; registrado y cancelado son definitivos e inmutables.
        // Saldo: Σ pagos registrados del gasto (en centavos enteros, exacto en ambos motores) ≤ importe del gasto confirmado.
        $centavos = fn (string $expr) => $mysql ? "ROUND({$expr} * 100)" : "CAST(ROUND({$expr} * 100) AS INTEGER)";
        $sumaRegistrados = 'COALESCE((SELECT SUM('.$centavos('p.importe').") FROM pagos p WHERE p.gasto_id = NEW.gasto_id AND p.estado = 'registrado' AND p.id <> NEW.id), 0)";
        $reglas = [
            ['pagos_m104_alta', 'BEFORE INSERT ON pagos', "NEW.estado <> 'borrador' OR NEW.registrado_por_id IS NOT NULL OR NEW.huella_referencia IS NOT NULL"],
            // Estado y token comparados de forma exacta (E2.3D P6): un token no cambia ni siquiera de mayúsculas.
            ['pagos_m104_historia', 'BEFORE UPDATE ON pagos', "{$exacto('OLD.estado')} <> 'borrador' OR {$exacto('NEW.estado')} NOT IN ('borrador','registrado','cancelado')"
                .' OR NEW.operacion_id <> OLD.operacion_id OR NEW.presupuesto_id <> OLD.presupuesto_id OR NEW.gasto_id <> OLD.gasto_id'
                ." OR {$exacto('NEW.token_envio')} <> {$exacto('OLD.token_envio')} OR NEW.creado_por_id <> OLD.creado_por_id"],
            ['pagos_m104_saldo', 'BEFORE UPDATE ON pagos', "NEW.estado = 'registrado' AND OLD.estado <> 'registrado' AND "
                .$sumaRegistrados.' + '.$centavos('NEW.importe').' > (SELECT '.$centavos('g.importe').' FROM gastos g WHERE g.id = NEW.gasto_id)'],
            ['pagos_m104_gasto_confirmado', 'BEFORE UPDATE ON pagos', "NEW.estado = 'registrado' AND OLD.estado <> 'registrado' AND "
                ."(SELECT g.estado FROM gastos g WHERE g.id = NEW.gasto_id) <> 'confirmado'"],
            ['gastos_m104_con_pagos', 'BEFORE UPDATE ON gastos', "NEW.estado <> OLD.estado AND OLD.estado = 'confirmado' AND "
                ."EXISTS (SELECT 1 FROM pagos p WHERE p.gasto_id = NEW.id AND p.estado = 'registrado')"],
            ['pagos_m104_no_delete', 'BEFORE DELETE ON pagos', '1 = 1'],
            ['comprobantes_pago_m104_no_delete', 'BEFORE DELETE ON comprobantes_pago', '1 = 1'],
            ['movimientos_pago_m104_no_delete', 'BEFORE DELETE ON movimientos_pago', '1 = 1'],
            ['comprobantes_pago_m104_no_update', 'BEFORE UPDATE ON comprobantes_pago', '1 = 1'],
            ['movimientos_pago_m104_no_update', 'BEFORE UPDATE ON movimientos_pago', '1 = 1'],
        ];
        $mensajes = ['pagos_m104_alta' => 'pago nuevo debe ser borrador', 'pagos_m104_historia' => 'pago registrado inmutable', 'pagos_m104_saldo' => 'pago excede el saldo del gasto',
            'pagos_m104_gasto_confirmado' => 'pago sin gasto confirmado', 'gastos_m104_con_pagos' => 'gasto con pagos registrados'];
        foreach ($reglas as [$nombre, $momento, $condicion]) {
            $mensaje = $mensajes[$nombre] ?? 'historial de pagos protegido';
            if ($driver === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$nombre} {$momento} WHEN {$condicion} BEGIN SELECT RAISE(ABORT, '{$mensaje}'); END");
            } elseif ($mysql) {
                DB::unprepared("CREATE TRIGGER {$nombre} {$momento} FOR EACH ROW BEGIN IF {$condicion} THEN "
                    ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$mensaje}'; END IF; END");
            }
        }
    }

    /** Reversión con conservación: solo con pagos, comprobantes y movimientos vacíos. */
    public function down(): void
    {
        foreach (['pagos', 'comprobantes_pago', 'movimientos_pago'] as $tabla) {
            if (Schema::hasTable($tabla) && DB::table($tabla)->exists()) {
                throw new RuntimeException('La reversión eliminaría pagos históricos o sus comprobantes. Usa una migración correctiva hacia delante.');
            }
        }
        $driver = DB::getDriverName();
        if ($driver === 'sqlite' || in_array($driver, ['mysql', 'mariadb'], true)) {
            foreach (self::TRIGGERS as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        }
        Schema::dropIfExists('movimientos_pago');
        Schema::dropIfExists('comprobantes_pago');
        Schema::dropIfExists('pagos');
    }
};
