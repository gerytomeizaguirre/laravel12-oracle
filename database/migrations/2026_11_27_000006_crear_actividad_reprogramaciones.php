<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Historial de cambios de fechas de cada actividad. El motivo es obligatorio en ejecución
        // (lo impone ActualizarActividad) y opcional en pendiente; las terminales no cambian fechas.
        Schema::create('actividad_reprogramaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actividad_id');
            $table->string('estado', 20);
            $table->date('fecha_inicio_anterior');
            $table->date('fecha_limite_anterior');
            $table->date('fecha_inicio_nueva');
            $table->date('fecha_limite_nueva');
            $table->text('motivo')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['actividad_id', 'created_at']);
            $table->index('user_id');
            $table->foreign('actividad_id')->references('id')->on('actividades')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('actividad_reprogramaciones');
    }
};
