<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Lista simple de tareas de una actividad: heredan responsable y alcance de su actividad.
        Schema::create('tareas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actividad_id');
            $table->string('titulo', 150);
            $table->unsignedSmallInteger('orden');
            $table->string('estado', 20)->default('pendiente');
            $table->date('fecha_inicio');
            $table->date('fecha_limite');
            $table->text('motivo_cancelacion')->nullable();
            // Quién y cuándo la completó o canceló.
            $table->foreignId('cerrada_por_id')->nullable();
            $table->timestamp('cerrada_at')->nullable();
            $table->foreignId('creado_por_id')->nullable();
            $table->timestamps();

            $table->index(['actividad_id', 'estado']);
            $table->index(['actividad_id', 'orden']);
            $table->index('fecha_limite');
            $table->index('cerrada_por_id');
            $table->index('creado_por_id');
            $table->foreign('actividad_id')->references('id')->on('actividades')->restrictOnDelete();
            $table->foreign('cerrada_por_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('creado_por_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tareas');
    }
};
