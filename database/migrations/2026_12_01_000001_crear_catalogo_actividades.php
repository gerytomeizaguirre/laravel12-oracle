<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F1.3 (M4): catálogo de actividades (plantillas), versiones inmutables con periodicidad estructurada,
 * criterios de cumplimiento por versión y aplicabilidad a proceso, subárea, tipo de activo o activo.
 * Solo crea tablas nuevas: no altera operaciones, actividades ejecutadas, tareas, F1.1, F1.2 ni M9.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Identidad estable de la plantilla. Su contenido vive en versiones; la vigente es la de mayor número.
        Schema::create('catalogo_actividades', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 30)->unique();
            $table->boolean('activo')->default(true)->index();
            $table->foreignId('creado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Versiones inmutables: editar crea una nueva; nunca se reescriben las anteriores.
        Schema::create('versiones_catalogo_actividad', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogo_actividad_id')->constrained('catalogo_actividades')->restrictOnDelete();
            $table->unsignedInteger('numero');
            $table->string('nombre', 150);
            $table->text('descripcion')->nullable();
            $table->text('objetivo')->nullable();
            $table->text('indicaciones')->nullable();
            $table->boolean('evidencia_requerida')->default(false);
            $table->string('evidencia_detalle', 500)->nullable();
            // Periodicidad estructurada (calculable), nunca texto libre: bajo_demanda | tiempo | uso | tiempo_y_uso.
            $table->string('periodicidad', 20);
            $table->string('tiempo_unidad', 10)->nullable();        // dias | semanas | meses | anios
            $table->unsignedInteger('tiempo_intervalo')->nullable();
            $table->string('uso_unidad', 30)->nullable();           // horas_funcionamiento
            $table->unsignedInteger('uso_intervalo')->nullable();
            $table->string('combinacion', 30)->nullable();          // lo_que_ocurra_primero | independientes
            $table->foreignId('creado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['catalogo_actividad_id', 'numero']);
            $table->index('periodicidad');
        });

        // Criterios de cumplimiento de cada versión (definición, no ejecución: no son tareas).
        Schema::create('criterios_version_actividad', function (Blueprint $table) {
            $table->id();
            $table->foreignId('version_id')->constrained('versiones_catalogo_actividad')->restrictOnDelete();
            $table->unsignedSmallInteger('orden');
            $table->string('descripcion', 500);
            $table->boolean('obligatorio')->default(true);
            $table->timestamps();
            $table->unique(['version_id', 'orden']);
        });

        // Aplicabilidad: una fila por alcance. Se retira (activo = false), nunca se borra.
        // clave_alcance evita duplicados de forma portable (los NULL no participan en índices únicos).
        Schema::create('aplicaciones_catalogo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogo_actividad_id')->constrained('catalogo_actividades')->restrictOnDelete();
            $table->string('nivel', 20);                            // proceso | subarea | tipo_activo | activo
            $table->foreignId('proceso_id')->constrained('procesos')->restrictOnDelete();
            $table->foreignId('subarea_id')->nullable()->constrained('subareas')->restrictOnDelete();
            $table->foreignId('tipo_activo_id')->nullable()->constrained('tipos_activo')->restrictOnDelete();
            $table->foreignId('activo_id')->nullable()->constrained('activos')->restrictOnDelete();
            $table->string('clave_alcance', 60);
            $table->boolean('activo')->default(true);
            $table->foreignId('creado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['catalogo_actividad_id', 'clave_alcance']);
            $table->index(['proceso_id', 'nivel', 'activo']);
            $table->index(['tipo_activo_id', 'activo']);
            $table->index(['activo_id', 'activo']);
            $table->index('subarea_id');
        });
    }

    // Reversibilidad estructural, solo comprobada en memoria. Borra datos NUEVOS:
    // no utilizar como mecanismo de conservación en una instalación poblada.
    public function down(): void
    {
        Schema::dropIfExists('aplicaciones_catalogo');
        Schema::dropIfExists('criterios_version_actividad');
        Schema::dropIfExists('versiones_catalogo_actividad');
        Schema::dropIfExists('catalogo_actividades');
    }
};
