<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('actividades', function (Blueprint $table) {
            $table->id();
            // Código de negocio derivado del identificador (ACT-AAAA-00001) en la misma transacción del alta.
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('operacion_id');
            $table->string('nombre', 150);
            $table->text('descripcion');
            // Responsable principal: operador activo del área de la operación (regla validada en la aplicación).
            $table->foreignId('responsable_id');
            $table->string('prioridad', 10);
            $table->string('estado', 20)->default('pendiente');
            // Avance manual 0–100: solo se usa cuando la actividad no tiene tareas vigentes.
            $table->unsignedTinyInteger('avance_manual')->default(0);
            $table->date('fecha_inicio');
            $table->date('fecha_limite');
            $table->timestamp('fecha_completada')->nullable();
            $table->foreignId('creado_por_id')->nullable();
            $table->timestamps();

            $table->index(['operacion_id', 'estado']);
            $table->index(['responsable_id', 'estado']);
            $table->index('creado_por_id');
            $table->index('estado');
            $table->index('prioridad');
            $table->index('fecha_limite');
            $table->index('created_at');
            // Las actividades no se eliminan: conservan su historia con la operación y el responsable.
            $table->foreign('operacion_id')->references('id')->on('operaciones')->restrictOnDelete();
            $table->foreign('responsable_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('creado_por_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('actividades');
    }
};
