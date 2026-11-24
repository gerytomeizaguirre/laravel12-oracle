<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Reservas de recursos para operaciones (N:M con datos propios), con actividad opcional de la
        // misma operación. El período es [inicio, fin) en UTC. La entrega efectiva («en uso») usa la
        // misma fila, sin descontar capacidad dos veces. Las reservas no se eliminan: se cancelan o liberan.
        Schema::create('reservas_recursos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('recurso_id');
            $table->foreignId('operacion_id');
            $table->foreignId('actividad_id')->nullable();
            $table->unsignedInteger('cantidad');
            $table->dateTime('inicio');
            $table->dateTime('fin');
            $table->string('estado', 20)->default('reservada');
            $table->text('motivo_cancelacion')->nullable();
            $table->foreignId('creado_por_id')->nullable();
            $table->foreignId('activada_por_id')->nullable();
            $table->timestamp('activada_at')->nullable();
            $table->foreignId('liberada_por_id')->nullable();
            $table->timestamp('liberada_at')->nullable();
            $table->foreignId('cancelada_por_id')->nullable();
            $table->timestamp('cancelada_at')->nullable();
            $table->timestamps();

            // Búsqueda de solapamientos: reservas vigentes de un recurso que intersectan un período.
            $table->index(['recurso_id', 'estado', 'inicio', 'fin']);
            $table->index(['operacion_id', 'estado']);
            $table->index('actividad_id');
            $table->index('estado');
            $table->index('inicio');
            $table->index('creado_por_id');
            $table->foreign('recurso_id')->references('id')->on('recursos')->restrictOnDelete();
            $table->foreign('operacion_id')->references('id')->on('operaciones')->restrictOnDelete();
            $table->foreign('actividad_id')->references('id')->on('actividades')->restrictOnDelete();
            $table->foreign('creado_por_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('activada_por_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('liberada_por_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('cancelada_por_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservas_recursos');
    }
};
