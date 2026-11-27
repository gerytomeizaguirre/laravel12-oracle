<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M10.2 (RF-081): compromisos económicos de una orden, limitados por la versión presupuestaria aprobada.
 *
 * - compromisos_presupuestarios: obligación con importe original inmutable e importe vigente (estado actual). Solo los
 *   «activo» consumen disponibilidad. Contrato M8 opcional (con la versión contractual vigente al vincularlo).
 * - movimientos_compromiso: historial inmutable (creación, activación, incremento, reducción, liberación,
 *   cancelación y vínculo contractual) con el importe resultante y la versión autorizada aplicada.
 * Solo crea tablas; no genera compromisos para contratos existentes.
 */
return new class extends Migration
{
    private const COMPROMISO = "{n}importe_original > 0 AND {n}importe_vigente >= 0 AND {n}estado IN ('propuesto', 'activo', 'liberado', 'cancelado')"
        ." AND ({n}estado NOT IN ('liberado', 'cancelado') OR {n}importe_vigente = 0) AND ({n}estado <> 'propuesto' OR {n}importe_vigente = {n}importe_original)"
        ." AND ({n}estado <> 'activo' OR {n}importe_vigente > 0)";

    private const MOVIMIENTO = "{n}importe >= 0 AND {n}importe_resultante >= 0 AND {n}tipo IN ('creacion', 'activacion', 'incremento', 'reduccion', 'liberacion', 'cancelacion', 'vinculo_contrato')";

    public function up(): void
    {
        Schema::create('compromisos_presupuestarios', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('operacion_id')->constrained('operaciones')->restrictOnDelete();
            $table->foreignId('presupuesto_id')->constrained('presupuestos')->restrictOnDelete();
            $table->foreignId('partida_presupuesto_id')->nullable()->constrained('partidas_presupuesto')->restrictOnDelete();
            $table->foreignId('contrato_id')->nullable()->constrained('contratos')->restrictOnDelete();
            $table->unsignedInteger('contrato_version')->nullable();
            $table->string('concepto', 200);
            $table->string('referencia', 100)->nullable();
            $table->foreignId('moneda_id')->constrained('monedas')->restrictOnDelete();
            $table->decimal('importe_original', 15, 2);
            $table->decimal('importe_vigente', 15, 2);
            $table->string('estado', 20);
            $table->foreignId('responsable_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('version_autorizada_id')->nullable()->constrained('versiones_presupuesto')->restrictOnDelete();
            $table->uuid('token_envio')->unique();
            $table->char('huella_envio', 64);
            $table->timestamp('activado_at')->nullable();
            $table->timestamp('cerrado_at')->nullable();
            $table->foreignId('cerrado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('motivo_cierre')->nullable();
            $table->timestamps();

            $table->index(['presupuesto_id', 'estado']);
            $table->index(['contrato_id', 'estado']);
            $table->index(['operacion_id', 'estado']);
        });

        Schema::create('movimientos_compromiso', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compromiso_presupuestario_id')->constrained('compromisos_presupuestarios')->restrictOnDelete();
            $table->string('tipo', 20);
            $table->decimal('importe', 15, 2);
            $table->decimal('importe_resultante', 15, 2);
            $table->foreignId('version_presupuesto_id')->nullable()->constrained('versiones_presupuesto')->restrictOnDelete();
            $table->text('motivo')->nullable();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('token_envio')->nullable()->unique();
            $table->char('huella', 64)->nullable();
            $table->timestamp('created_at');

            $table->index(['compromiso_presupuestario_id', 'id']);
        });

        $driver = DB::connection($this->getConnection())->getDriverName();
        foreach (['compromisos_presupuestarios' => ['compromisos_m102', self::COMPROMISO], 'movimientos_compromiso' => ['movimientos_m102', self::MOVIMIENTO]] as $tabla => [$nombre, $condicion]) {
            if ($driver === 'sqlite') {
                foreach (['INSERT', 'UPDATE'] as $evento) {
                    DB::unprepared("CREATE TRIGGER {$nombre}_".strtolower($evento)." BEFORE {$evento} ON {$tabla}
                        WHEN NOT (".str_replace('{n}', 'NEW.', $condicion).") BEGIN SELECT RAISE(ABORT, 'compromiso inconsistente'); END");
                }
            } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$nombre}_check CHECK (".str_replace('{n}', '', $condicion).')');
            }
        }

        // Inmutabilidad: importe original, orden y presupuesto no cambian; liberado y cancelado son definitivos; las
        // transiciones válidas son propuesto → activo | cancelado y activo → activo | liberado | cancelado. Ni
        // compromisos ni movimientos se borran; los movimientos tampoco se editan.
        $reglas = [
            ['compromisos_m102_inmutables', 'BEFORE UPDATE ON compromisos_presupuestarios',
                'NEW.importe_original <> OLD.importe_original OR NEW.operacion_id <> OLD.operacion_id OR NEW.presupuesto_id <> OLD.presupuesto_id'
                ." OR OLD.estado IN ('liberado', 'cancelado')"
                ." OR (OLD.estado = 'propuesto' AND NEW.estado NOT IN ('propuesto', 'activo', 'cancelado'))"
                ." OR (OLD.estado = 'activo' AND NEW.estado NOT IN ('activo', 'liberado', 'cancelado'))"],
            ['compromisos_m102_sin_borrado', 'BEFORE DELETE ON compromisos_presupuestarios', '1 = 1'],
            ['movimientos_m102_sin_edicion', 'BEFORE UPDATE ON movimientos_compromiso', '1 = 1'],
            ['movimientos_m102_sin_borrado', 'BEFORE DELETE ON movimientos_compromiso', '1 = 1'],
        ];
        foreach ($reglas as [$nombre, $momento, $condicion]) {
            if ($driver === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$nombre} {$momento} WHEN {$condicion} BEGIN SELECT RAISE(ABORT, 'el historial de compromisos no se modifica'); END");
            } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::unprepared("CREATE TRIGGER {$nombre} {$momento} FOR EACH ROW BEGIN IF {$condicion} THEN "
                    ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'el historial de compromisos no se modifica'; END IF; END");
            }
        }
    }

    /** Reversión con conservación: solo si no hay compromisos registrados. */
    public function down(): void
    {
        if (Schema::hasTable('compromisos_presupuestarios') && DB::table('compromisos_presupuestarios')->exists()) {
            throw new RuntimeException('Hay compromisos económicos registrados: no se revierte M10.2. Usa una migración correctiva hacia delante.');
        }
        $driver = DB::connection($this->getConnection())->getDriverName();
        foreach (['compromisos_m102_insert', 'compromisos_m102_update', 'movimientos_m102_insert', 'movimientos_m102_update', 'compromisos_m102_inmutables',
            'compromisos_m102_sin_borrado', 'movimientos_m102_sin_edicion', 'movimientos_m102_sin_borrado'] as $trigger) {
            if ($driver === 'sqlite' || in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        }
        Schema::dropIfExists('movimientos_compromiso');
        Schema::dropIfExists('compromisos_presupuestarios');
    }
};
