<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M8.4: presentaciones de entregables, evidencias, decisiones de verificación y garantías contractuales.
 * Solo añade tablas y un índice único sobre asignaciones_ejecutor (M8.3), sin alterar datos previos.
 *
 * - Claves compuestas: la presentación pertenece al proyecto de su entregable; su asignación es de ese mismo
 *   entregable; su contrato es del proyecto y su proveedor es parte del contrato. La decisión pertenece a la
 *   presentación del mismo entregable; el documento de garantía, a una versión existente de esa garantía.
 * - Una sola decisión por presentación (unique) y un número de presentación por entregable (unique).
 * - Reglas de forma en base (CHECK en MySQL/Percona; disparadores equivalentes en SQLite, que no admite
 *   ALTER TABLE … ADD CONSTRAINT): tipo de ejecutor de la presentación, contenido exigido por cada decisión y
 *   fechas de la garantía. Los modelos y las acciones repiten las reglas.
 * - down() se niega si existe cualquier registro histórico de M8.4.
 */
return new class extends Migration
{
    private const TABLAS = ['documentos_garantia', 'versiones_garantia', 'garantias_contrato', 'decisiones_entregable',
        'evidencias_entregable', 'presentaciones_entregable'];

    public function up(): void
    {
        // Destino de la clave compuesta (asignacion_id, entregable_id): índice nuevo sobre una tabla de M8.3.
        Schema::table('asignaciones_ejecutor', function (Blueprint $table) {
            $table->unique(['id', 'entregable_id'], 'asignaciones_id_entregable_unique');
        });

        Schema::create('presentaciones_entregable', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('proyecto_id');
            $table->unsignedBigInteger('entregable_id');
            $table->uuid('token_envio')->unique();
            $table->unsignedInteger('numero');
            $table->unsignedInteger('entregable_version');
            $table->char('criterio_hash', 64);
            $table->string('tipo_ejecucion', 10);
            $table->unsignedBigInteger('asignacion_id')->nullable();
            $table->foreignId('ejecutor_usuario_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('proveedor_id')->nullable();
            $table->unsignedBigInteger('contrato_id')->nullable();
            $table->unsignedInteger('contrato_version')->nullable();
            // Personal del proveedor que realizó el trabajo según la constancia presentada: dato declarado, no un usuario.
            $table->string('personal_declarado', 200)->nullable();
            $table->text('resultado');
            $table->text('observaciones')->nullable();
            $table->json('condiciones');
            $table->foreignId('registrada_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->foreign(['entregable_id', 'proyecto_id'], 'presentaciones_entregable_proyecto_fk')
                ->references(['id', 'proyecto_id'])->on('entregables_proyecto')->restrictOnDelete();
            $table->foreign(['asignacion_id', 'entregable_id'], 'presentaciones_asignacion_entregable_fk')
                ->references(['id', 'entregable_id'])->on('asignaciones_ejecutor')->restrictOnDelete();
            $table->foreign('proveedor_id', 'presentaciones_proveedor_fk')->references('id')->on('proveedores')->restrictOnDelete();
            $table->foreign(['contrato_id', 'proyecto_id'], 'presentaciones_contrato_proyecto_fk')
                ->references(['id', 'proyecto_id'])->on('contratos')->restrictOnDelete();
            $table->foreign(['contrato_id', 'proveedor_id'], 'presentaciones_contrato_parte_fk')
                ->references(['contrato_id', 'proveedor_id'])->on('contrato_partes')->restrictOnDelete();
            $table->unique(['entregable_id', 'numero']);
            $table->unique(['id', 'entregable_id'], 'presentaciones_id_entregable_unique');
            $table->index(['proyecto_id', 'created_at']);
        });

        Schema::create('evidencias_entregable', function (Blueprint $table) {
            $table->id();
            $table->foreignId('presentacion_id')->constrained('presentaciones_entregable')->restrictOnDelete();
            $table->string('nombre_original', 255);
            $table->string('ruta', 500)->unique();
            $table->string('mime', 100);
            $table->unsignedBigInteger('tamano');
            $table->foreignId('registrada_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
        });

        Schema::create('decisiones_entregable', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('presentacion_id')->unique();
            $table->unsignedBigInteger('entregable_id');
            $table->string('decision', 15);
            $table->text('resultado')->nullable();
            $table->text('motivo')->nullable();
            $table->text('correcciones')->nullable();
            $table->unsignedInteger('entregable_version');
            $table->char('criterio_hash', 64);
            $table->json('condiciones');
            $table->foreignId('verificada_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->foreign(['presentacion_id', 'entregable_id'], 'decisiones_presentacion_entregable_fk')
                ->references(['id', 'entregable_id'])->on('presentaciones_entregable')->restrictOnDelete();
            $table->index(['entregable_id', 'created_at']);
        });

        Schema::create('garantias_contrato', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 32)->nullable()->unique();
            $table->uuid('token_envio')->unique();
            $table->foreignId('contrato_id')->constrained('contratos')->restrictOnDelete();
            $table->string('tipo', 150);
            $table->text('cobertura');
            $table->text('condiciones')->nullable();
            $table->date('fecha_inicio');
            $table->date('fecha_vencimiento');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('creada_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['contrato_id', 'fecha_vencimiento']);
        });

        Schema::create('versiones_garantia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('garantia_id')->constrained('garantias_contrato')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->json('datos');
            $table->text('motivo')->nullable();
            $table->foreignId('registrada_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['garantia_id', 'version']);
        });

        Schema::create('documentos_garantia', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('garantia_id');
            $table->unsignedInteger('version_garantia');
            $table->uuid('token_envio')->unique();
            $table->string('nombre_original', 255);
            $table->string('ruta', 500)->unique();
            $table->string('mime', 100);
            $table->unsignedBigInteger('tamano');
            $table->foreignId('registrado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->foreign(['garantia_id', 'version_garantia'], 'documentos_garantia_version_fk')
                ->references(['garantia_id', 'version'])->on('versiones_garantia')->restrictOnDelete();
            $table->index('garantia_id');
        });

        $this->restringir('presentaciones_entregable', 'presentaciones_entregable_tipo_check',
            fn (string $p) => "({$p}numero >= 1 AND ("
                ."({$p}tipo_ejecucion = 'interna' AND {$p}ejecutor_usuario_id IS NOT NULL AND {$p}proveedor_id IS NULL AND {$p}contrato_id IS NULL"
                ." AND {$p}contrato_version IS NULL AND {$p}personal_declarado IS NULL)"
                ." OR ({$p}tipo_ejecucion = 'externa' AND {$p}ejecutor_usuario_id IS NULL AND {$p}asignacion_id IS NOT NULL"
                ." AND {$p}proveedor_id IS NOT NULL AND {$p}contrato_id IS NOT NULL AND {$p}contrato_version IS NOT NULL"
                ." AND {$p}personal_declarado IS NOT NULL)))",
            ['tipo_ejecucion', 'ejecutor_usuario_id', 'asignacion_id', 'proveedor_id', 'contrato_id', 'contrato_version', 'personal_declarado', 'numero'],
            'una presentación interna identifica al usuario ejecutor; una externa, asignación, proveedor, contrato y personal declarado');
        $this->restringir('decisiones_entregable', 'decisiones_entregable_contenido_check',
            fn (string $p) => "(({$p}decision = 'conforme' AND {$p}resultado IS NOT NULL AND {$p}motivo IS NULL AND {$p}correcciones IS NULL)"
                ." OR ({$p}decision = 'devuelta' AND {$p}resultado IS NULL AND {$p}motivo IS NOT NULL AND {$p}correcciones IS NOT NULL))",
            ['decision', 'resultado', 'motivo', 'correcciones'],
            'conforme exige resultado verificado; devuelta exige motivo y aspectos a corregir');
        $this->restringir('garantias_contrato', 'garantias_contrato_fechas_check',
            fn (string $p) => "({$p}fecha_vencimiento >= {$p}fecha_inicio)",
            ['fecha_inicio', 'fecha_vencimiento'],
            'el vencimiento de la garantía no puede ser anterior a su inicio');
    }

    /**
     * CHECK con nombre en MySQL/Percona/MariaDB; en SQLite, disparadores BEFORE INSERT/UPDATE con RAISE(ABORT) y la misma
     * condición (COALESCE evita que un resultado NULL deje pasar la fila). Los disparadores desaparecen con la tabla.
     *
     * @param  list<string>  $columnas
     */
    private function restringir(string $tabla, string $nombre, Closure $condicion, array $columnas, string $mensaje): void
    {
        match (DB::getDriverName()) {
            'mysql', 'mariadb' => DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$nombre} CHECK ".$condicion('')),
            'sqlite' => collect(['insert' => 'INSERT', 'update' => 'UPDATE OF '.implode(', ', $columnas)])
                ->each(fn (string $evento, string $sufijo) => DB::statement("CREATE TRIGGER {$nombre}_{$sufijo} BEFORE {$evento} ON {$tabla}"
                    ." FOR EACH ROW WHEN NOT COALESCE({$condicion('NEW.')}, 0) BEGIN SELECT RAISE(ABORT, '{$nombre}: {$mensaje}'); END")),
            default => throw new RuntimeException('M8.4 requiere MySQL/Percona o SQLite para sus restricciones de integridad.'),
        };
    }

    public function down(): void
    {
        foreach (self::TABLAS as $tabla) {
            if (Schema::hasTable($tabla) && DB::table($tabla)->exists()) {
                throw new RuntimeException('No se revierte M8.4: existen presentaciones, decisiones, evidencias, garantías o documentos que deben conservarse.');
            }
        }
        foreach (self::TABLAS as $tabla) {
            Schema::dropIfExists($tabla);
        }
        Schema::table('asignaciones_ejecutor', function (Blueprint $table) {
            $table->dropUnique('asignaciones_id_entregable_unique');
        });
    }
};
