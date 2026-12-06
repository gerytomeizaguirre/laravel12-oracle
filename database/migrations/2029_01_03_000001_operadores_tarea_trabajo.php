<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, etapa 3: una tarea puede tener varios operadores. El responsable (responsable_id) sigue siendo el
 * principal; los demás se registran aquí y tienen las mismas facultades de ejecución sobre la tarea.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tarea_trabajo_operador', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tarea_trabajo_id')->constrained('tareas_trabajo')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('asignado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['tarea_trabajo_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tarea_trabajo_operador');
    }
};
