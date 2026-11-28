<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gastos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 24)->nullable()->unique();
            $table->foreignId('operacion_id')->constrained('operaciones')->restrictOnDelete();
            $table->foreignId('presupuesto_id')->constrained('presupuestos')->restrictOnDelete();
            $table->foreignId('compromiso_presupuestario_id')->nullable()->constrained('compromisos_presupuestarios')->restrictOnDelete();
            $table->foreignId('partida_presupuesto_id')->nullable()->constrained('partidas_presupuesto')->restrictOnDelete();
            $table->foreignId('contrato_id')->nullable()->constrained('contratos')->restrictOnDelete();
            $table->foreignId('moneda_id')->constrained('monedas')->restrictOnDelete();
            $table->string('concepto', 200);
            $table->text('descripcion')->nullable();
            $table->date('fecha_incurrido');
            $table->decimal('importe', 15, 2);
            $table->string('estado', 20)->default('borrador');
            $table->unsignedInteger('version')->default(1);
            $table->uuid('token_envio')->unique();
            $table->char('huella_envio', 64);
            $table->uuid('token_ultima_edicion')->nullable()->unique();
            $table->char('huella_ultima_edicion', 64)->nullable();
            $table->foreignId('editado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('confirmado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmado_at')->nullable();
            $table->foreignId('anulado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('anulado_at')->nullable();
            $table->text('motivo_anulacion')->nullable();
            $table->foreignId('corrige_gasto_id')->nullable()->unique()->constrained('gastos')->restrictOnDelete();
            $table->timestamps();
            $table->index(['operacion_id', 'estado', 'fecha_incurrido']);
            $table->index(['compromiso_presupuestario_id', 'estado']);
            $table->index(['contrato_id', 'estado']);
        });
        Schema::create('comprobantes_gasto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gasto_id')->constrained('gastos')->restrictOnDelete();
            $table->uuid('token_envio')->unique();
            $table->string('tipo', 30);
            $table->string('nombre_original', 255);
            $table->string('ruta', 255)->unique();
            $table->string('mime', 100);
            $table->unsignedBigInteger('tamano');
            $table->char('sha256', 64);
            $table->foreignId('registrado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['gasto_id', 'id']);
        });
        Schema::create('movimientos_gasto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gasto_id')->constrained('gastos')->restrictOnDelete();
            $table->string('tipo', 20);
            $table->uuid('token_envio')->unique();
            $table->char('huella', 64);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['gasto_id', 'tipo']);
        });
        $driver = DB::getDriverName();
        // E2.3D (P6): comparación exacta de textos. SQLite ya compara bytes (colación BINARY); en MySQL/MariaDB las
        // columnas usan utf8mb4_unicode_ci, que iguala mayúsculas, tildes, formas NFC/NFD y espacios finales. CAST …
        // AS BINARY compara bytes sin colación ni relleno. En SQLite no se usa: CAST AS BINARY daría afinidad NUMERIC.
        $mysql = in_array($driver, ['mysql', 'mariadb'], true);
        $exacto = static fn (string $expr): string => $mysql ? "CAST({$expr} AS BINARY)" : $expr;
        foreach (['gastos' => "NEW.importe > 0 AND NEW.version >= 1 AND {$exacto('NEW.estado')} IN ('borrador','confirmado','anulado')",
            'movimientos_gasto' => "{$exacto('NEW.tipo')} IN ('confirmacion','anulacion')"] as $tabla => $regla) {
            if ($driver === 'sqlite') {
                foreach (['INSERT', 'UPDATE'] as $evento) {
                    DB::unprepared("CREATE TRIGGER {$tabla}_m103_".strtolower($evento)." BEFORE {$evento} ON {$tabla} WHEN NOT ({$regla}) BEGIN SELECT RAISE(ABORT, 'gasto inconsistente'); END");
                }
            } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$tabla}_m103_check CHECK (".str_replace('NEW.', '', $regla).')');
            }
        }
        // Inmutabilidad (estados y campos textuales comparados de forma exacta): fuera de «borrador» solo cambia estado (confirmado → anulado) y los datos de anulación, una vez.
        // Transiciones válidas: borrador → borrador | confirmado; confirmado → confirmado | anulado; anulado es definitivo.
        // Comparación segura ante NULL (<=> / IS NOT); los campos textuales protegidos, además, exactos en MySQL.
        $textos = ['codigo', 'concepto', 'descripcion', 'token_envio', 'huella_envio', 'motivo_anulacion'];
        $distinto = static function (string $c) use ($mysql, $exacto, $textos): string {
            [$nuevo, $viejo] = in_array($c, $textos, true) ? [$exacto("NEW.{$c}"), $exacto("OLD.{$c}")] : ["NEW.{$c}", "OLD.{$c}"];

            return $mysql ? "NOT ({$nuevo} <=> {$viejo})" : "{$nuevo} IS NOT {$viejo}";
        };
        [$viejo, $nuevo] = [$exacto('OLD.estado'), $exacto('NEW.estado')];
        $fijos = ['codigo', 'importe', 'operacion_id', 'presupuesto_id', 'compromiso_presupuestario_id', 'partida_presupuesto_id', 'contrato_id',
            'moneda_id', 'concepto', 'descripcion', 'fecha_incurrido', 'token_envio', 'huella_envio', 'creado_por_id', 'corrige_gasto_id',
            'confirmado_por_id', 'confirmado_at'];
        $anulacion = ['anulado_por_id', 'anulado_at', 'motivo_anulacion'];
        $reglas = [
            ['gastos_m103_historia', 'BEFORE UPDATE ON gastos', "({$viejo} <> 'borrador' AND ("
                .implode(' OR ', array_map($distinto, $fijos))
                ." OR ({$viejo} = 'anulado' AND (".implode(' OR ', array_map($distinto, $anulacion)).'))'
                ." OR {$nuevo} NOT IN ('anulado', {$viejo})))"
                ." OR ({$viejo} = 'borrador' AND {$nuevo} NOT IN ('borrador', 'confirmado'))"],
            ['gastos_m103_no_delete', 'BEFORE DELETE ON gastos', '1 = 1'],
            ['comprobantes_gasto_m103_no_delete', 'BEFORE DELETE ON comprobantes_gasto', '1 = 1'],
            ['movimientos_gasto_m103_no_delete', 'BEFORE DELETE ON movimientos_gasto', '1 = 1'],
            ['comprobantes_gasto_m103_no_update', 'BEFORE UPDATE ON comprobantes_gasto', '1 = 1'],
            ['movimientos_gasto_m103_no_update', 'BEFORE UPDATE ON movimientos_gasto', '1 = 1'],
        ];
        foreach ($reglas as [$nombre, $momento, $condicion]) {
            $mensaje = $nombre === 'gastos_m103_historia' ? 'gasto confirmado inmutable' : 'historial economico protegido';
            if ($driver === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$nombre} {$momento} WHEN {$condicion} BEGIN SELECT RAISE(ABORT, '{$mensaje}'); END");
            } elseif ($mysql) {
                DB::unprepared("CREATE TRIGGER {$nombre} {$momento} FOR EACH ROW BEGIN IF {$condicion} THEN "
                    ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$mensaje}'; END IF; END");
            }
        }
    }

    /** Reversión con conservación: solo con las tablas vacías (gastos, comprobantes y movimientos). */
    public function down(): void
    {
        foreach (['gastos', 'comprobantes_gasto', 'movimientos_gasto'] as $tabla) {
            if (Schema::hasTable($tabla) && DB::table($tabla)->exists()) {
                throw new RuntimeException('La reversión eliminaría gastos históricos o sus comprobantes. Usa una migración correctiva hacia delante.');
            }
        }
        $driver = DB::getDriverName();
        if ($driver === 'sqlite' || in_array($driver, ['mysql', 'mariadb'], true)) {
            foreach (['gastos_m103_insert', 'gastos_m103_update', 'movimientos_gasto_m103_insert', 'movimientos_gasto_m103_update',
                'gastos_m103_historia', 'gastos_m103_no_delete', 'comprobantes_gasto_m103_no_delete', 'movimientos_gasto_m103_no_delete',
                'comprobantes_gasto_m103_no_update', 'movimientos_gasto_m103_no_update'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        }
        Schema::dropIfExists('movimientos_gasto');
        Schema::dropIfExists('comprobantes_gasto');
        Schema::dropIfExists('gastos');
    }
};
