<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M8.3: hitos, entregables y asignaciones de ejecutores. Solo añade tablas e índices.
 *
 * - Claves foráneas compuestas impiden cruces: el entregable pertenece al mismo proyecto que su hito, la asignación al
 *   mismo proyecto que su entregable, el contrato de una asignación externa a ese proyecto y el proveedor es parte de
 *   ese contrato (contrato_partes).
 * - `nombre_vigente` y `clave_activa` son únicas y se anulan al retirar: impiden duplicados vigentes sin borrar historia.
 * - La base impide mezclar usuario interno y proveedor externo o dejar el ejecutor exigido vacío: CHECK en MySQL/Percona,
 *   disparadores equivalentes en SQLite (ver restringirTipoEjecutor). El modelo y GestionAsignaciones repiten la regla.
 */
return new class extends Migration
{
    private const TABLAS = ['historial_cronograma_proyecto', 'asignaciones_ejecutor', 'entregables_proyecto', 'hitos_proyecto'];

    public function up(): void
    {
        // Destino de las claves compuestas (contrato, proyecto): índice único nuevo sobre una tabla de M8.2, sin alterarla.
        Schema::table('contratos', function (Blueprint $table) {
            $table->unique(['id', 'proyecto_id'], 'contratos_id_proyecto_unique');
        });

        Schema::create('hitos_proyecto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proyecto_id')->constrained('proyectos')->restrictOnDelete();
            $table->uuid('token_envio')->unique();
            $table->unsignedInteger('secuencia');
            $table->string('codigo', 12);
            $table->string('nombre', 150);
            $table->string('nombre_vigente', 150)->nullable();
            $table->text('descripcion')->nullable();
            $table->text('resultado_esperado');
            $table->date('fecha_inicio');
            $table->date('fecha_fin');
            $table->unsignedInteger('orden');
            $table->string('estado', 20)->default('planificado');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['proyecto_id', 'secuencia']);
            $table->unique(['proyecto_id', 'codigo']);
            $table->unique(['proyecto_id', 'nombre_vigente']);
            $table->unique(['id', 'proyecto_id'], 'hitos_proyecto_id_proyecto_unique');
            $table->index(['proyecto_id', 'estado', 'orden']);
        });

        Schema::create('entregables_proyecto', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('proyecto_id');
            $table->unsignedBigInteger('hito_id');
            $table->uuid('token_envio')->unique();
            $table->unsignedInteger('secuencia');
            $table->string('codigo', 20);
            $table->string('nombre', 150);
            $table->string('nombre_vigente', 150)->nullable();
            $table->text('descripcion');
            $table->text('criterio_aceptacion');
            $table->date('fecha_comprometida');
            $table->string('tipo_ejecucion', 10);
            $table->foreignId('actividad_id')->nullable()->constrained('actividades')->restrictOnDelete();
            $table->string('estado', 20)->default('planificado');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->foreign('proyecto_id')->references('id')->on('proyectos')->restrictOnDelete();
            $table->foreign(['hito_id', 'proyecto_id'], 'entregables_hito_proyecto_foreign')
                ->references(['id', 'proyecto_id'])->on('hitos_proyecto')->restrictOnDelete();
            $table->unique(['hito_id', 'secuencia']);
            $table->unique(['proyecto_id', 'codigo']);
            $table->unique(['hito_id', 'nombre_vigente']);
            $table->unique(['id', 'proyecto_id'], 'entregables_proyecto_id_proyecto_unique');
            $table->index(['proyecto_id', 'estado', 'tipo_ejecucion']);
        });

        Schema::create('asignaciones_ejecutor', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('proyecto_id');
            $table->unsignedBigInteger('entregable_id');
            $table->uuid('token_envio')->unique();
            $table->string('tipo', 10);
            $table->foreignId('usuario_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('proveedor_id')->nullable();
            $table->unsignedBigInteger('contrato_id')->nullable();
            $table->string('responsabilidad', 500);
            $table->date('fecha_inicio')->nullable();
            $table->date('fecha_fin')->nullable();
            $table->boolean('activa')->default(true);
            $table->string('clave_activa', 80)->nullable()->unique();
            $table->text('motivo_retiro')->nullable();
            $table->foreignId('retirada_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('retirada_at')->nullable();
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->foreign('proyecto_id')->references('id')->on('proyectos')->restrictOnDelete();
            $table->foreign(['entregable_id', 'proyecto_id'], 'asignaciones_entregable_proyecto_foreign')
                ->references(['id', 'proyecto_id'])->on('entregables_proyecto')->restrictOnDelete();
            $table->foreign('proveedor_id')->references('id')->on('proveedores')->restrictOnDelete();
            $table->foreign(['contrato_id', 'proyecto_id'], 'asignaciones_contrato_proyecto_foreign')
                ->references(['id', 'proyecto_id'])->on('contratos')->restrictOnDelete();
            $table->foreign(['contrato_id', 'proveedor_id'], 'asignaciones_contrato_parte_foreign')
                ->references(['contrato_id', 'proveedor_id'])->on('contrato_partes')->restrictOnDelete();
            $table->index(['proyecto_id', 'activa', 'tipo']);
            $table->index(['usuario_id', 'activa']);
        });

        $this->restringirTipoEjecutor();

        Schema::create('historial_cronograma_proyecto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proyecto_id')->constrained('proyectos')->restrictOnDelete();
            $table->string('entidad', 20);
            $table->unsignedBigInteger('entidad_id');
            $table->unsignedInteger('version');
            $table->string('accion', 20);
            $table->json('datos');
            $table->text('motivo')->nullable();
            $table->foreignId('registrada_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['entidad', 'entidad_id', 'version']);
            $table->index(['proyecto_id', 'created_at']);
        });
    }

    /**
     * Exclusión mutua del ejecutor en base: interna = solo usuario; externa = proveedor y contrato, sin usuario.
     *
     * - MySQL/Percona/MariaDB: CHECK con nombre (MySQL lo aplica desde 8.0.16).
     * - SQLite: no admite ALTER TABLE … ADD CONSTRAINT y el Blueprint de Laravel 12 no genera CHECK; recrear la tabla con
     *   DDL propio duplicaría el esquema. Se usan disparadores BEFORE INSERT/UPDATE con RAISE(ABORT) y la misma condición;
     *   COALESCE evita que un resultado NULL deje pasar la fila. Desaparecen con la tabla en down().
     */
    private function restringirTipoEjecutor(): void
    {
        $condicion = fn (string $p) => "(({$p}tipo = 'interna' AND {$p}usuario_id IS NOT NULL AND {$p}proveedor_id IS NULL AND {$p}contrato_id IS NULL)"
            ." OR ({$p}tipo = 'externa' AND {$p}usuario_id IS NULL AND {$p}proveedor_id IS NOT NULL AND {$p}contrato_id IS NOT NULL))";

        match (DB::getDriverName()) {
            'mysql', 'mariadb' => DB::statement('ALTER TABLE asignaciones_ejecutor ADD CONSTRAINT asignaciones_ejecutor_tipo_check CHECK '.$condicion('')),
            'sqlite' => collect(['insert' => 'INSERT', 'update' => 'UPDATE OF tipo, usuario_id, proveedor_id, contrato_id'])
                ->each(fn (string $evento, string $sufijo) => DB::statement("CREATE TRIGGER asignaciones_ejecutor_tipo_check_{$sufijo}"
                    ." BEFORE {$evento} ON asignaciones_ejecutor FOR EACH ROW WHEN NOT COALESCE({$condicion('NEW.')}, 0)"
                    ." BEGIN SELECT RAISE(ABORT, 'asignaciones_ejecutor_tipo_check: interna exige solo usuario; externa, proveedor y contrato sin usuario'); END")),
            default => throw new RuntimeException('M8.3 requiere MySQL/Percona o SQLite para restringir el tipo de ejecutor.'),
        };
    }

    public function down(): void
    {
        foreach (self::TABLAS as $tabla) {
            if (Schema::hasTable($tabla) && DB::table($tabla)->exists()) {
                throw new RuntimeException('No se revierte M8.3: existen hitos, entregables, asignaciones o historial que deben conservarse.');
            }
        }
        foreach (self::TABLAS as $tabla) {
            Schema::dropIfExists($tabla);
        }
        Schema::table('contratos', function (Blueprint $table) {
            $table->dropUnique('contratos_id_proyecto_unique');
        });
    }
};
