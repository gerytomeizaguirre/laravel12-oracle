<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Historial de cambios de fechas de cada operación. El motivo es obligatorio en ejecución y en
        // revisión (lo impone ActualizarOperacion) y opcional en borrador o planificada.
        Schema::create('operacion_reprogramaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operacion_id');
            $table->string('estado', 20);
            $table->date('fecha_inicio_anterior');
            $table->date('fecha_limite_anterior');
            $table->date('fecha_inicio_nueva');
            $table->date('fecha_limite_nueva');
            $table->text('motivo')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['operacion_id', 'created_at']);
            $table->index('user_id');
            $table->foreign('operacion_id')->references('id')->on('operaciones')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operacion_reprogramaciones');
    }
};
