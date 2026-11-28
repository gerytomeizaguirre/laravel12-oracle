<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M10.1 (RF-079/080/085): presupuestos por orden, versiones inmutables y partidas.
 *
 * Solo crea tablas nuevas. No inserta monedas ni categorías: son catálogos institucionales que registra el
 * Administrador (no se asume ninguna moneda).
 *
 * - monedas / categorias_presupuestarias: catálogos configurables; se desactivan sin borrar historia.
 * - presupuestos: uno por orden (UNIQUE operacion_id). M6 y M8 usan el de su orden: no hay presupuestos paralelos.
 * - versiones_presupuesto: revisión N por presupuesto. Solo un borrador es editable; presentada, aprobada,
 *   devuelta y rechazada son inmutables. La decisión es la solicitud de autorización M5.3 de tipo presupuestaria
 *   (solicitud_autorizacion_id, única).
 * - partidas_presupuesto: cantidad DECIMAL(12,3) × precio unitario DECIMAL(15,4) = importe DECIMAL(15,2), redondeo
 *   HALF_UP calculado en el servidor. total_estimado de la versión = suma de importes (fuente de verdad: partidas).
 */
return new class extends Migration
{
    private const PARTIDA = '{n}cantidad > 0 AND {n}cantidad <= 999999999.999 AND {n}precio_unitario >= 0 AND {n}importe >= 0 AND {n}orden >= 1';

    private const VERSION = "{n}numero >= 1 AND {n}total_estimado >= 0 AND {n}estado IN ('borrador', 'presentada', 'aprobada', 'devuelta', 'rechazada')";

    public function up(): void
    {
        Schema::create('monedas', function (Blueprint $table) {
            $table->id();
            $table->char('codigo', 3)->unique();
            $table->string('nombre', 60);
            $table->boolean('activo')->default(true);
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('categorias_presupuestarias', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->unique();
            $table->string('nombre', 100);
            $table->string('descripcion', 255)->nullable();
            $table->boolean('activo')->default(true);
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('presupuestos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operacion_id')->unique('presupuestos_operacion_unique')->constrained('operaciones')->restrictOnDelete();
            $table->foreignId('moneda_id')->constrained('monedas')->restrictOnDelete();
            $table->uuid('token_envio')->unique();
            $table->char('huella_envio', 64);
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('versiones_presupuesto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('presupuesto_id')->constrained('presupuestos')->restrictOnDelete();
            $table->unsignedInteger('numero');
            $table->string('estado', 20);
            $table->decimal('total_estimado', 15, 2)->default(0);
            $table->text('justificacion')->nullable();
            $table->foreignId('version_base_id')->nullable()->constrained('versiones_presupuesto')->restrictOnDelete();
            $table->uuid('token_envio')->nullable()->unique();
            $table->foreignId('creada_por_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('presentada_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('presentada_at')->nullable();
            $table->foreignId('solicitud_autorizacion_id')->nullable()->unique('versiones_presupuesto_solicitud_unique')
                ->constrained('solicitudes_autorizacion')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['presupuesto_id', 'numero'], 'versiones_presupuesto_numero_unique');
            $table->index(['presupuesto_id', 'estado']);
        });

        Schema::create('partidas_presupuesto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('version_presupuesto_id')->constrained('versiones_presupuesto')->restrictOnDelete();
            $table->foreignId('categoria_presupuestaria_id')->constrained('categorias_presupuestarias')->restrictOnDelete();
            $table->string('concepto', 200);
            $table->decimal('cantidad', 12, 3);
            $table->string('unidad', 30)->nullable();
            $table->decimal('precio_unitario', 15, 4);
            $table->decimal('importe', 15, 2);
            $table->unsignedSmallInteger('orden');
            $table->uuid('token_envio')->nullable()->unique();
            $table->timestamps();

            $table->index(['version_presupuesto_id', 'orden']);
        });

        $driver = DB::connection($this->getConnection())->getDriverName();
        // Comparación exacta de textos: SQLite ya compara bytes (colación BINARY de las columnas); en MySQL/MariaDB las
        // columnas usan utf8mb4_unicode_ci, que iguala mayúsculas, tildes, formas NFC/NFD y espacios finales. CAST …
        // AS BINARY compara bytes sin colación ni relleno. En SQLite no se usa: CAST AS BINARY daría afinidad NUMERIC.
        $mysql = in_array($driver, ['mysql', 'mariadb'], true);
        $exacto = static fn (string $expr): string => $mysql ? "CAST({$expr} AS BINARY)" : $expr;
        foreach (['partidas_presupuesto' => ['partidas_m101', self::PARTIDA], 'versiones_presupuesto' => ['versiones_m101', self::VERSION]] as $tabla => [$nombre, $condicion]) {
            if ($driver === 'sqlite') {
                foreach (['INSERT', 'UPDATE'] as $evento) {
                    DB::unprepared("CREATE TRIGGER {$nombre}_".strtolower($evento)." BEFORE {$evento} ON {$tabla}
                        WHEN NOT (".str_replace('{n}', 'NEW.', $condicion).") BEGIN SELECT RAISE(ABORT, 'presupuesto inconsistente'); END");
                }
            } elseif ($mysql) {
                // Estados exactos también en el CHECK de MySQL (sin colación).
                $condicion = str_replace('{n}estado IN', $exacto('estado').' IN', $condicion);
                DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$nombre}_check CHECK (".str_replace('{n}', '', $condicion).')');
            }
        }

        // Inmutabilidad: las partidas solo cambian en un borrador; una versión decidida no cambia de estado ni de
        // total; ninguna versión ni partida de una versión no editable se elimina.
        // SQL portable y seguro ante NULL: ni SQLite ni MySQL consideran NULL <> valor como verdadero. Las columnas de
        // texto (justificacion, token_envio) se comparan de forma exacta; los controles de NULL no cambian.
        $textos = ['justificacion', 'token_envio'];
        $distinto = static function (string $campo) use ($textos, $exacto): string {
            [$viejo, $nuevo] = in_array($campo, $textos, true) ? [$exacto("OLD.{$campo}"), $exacto("NEW.{$campo}")] : ["OLD.{$campo}", "NEW.{$campo}"];

            return "({$viejo} <> {$nuevo} OR (OLD.{$campo} IS NULL AND NEW.{$campo} IS NOT NULL) OR (OLD.{$campo} IS NOT NULL AND NEW.{$campo} IS NULL))";
        };
        // Estados exactos: la decisión sobre una presentada es exactamente aprobada, devuelta o rechazada.
        $viejo = $exacto('OLD.estado');
        $nuevo = $exacto('NEW.estado');
        $camposPresentada = [
            'id', 'presupuesto_id', 'numero', 'total_estimado', 'justificacion', 'version_base_id',
            'token_envio', 'creada_por_id', 'presentada_por_id', 'presentada_at',
            'solicitud_autorizacion_id', 'created_at',
        ];
        $cambioPresentada = implode(' OR ', array_map($distinto, $camposPresentada));

        $reglas = [
            ['partidas_m101_bloqueo_insert', 'BEFORE INSERT ON partidas_presupuesto',
                "(SELECT estado FROM versiones_presupuesto WHERE id = NEW.version_presupuesto_id) <> 'borrador'"],
            ['partidas_m101_bloqueo_update', 'BEFORE UPDATE ON partidas_presupuesto',
                "(SELECT estado FROM versiones_presupuesto WHERE id = OLD.version_presupuesto_id) <> 'borrador' OR NEW.version_presupuesto_id <> OLD.version_presupuesto_id"],
            ['partidas_m101_bloqueo_delete', 'BEFORE DELETE ON partidas_presupuesto',
                "(SELECT estado FROM versiones_presupuesto WHERE id = OLD.version_presupuesto_id) <> 'borrador'"],
            ['versiones_m101_inmutables', 'BEFORE UPDATE ON versiones_presupuesto',
                "{$viejo} IN ('aprobada', 'devuelta', 'rechazada') OR ({$viejo} = 'presentada' AND ("
                ."NEW.estado IS NULL OR {$nuevo} NOT IN ('aprobada', 'devuelta', 'rechazada') OR {$cambioPresentada}))"
                ." OR ({$viejo} <> 'borrador' AND {$distinto('total_estimado')}) OR {$distinto('presupuesto_id')} OR {$distinto('numero')}"],
            ['versiones_m101_sin_borrado', 'BEFORE DELETE ON versiones_presupuesto', '1 = 1'],
        ];
        foreach ($reglas as [$nombre, $momento, $condicion]) {
            if ($driver === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$nombre} {$momento} WHEN {$condicion} BEGIN SELECT RAISE(ABORT, 'el presupuesto aprobado o presentado no se modifica'); END");
            } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::unprepared("CREATE TRIGGER {$nombre} {$momento} FOR EACH ROW BEGIN IF {$condicion} THEN "
                    ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'el presupuesto aprobado o presentado no se modifica'; END IF; END");
            }
        }
    }

    /** Reversión con conservación: solo si no hay presupuestos ni catálogos registrados. */
    public function down(): void
    {
        foreach (['presupuestos', 'monedas', 'categorias_presupuestarias'] as $tabla) {
            if (Schema::hasTable($tabla) && DB::table($tabla)->exists()) {
                throw new RuntimeException("La tabla {$tabla} contiene datos presupuestarios: no se revierte M10.1. Usa una migración correctiva hacia delante.");
            }
        }
        $driver = DB::connection($this->getConnection())->getDriverName();
        foreach (['partidas_m101_insert', 'partidas_m101_update', 'versiones_m101_insert', 'versiones_m101_update', 'partidas_m101_bloqueo_insert',
            'partidas_m101_bloqueo_update', 'partidas_m101_bloqueo_delete', 'versiones_m101_inmutables', 'versiones_m101_sin_borrado'] as $trigger) {
            if ($driver === 'sqlite' || in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        }
        Schema::dropIfExists('partidas_presupuesto');
        Schema::dropIfExists('versiones_presupuesto');
        Schema::dropIfExists('presupuestos');
        Schema::dropIfExists('categorias_presupuestarias');
        Schema::dropIfExists('monedas');
    }
};
