<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Equipos de campo, etapa 1 (docs/EQUIPOS_CAMPO_ETAPA1.md). Migración nueva y aditiva: registro de tiempo trabajado
 * en una tarea de trabajo o en un mantenimiento. Cada fila es un tramo (inicio → fin); pausar cierra el tramo.
 * `abierto_user_id` solo tiene valor mientras el tramo está en curso: la restricción única impide que una persona tenga
 * dos cronómetros abiertos a la vez (sin solapes). Los tramos no se editan; un error se anula con motivo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registros_tiempo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('tarea_trabajo_id')->nullable()->constrained('tareas_trabajo');
            // Mantenimiento propio o el de la tarea: permite sumar horas por mantenimiento y por activo.
            $table->foreignId('mantenimiento_id')->nullable()->constrained('mantenimientos');
            $table->foreignId('proyecto_id')->nullable()->constrained('proyectos');
            $table->dateTime('inicio');
            $table->dateTime('fin')->nullable();
            $table->foreignId('abierto_user_id')->nullable()->unique()->constrained('users');
            $table->string('nota', 500)->nullable();
            $table->foreignId('anulado_por_id')->nullable()->constrained('users');
            $table->dateTime('anulado_at')->nullable();
            $table->text('motivo_anulacion')->nullable();
            $table->uuid('token_envio')->unique();
            $table->timestamps();
            $table->index(['user_id', 'inicio']);
            $table->index(['mantenimiento_id', 'inicio']);
            $table->index('tarea_trabajo_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registros_tiempo');
    }
};
