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
 *
 * E2.3D (P6): estados, tipos y textos de identidad se comparan de forma exacta también en MySQL/Percona (CAST … AS
 * BINARY; utf8mb4_unicode_ci igualaba mayúsculas, tildes y espacios finales). La base exige además la pertenencia del
 * compromiso (orden del presupuesto, moneda, versión aprobada, partida y contrato del mismo contexto), la coherencia de
 * cada estado y un historial encadenado: cada movimiento parte del resultante anterior y deja el saldo vigente.
 */
return new class extends Migration
{
    // {e} y {t}: estado y tipo comparados de forma exacta (ver $exacto en up()). Coherencia de cada estado: un propuesto
    // conserva su importe y no tiene versión autorizada ni activación; un activo tiene saldo, versión y fecha de
    // activación; un cierre (liberado/cancelado) tiene saldo cero, fecha, actor y motivo; solo se libera un activo.
    private const COMPROMISO = "{n}importe_original > 0 AND {n}importe_vigente >= 0 AND {e} IN ('propuesto', 'activo', 'liberado', 'cancelado')"
        ." AND ({e} NOT IN ('liberado', 'cancelado') OR {n}importe_vigente = 0)"
        ." AND ({e} <> 'propuesto' OR ({n}importe_vigente = {n}importe_original AND {n}version_autorizada_id IS NULL AND {n}activado_at IS NULL))"
        ." AND ({e} <> 'activo' OR ({n}importe_vigente > 0 AND {n}version_autorizada_id IS NOT NULL AND {n}activado_at IS NOT NULL))"
        ." AND ({e} NOT IN ('liberado', 'cancelado') OR ({n}cerrado_at IS NOT NULL AND {n}cerrado_por_id IS NOT NULL AND {n}motivo_cierre IS NOT NULL))"
        ." AND ({e} <> 'liberado' OR {n}version_autorizada_id IS NOT NULL)"
        .' AND (({n}contrato_id IS NULL AND {n}contrato_version IS NULL) OR ({n}contrato_id IS NOT NULL AND {n}contrato_version IS NOT NULL))';

    private const MOVIMIENTO = "{n}importe >= 0 AND {n}importe_resultante >= 0 AND {t} IN ('creacion', 'activacion', 'incremento', 'reduccion', 'liberacion', 'cancelacion', 'vinculo_contrato')";

    private const MENSAJE_HISTORIAL = 'el historial de compromisos no se modifica';

    private const MENSAJE_COHERENCIA = 'el compromiso no es coherente con su orden, presupuesto o historial';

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
        // Comparación exacta de textos: SQLite ya compara bytes (colación BINARY); en MySQL/MariaDB las columnas usan
        // utf8mb4_unicode_ci, que iguala mayúsculas, tildes, formas NFC/NFD y espacios finales. CAST … AS BINARY
        // compara bytes sin colación ni relleno. En SQLite no se usa: CAST AS BINARY daría afinidad NUMERIC.
        $mysql = in_array($driver, ['mysql', 'mariadb'], true);
        $exacto = static fn (string $expr): string => $mysql ? "CAST({$expr} AS BINARY)" : $expr;
        foreach (['compromisos_presupuestarios' => ['compromisos_m102', self::COMPROMISO], 'movimientos_compromiso' => ['movimientos_m102', self::MOVIMIENTO]] as $tabla => [$nombre, $condicion]) {
            $fila = $driver === 'sqlite' ? 'NEW.' : '';
            $condicion = str_replace(['{e}', '{t}', '{n}'], [$exacto($fila.'estado'), $exacto($fila.'tipo'), $fila], $condicion);
            if ($driver === 'sqlite') {
                foreach (['INSERT', 'UPDATE'] as $evento) {
                    DB::unprepared("CREATE TRIGGER {$nombre}_".strtolower($evento)." BEFORE {$evento} ON {$tabla}
                        WHEN NOT ({$condicion}) BEGIN SELECT RAISE(ABORT, 'compromiso inconsistente'); END");
                }
            } elseif ($mysql) {
                DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$nombre}_check CHECK ({$condicion})");
            }
        }

        // Seguro ante NULL: ni SQLite ni MySQL consideran NULL <> valor como verdadero.
        $distinto = static fn (string $campo, bool $texto = false): string => '('.($texto ? $exacto("OLD.{$campo}").' <> '.$exacto("NEW.{$campo}") : "OLD.{$campo} <> NEW.{$campo}")
            ." OR (OLD.{$campo} IS NULL AND NEW.{$campo} IS NOT NULL) OR (OLD.{$campo} IS NOT NULL AND NEW.{$campo} IS NULL))";
        // Importes: tolerancia de medio céntimo (SQLite opera los DECIMAL en coma flotante; MySQL, de forma exacta).
        $difiere = static fn (string $a, string $b): string => "ABS(({$a}) - ({$b})) >= 0.005";
        [$viejo, $nuevo] = [$exacto('OLD.estado'), $exacto('NEW.estado')];

        // Pertenencia: el compromiso es de la orden de su presupuesto y en su moneda; la versión autorizada es una
        // versión aprobada de ese presupuesto; la partida, de una versión aprobada suya; el contrato, de un proyecto de
        // la misma orden. Un ID ajeno se rechaza aunque exista.
        $aprobada = $exacto('v.estado')." = 'aprobada'";
        $pertenencia = '(NEW.operacion_id <> (SELECT p.operacion_id FROM presupuestos p WHERE p.id = NEW.presupuesto_id)'
            .' OR NEW.moneda_id <> (SELECT p.moneda_id FROM presupuestos p WHERE p.id = NEW.presupuesto_id)'
            .' OR (NEW.version_autorizada_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM versiones_presupuesto v'
            ." WHERE v.id = NEW.version_autorizada_id AND v.presupuesto_id = NEW.presupuesto_id AND {$aprobada}))"
            .' OR (NEW.partida_presupuesto_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM partidas_presupuesto pp'
            .' JOIN versiones_presupuesto v ON v.id = pp.version_presupuesto_id'
            ." WHERE pp.id = NEW.partida_presupuesto_id AND v.presupuesto_id = NEW.presupuesto_id AND {$aprobada}))"
            .' OR (NEW.contrato_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM contratos c JOIN proyectos pr ON pr.id = c.proyecto_id'
            .' WHERE c.id = NEW.contrato_id AND pr.operacion_id = NEW.operacion_id)))';

        // Historial económico: cada movimiento deja como importe resultante el saldo vigente del compromiso, encadena con
        // el resultante del movimiento anterior según su tipo y corresponde al estado ya escrito en el compromiso. Solo
        // el primer movimiento es la creación. La versión aplicada, si consta, es una versión aprobada del mismo presupuesto.
        $compromiso = static fn (string $columna): string => "(SELECT {$columna} FROM compromisos_presupuestarios c WHERE c.id = NEW.compromiso_presupuestario_id)";
        $estado = $compromiso($exacto('c.estado'));
        $anterior = '(SELECT m.importe_resultante FROM movimientos_compromiso m WHERE m.compromiso_presupuestario_id = NEW.compromiso_presupuestario_id ORDER BY m.id DESC LIMIT 1)';
        $hay = '(EXISTS (SELECT 1 FROM movimientos_compromiso m WHERE m.compromiso_presupuestario_id = NEW.compromiso_presupuestario_id))';
        $tipo = $exacto('NEW.tipo');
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
            ." OR {$difiere('NEW.importe_resultante', $anterior)})))";

        // Inmutabilidad: importe original, orden, presupuesto, moneda, responsable, partida, concepto, referencia, token,
        // huella y alta no cambian; el código y el contrato se fijan una sola vez; la activación y la versión autorizada
        // no se deshacen; liberado y cancelado son definitivos; las transiciones válidas son propuesto → activo |
        // cancelado y activo → activo | liberado | cancelado. El saldo vigente solo cambia en un ajuste de un activo o
        // al cerrarse. Ni compromisos ni movimientos se borran; los movimientos tampoco se editan.
        $reglas = [
            ['compromisos_m102_inmutables', 'BEFORE UPDATE ON compromisos_presupuestarios',
                'NEW.importe_original <> OLD.importe_original OR NEW.operacion_id <> OLD.operacion_id OR NEW.presupuesto_id <> OLD.presupuesto_id'
                ." OR {$distinto('moneda_id')} OR {$distinto('responsable_id')} OR {$distinto('partida_presupuesto_id')} OR {$distinto('created_at')}"
                ." OR {$distinto('concepto', true)} OR {$distinto('referencia', true)} OR {$distinto('token_envio', true)} OR {$distinto('huella_envio', true)}"
                ." OR (OLD.codigo IS NOT NULL AND {$distinto('codigo', true)})"
                ." OR (OLD.contrato_id IS NOT NULL AND ({$distinto('contrato_id')} OR {$distinto('contrato_version')}))"
                ." OR (OLD.activado_at IS NOT NULL AND {$distinto('activado_at')})"
                .' OR (OLD.version_autorizada_id IS NOT NULL AND NEW.version_autorizada_id IS NULL)'
                ." OR ({$viejo} IN ('liberado', 'cancelado'))"
                ." OR ({$viejo} = 'propuesto' AND ({$nuevo} IS NULL OR {$nuevo} NOT IN ('propuesto', 'activo', 'cancelado')))"
                ." OR ({$viejo} = 'activo' AND ({$nuevo} IS NULL OR {$nuevo} NOT IN ('activo', 'liberado', 'cancelado')))"
                ." OR (OLD.importe_vigente <> NEW.importe_vigente AND NOT (({$viejo} = 'activo' AND {$nuevo} = 'activo') OR {$nuevo} IN ('liberado', 'cancelado')))",
                self::MENSAJE_HISTORIAL],
            ['compromisos_m102_sin_borrado', 'BEFORE DELETE ON compromisos_presupuestarios', '1 = 1', self::MENSAJE_HISTORIAL],
            ['movimientos_m102_sin_edicion', 'BEFORE UPDATE ON movimientos_compromiso', '1 = 1', self::MENSAJE_HISTORIAL],
            ['movimientos_m102_sin_borrado', 'BEFORE DELETE ON movimientos_compromiso', '1 = 1', self::MENSAJE_HISTORIAL],
            ['compromisos_m102_pertenencia_insert', 'BEFORE INSERT ON compromisos_presupuestarios', $pertenencia, self::MENSAJE_COHERENCIA],
            ['compromisos_m102_pertenencia_update', 'BEFORE UPDATE ON compromisos_presupuestarios', $pertenencia, self::MENSAJE_COHERENCIA],
            ['movimientos_m102_historial', 'BEFORE INSERT ON movimientos_compromiso', $historial, self::MENSAJE_COHERENCIA],
        ];
        foreach ($reglas as [$nombre, $momento, $condicion, $mensaje]) {
            if ($driver === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$nombre} {$momento} WHEN {$condicion} BEGIN SELECT RAISE(ABORT, '{$mensaje}'); END");
            } elseif ($mysql) {
                DB::unprepared("CREATE TRIGGER {$nombre} {$momento} FOR EACH ROW BEGIN IF {$condicion} THEN "
                    ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$mensaje}'; END IF; END");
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
            'compromisos_m102_sin_borrado', 'movimientos_m102_sin_edicion', 'movimientos_m102_sin_borrado', 'compromisos_m102_pertenencia_insert',
            'compromisos_m102_pertenencia_update', 'movimientos_m102_historial'] as $trigger) {
            if ($driver === 'sqlite' || in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        }
        Schema::dropIfExists('movimientos_compromiso');
        Schema::dropIfExists('compromisos_presupuestarios');
    }
};
