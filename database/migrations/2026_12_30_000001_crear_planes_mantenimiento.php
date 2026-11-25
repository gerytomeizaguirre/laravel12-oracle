<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.1 (RF-048): planes de mantenimiento preventivo. Solo crea una tabla nueva; no altera tablas existentes ni
 * crea ocurrencias u órdenes (eso corresponde a M6.2).
 *
 * - Alcance: proceso obligatorio, subárea opcional del mismo proceso y activo opcional del mismo proceso. Claves
 *   simples (la fila existe) y compuestas (coherencia con el proceso) hacia los índices únicos (id, proceso_id)
 *   creados en M5.1; con MATCH SIMPLE, una columna NULL no se comprueba en la compuesta.
 * - Plantilla y versión del catálogo: la versión queda fijada en el plan (las versiones son inmutables) y la
 *   clave compuesta exige que pertenezca a la plantilla indicada.
 * - Periodicidad propia del plan con las mismas columnas estructuradas de F1.3 (puede diferir de la sugerida
 *   por la plantilla). proxima_fecha la mantendrá M6.2; en M6.1 coincide con la fecha de inicio.
 * - Nombres de índices y claves ≤ 64 caracteres (MySQL/Percona 8.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('planes_mantenimiento', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 30)->unique();
            $table->string('nombre', 150);
            $table->text('descripcion')->nullable();
            $table->unsignedBigInteger('proceso_id');
            $table->unsignedBigInteger('subarea_id')->nullable();
            $table->unsignedBigInteger('activo_id')->nullable();
            $table->unsignedBigInteger('catalogo_actividad_id');
            $table->unsignedBigInteger('version_catalogo_actividad_id');
            $table->foreignId('responsable_id')->constrained('users')->restrictOnDelete();
            $table->string('periodicidad', 20);
            $table->unsignedInteger('tiempo_intervalo')->nullable();
            $table->string('tiempo_unidad', 10)->nullable();
            $table->unsignedInteger('uso_intervalo')->nullable();
            $table->string('uso_unidad', 30)->nullable();
            $table->string('combinacion', 30)->nullable();
            $table->date('fecha_inicio');
            $table->date('proxima_fecha')->nullable();
            $table->boolean('activo')->default(false);
            $table->foreignId('creado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['proceso_id', 'activo'], 'planes_mnt_proceso_activo_index');
            $table->index(['subarea_id', 'proceso_id'], 'planes_mnt_subarea_proceso_index');
            $table->index(['activo_id', 'proceso_id'], 'planes_mnt_activo_proceso_index');
            $table->index('catalogo_actividad_id', 'planes_mnt_plantilla_index');
            $table->index(['version_catalogo_actividad_id', 'catalogo_actividad_id'], 'planes_mnt_version_plantilla_index');
            $table->foreign('proceso_id', 'planes_mnt_proceso_foreign')->references('id')->on('procesos')->restrictOnDelete();
            $table->foreign('subarea_id', 'planes_mnt_subarea_foreign')->references('id')->on('subareas')->restrictOnDelete();
            $table->foreign('activo_id', 'planes_mnt_activo_foreign')->references('id')->on('activos')->restrictOnDelete();
            $table->foreign(['subarea_id', 'proceso_id'], 'planes_mnt_subarea_proceso_foreign')
                ->references(['id', 'proceso_id'])->on('subareas')->restrictOnDelete();
            $table->foreign(['activo_id', 'proceso_id'], 'planes_mnt_activo_proceso_foreign')
                ->references(['id', 'proceso_id'])->on('activos')->restrictOnDelete();
            $table->foreign('catalogo_actividad_id', 'planes_mnt_plantilla_foreign')->references('id')->on('catalogo_actividades')->restrictOnDelete();
            $table->foreign('version_catalogo_actividad_id', 'planes_mnt_version_foreign')->references('id')->on('versiones_catalogo_actividad')->restrictOnDelete();
            $table->foreign(['version_catalogo_actividad_id', 'catalogo_actividad_id'], 'planes_mnt_version_plantilla_foreign')
                ->references(['id', 'catalogo_actividad_id'])->on('versiones_catalogo_actividad')->restrictOnDelete();
        });
    }

    /** Reversión con conservación: se detiene si hay planes registrados. */
    public function down(): void
    {
        if (Schema::hasTable('planes_mantenimiento') && DB::table('planes_mantenimiento')->exists()) {
            throw new RuntimeException('La tabla planes_mantenimiento contiene planes: no se revierte. Usa una migración correctiva hacia delante.');
        }
        Schema::dropIfExists('planes_mantenimiento');
    }
};
