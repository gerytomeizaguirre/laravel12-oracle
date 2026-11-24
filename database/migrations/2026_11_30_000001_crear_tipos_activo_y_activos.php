<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F1.2 (nuevo M3): tipos de activo, aplicabilidad tipo–proceso y activos individuales.
 * Solo crea tablas nuevas: no altera procesos, subáreas, operaciones ni recursos (M9).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tipos_activo', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 30)->unique();
            $table->string('nombre', 150);
            $table->text('descripcion')->nullable();
            $table->boolean('activo')->default(true)->index();
            $table->foreignId('creado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Aplicabilidad: qué tipos admite cada proceso. Se desactiva, nunca se borra.
        Schema::create('proceso_tipo_activo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proceso_id')->constrained('procesos')->restrictOnDelete();
            $table->foreignId('tipo_activo_id')->constrained('tipos_activo')->restrictOnDelete();
            $table->boolean('activo')->default(true);
            $table->timestamps();
            $table->unique(['proceso_id', 'tipo_activo_id']);
            $table->index(['tipo_activo_id', 'activo']);
        });

        Schema::create('activos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 30)->unique();
            $table->string('nombre', 150);
            $table->foreignId('tipo_activo_id')->constrained('tipos_activo')->restrictOnDelete();
            $table->foreignId('proceso_id')->constrained('procesos')->restrictOnDelete();
            // Opcional; su pertenencia al mismo proceso se valida en la acción con filas bloqueadas.
            $table->foreignId('subarea_id')->nullable()->constrained('subareas')->restrictOnDelete();
            $table->string('ubicacion', 200)->nullable();
            $table->string('marca', 100)->nullable();
            $table->string('modelo', 100)->nullable();
            $table->string('numero_serie', 100)->nullable();
            $table->text('descripcion')->nullable();
            $table->text('especificaciones')->nullable();
            $table->string('estado_tecnico', 30)->default('operativo')->index();
            $table->boolean('activo')->default(true);
            $table->date('fecha_puesta_servicio')->nullable();
            $table->foreignId('responsable_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('creado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['proceso_id', 'activo']);
            $table->index(['proceso_id', 'subarea_id']);
            $table->index('numero_serie');
        });
    }

    // Reversibilidad estructural, solo comprobada en memoria. Borra datos NUEVOS:
    // no utilizar como mecanismo de conservación en una instalación poblada.
    public function down(): void
    {
        Schema::dropIfExists('activos');
        Schema::dropIfExists('proceso_tipo_activo');
        Schema::dropIfExists('tipos_activo');
    }
};
