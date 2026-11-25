<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M5.1: `operaciones` es la entidad de órdenes de trabajo (no se crea una tabla `ordenes`).
 *
 * Solo amplía: columnas anulables (los registros anteriores quedan sin contexto ni plantilla), índices y
 * claves foráneas. Compatible con SQLite y MySQL/Percona 8.4:
 *
 * - Cada columna nueva tiene su clave simple (existe la fila referenciada) y, además, una clave compuesta
 *   que exige coherencia: subárea y activo del proceso de la orden; versión de la plantilla indicada.
 * - Las claves compuestas usan MATCH SIMPLE (ambos motores): si alguna columna es NULL no se comprueban;
 *   por eso existen también las simples. "Subárea o activo sin proceso" lo impide la aplicación
 *   (ResolverContextoOperacion), no la base.
 * - Los destinos compuestos son índices UNIQUE completos (id, proceso_id) / (id, catalogo_actividad_id):
 *   MySQL 8.4 (restrict_fk_on_non_standard_key) rechaza claves hacia índices no únicos o parciales.
 * - Índices de origen explícitos, con las columnas de cada clave como prefijo, y nombres cortos (≤ 64).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Destinos de las claves compuestas: id ya es único, así que estos índices no restringen datos existentes.
        Schema::table('subareas', fn (Blueprint $table) => $table->unique(['id', 'proceso_id'], 'subareas_id_proceso_unique'));
        Schema::table('activos', fn (Blueprint $table) => $table->unique(['id', 'proceso_id'], 'activos_id_proceso_unique'));
        Schema::table('versiones_catalogo_actividad', fn (Blueprint $table) => $table->unique(['id', 'catalogo_actividad_id'], 'versiones_id_plantilla_unique'));

        Schema::table('operaciones', function (Blueprint $table) {
            $table->unsignedBigInteger('proceso_id')->nullable();
            $table->unsignedBigInteger('subarea_id')->nullable();
            $table->unsignedBigInteger('activo_id')->nullable();
            // Índices antes que las claves para que MySQL no cree índices automáticos redundantes.
            $table->index(['proceso_id', 'estado'], 'operaciones_proceso_estado_index');
            $table->index(['subarea_id', 'proceso_id'], 'operaciones_subarea_proceso_index');
            $table->index(['activo_id', 'proceso_id'], 'operaciones_activo_proceso_index');
            $table->foreign('proceso_id', 'operaciones_proceso_id_foreign')->references('id')->on('procesos')->restrictOnDelete();
            $table->foreign('subarea_id', 'operaciones_subarea_id_foreign')->references('id')->on('subareas')->restrictOnDelete();
            $table->foreign('activo_id', 'operaciones_activo_id_foreign')->references('id')->on('activos')->restrictOnDelete();
            $table->foreign(['subarea_id', 'proceso_id'], 'operaciones_subarea_proceso_foreign')
                ->references(['id', 'proceso_id'])->on('subareas')->restrictOnDelete();
            $table->foreign(['activo_id', 'proceso_id'], 'operaciones_activo_proceso_foreign')
                ->references(['id', 'proceso_id'])->on('activos')->restrictOnDelete();
        });

        Schema::table('actividades', function (Blueprint $table) {
            $table->unsignedBigInteger('catalogo_actividad_id')->nullable();
            $table->unsignedBigInteger('version_catalogo_actividad_id')->nullable();
            $table->index('catalogo_actividad_id', 'actividades_plantilla_index');
            $table->index(['version_catalogo_actividad_id', 'catalogo_actividad_id'], 'actividades_version_plantilla_index');
            $table->foreign('catalogo_actividad_id', 'actividades_plantilla_foreign')->references('id')->on('catalogo_actividades')->restrictOnDelete();
            $table->foreign('version_catalogo_actividad_id', 'actividades_version_foreign')->references('id')->on('versiones_catalogo_actividad')->restrictOnDelete();
            $table->foreign(['version_catalogo_actividad_id', 'catalogo_actividad_id'], 'actividades_version_plantilla_foreign')
                ->references(['id', 'catalogo_actividad_id'])->on('versiones_catalogo_actividad')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // MySQL elimina claves por nombre; SQLite solo por columnas (reconstruye la tabla).
        $porNombre = DB::connection($this->getConnection())->getDriverName() !== 'sqlite';
        $quitar = fn (Blueprint $table, array $columnas, string $nombre) => $table->dropForeign($porNombre ? $nombre : $columnas);

        Schema::table('actividades', function (Blueprint $table) use ($quitar) {
            $quitar($table, ['version_catalogo_actividad_id', 'catalogo_actividad_id'], 'actividades_version_plantilla_foreign');
            $quitar($table, ['version_catalogo_actividad_id'], 'actividades_version_foreign');
            $quitar($table, ['catalogo_actividad_id'], 'actividades_plantilla_foreign');
            $table->dropIndex('actividades_version_plantilla_index');
            $table->dropIndex('actividades_plantilla_index');
            $table->dropColumn(['catalogo_actividad_id', 'version_catalogo_actividad_id']);
        });

        Schema::table('operaciones', function (Blueprint $table) use ($quitar) {
            $quitar($table, ['activo_id', 'proceso_id'], 'operaciones_activo_proceso_foreign');
            $quitar($table, ['subarea_id', 'proceso_id'], 'operaciones_subarea_proceso_foreign');
            $quitar($table, ['activo_id'], 'operaciones_activo_id_foreign');
            $quitar($table, ['subarea_id'], 'operaciones_subarea_id_foreign');
            $quitar($table, ['proceso_id'], 'operaciones_proceso_id_foreign');
            $table->dropIndex('operaciones_activo_proceso_index');
            $table->dropIndex('operaciones_subarea_proceso_index');
            $table->dropIndex('operaciones_proceso_estado_index');
            $table->dropColumn(['proceso_id', 'subarea_id', 'activo_id']);
        });

        Schema::table('versiones_catalogo_actividad', fn (Blueprint $table) => $table->dropUnique('versiones_id_plantilla_unique'));
        Schema::table('activos', fn (Blueprint $table) => $table->dropUnique('activos_id_proceso_unique'));
        Schema::table('subareas', fn (Blueprint $table) => $table->dropUnique('subareas_id_proceso_unique'));
    }
};
