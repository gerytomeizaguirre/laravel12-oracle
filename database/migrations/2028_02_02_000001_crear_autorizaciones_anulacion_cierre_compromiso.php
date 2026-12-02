<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D-08 y D-14 (primera ronda tras el diseño de B-06–B-08): la anulación de un gasto confirmado y la liberación,
 * cancelación o reducción de un compromiso se solicitan y las autoriza otra persona con designación vigente. La
 * reducción (vigente ↓, disponible ↑) es una liberación parcial: lleva su importe, obligatorio solo en ese tipo.
 * - Estados: solicitada → autorizada | retirada. Una solicitud abierta por gasto o compromiso (`abierta_*_id` única).
 * - Contenido inmutable (entidad, motivo, huella, solicitante, token); solo la transición desde «solicitada» y con los
 *   datos de su acto. Quien autoriza nunca es quien solicitó (CHECK). Sin borrado.
 * Ampliación compatible: tablas nuevas, sin modificar filas existentes.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string, 2: string}> tabla => [columna entidad, tabla entidad, sufijo] */
    private const TABLAS = [
        'solicitudes_anulacion_gasto' => ['gasto_id', 'gastos', 'anul_gasto'],
        'solicitudes_cierre_compromiso' => ['compromiso_presupuestario_id', 'compromisos_presupuestarios', 'cierre_comp'],
    ];

    public function up(): void
    {
        foreach (self::TABLAS as $tabla => [$columna, $entidad, $sufijo]) {
            // MySQL/Percona limita los identificadores a 64 caracteres: los nombres automáticos de las restricciones
            // de `solicitudes_cierre_compromiso` lo superan y se nombran explícitamente. En la otra tabla se conservan los
            // automáticos: null en constrained() y true en unique() (unique(null) no crearía el índice).
            [$fkEntidad, $fkAbierta, $unicaAbierta] = $tabla === 'solicitudes_cierre_compromiso'
                ? ["sol_{$sufijo}_entidad_foreign", "sol_{$sufijo}_abierta_foreign", "sol_{$sufijo}_abierta_unique"]
                : [null, null, true];
            Schema::create($tabla, function (Blueprint $table) use ($tabla, $columna, $entidad, $sufijo, $fkEntidad, $fkAbierta, $unicaAbierta) {
                $table->id();
                $table->foreignId($columna)->constrained($entidad, 'id', $fkEntidad)->restrictOnDelete();
                $table->foreignId('abierta_'.$columna)->nullable()->unique($unicaAbierta)->constrained($entidad, 'id', $fkAbierta)->restrictOnDelete();
                if ($tabla === 'solicitudes_cierre_compromiso') {
                    $table->string('tipo', 20);
                    $table->decimal('importe', 15, 2)->nullable();
                }
                $table->text('motivo');
                $table->char('huella', 64);
                $table->string('estado', 20);
                $table->foreignId('solicitado_por_id')->constrained('users')->restrictOnDelete();
                $table->timestamp('solicitado_at');
                $table->uuid('token_envio')->unique();
                $table->foreignId('autorizado_por_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('autorizado_at')->nullable();
                $table->uuid('token_decision')->nullable()->unique();
                $table->foreignId('retirado_por_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('retirado_at')->nullable();
                $table->uuid('token_retiro')->nullable()->unique();
                $table->timestamps();
                $table->index([$columna, 'id'], "sol_{$sufijo}_historial");
            });
        }
        $this->restricciones();
    }

    public function down(): void
    {
        foreach (array_keys(self::TABLAS) as $tabla) {
            if (DB::table($tabla)->exists()) {
                throw new RuntimeException('Las solicitudes de anulación y de cierre conservan decisiones históricas y no se revierten con datos.');
            }
        }
        foreach (array_keys(self::TABLAS) as $tabla) {
            foreach (['estado_insert', 'estado_update', 'alta', 'historia', 'no_delete'] as $regla) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$tabla}_{$regla}");
            }
            Schema::dropIfExists($tabla);
        }
    }

    private function restricciones(): void
    {
        $driver = DB::connection($this->getConnection())->getDriverName();
        $mysql = in_array($driver, ['mysql', 'mariadb'], true);
        if (! $mysql && $driver !== 'sqlite') {
            throw new RuntimeException('Motor no soportado para las solicitudes de anulación y cierre.');
        }
        $exacto = static fn (string $expr): string => $mysql ? "CAST({$expr} AS BINARY)" : $expr;
        foreach (self::TABLAS as $tabla => [$columna, , $sufijo]) {
            $estado = $exacto('NEW.estado');
            $sinDecision = 'NEW.autorizado_por_id IS NULL AND NEW.autorizado_at IS NULL AND NEW.token_decision IS NULL';
            $sinRetiro = 'NEW.retirado_por_id IS NULL AND NEW.retirado_at IS NULL AND NEW.token_retiro IS NULL';
            $check = "{$estado} IN ('solicitada','autorizada','retirada')"
                .($tabla === 'solicitudes_cierre_compromiso' ? " AND {$exacto('NEW.tipo')} IN ('liberacion','cancelacion','reduccion')"
                    ." AND (({$exacto('NEW.tipo')} = 'reduccion' AND NEW.importe IS NOT NULL AND NEW.importe > 0)"
                    ." OR ({$exacto('NEW.tipo')} <> 'reduccion' AND NEW.importe IS NULL))" : '')
                ." AND (({$estado} = 'solicitada' AND NEW.abierta_{$columna} = NEW.{$columna} AND {$sinDecision} AND {$sinRetiro})"
                ." OR ({$estado} = 'autorizada' AND NEW.abierta_{$columna} IS NULL AND NEW.autorizado_por_id IS NOT NULL"
                ." AND NEW.autorizado_at IS NOT NULL AND NEW.token_decision IS NOT NULL AND NEW.autorizado_por_id <> NEW.solicitado_por_id AND {$sinRetiro})"
                ." OR ({$estado} = 'retirada' AND NEW.abierta_{$columna} IS NULL AND NEW.retirado_por_id IS NOT NULL"
                ." AND NEW.retirado_at IS NOT NULL AND NEW.token_retiro IS NOT NULL AND {$sinDecision}))";
            // Inmutable fuera de «solicitada»; el contenido no cambia nunca; el alta nace siempre «solicitada».
            $historia = "{$exacto('OLD.estado')} <> 'solicitada' OR NEW.{$columna} <> OLD.{$columna}"
                ." OR {$exacto('NEW.motivo')} <> {$exacto('OLD.motivo')} OR {$exacto('NEW.huella')} <> {$exacto('OLD.huella')}"
                ." OR NEW.solicitado_por_id <> OLD.solicitado_por_id OR {$exacto('NEW.token_envio')} <> {$exacto('OLD.token_envio')}"
                .($tabla === 'solicitudes_cierre_compromiso' ? " OR {$exacto('NEW.tipo')} <> {$exacto('OLD.tipo')}"
                    .($mysql ? ' OR NOT (NEW.importe <=> OLD.importe)' : ' OR NEW.importe IS NOT OLD.importe') : '');
            $alta = "{$estado} <> 'solicitada'";

            if ($driver === 'sqlite') {
                foreach (['INSERT', 'UPDATE'] as $evento) {
                    DB::unprepared("CREATE TRIGGER {$tabla}_estado_".strtolower($evento)." BEFORE {$evento} ON {$tabla}"
                        ." WHEN NOT ({$check}) BEGIN SELECT RAISE(ABORT, 'solicitud de autorizacion inconsistente'); END");
                }
            } else {
                DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$tabla}_check CHECK (".str_replace('NEW.', '', $check).')');
            }
            $reglas = [
                ["{$tabla}_alta", "BEFORE INSERT ON {$tabla}", $alta, 'solicitud de autorizacion inconsistente'],
                ["{$tabla}_historia", "BEFORE UPDATE ON {$tabla}", $historia, 'solicitud de autorizacion inmutable'],
                ["{$tabla}_no_delete", "BEFORE DELETE ON {$tabla}", '1 = 1', 'historial economico protegido'],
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
    }
};
