<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, etapa 4: el operador pide materiales desde su tarea; el Supervisor autoriza total o parcialmente
 * (o rechaza) y entrega; el operador registra lo consumido y devuelve el sobrante, y la solicitud se cierra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitudes_material', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('tarea_trabajo_id')->constrained('tareas_trabajo')->restrictOnDelete();
            $table->foreignId('mantenimiento_id')->constrained('mantenimientos')->restrictOnDelete();
            $table->foreignId('solicitado_por_id')->constrained('users')->restrictOnDelete();
            $table->string('estado', 20);
            $table->text('motivo')->nullable();
            $table->foreignId('decidido_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decidido_at')->nullable();
            $table->text('motivo_rechazo')->nullable();
            $table->foreignId('entregado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('entregado_at')->nullable();
            $table->timestamp('cerrado_at')->nullable();
            $table->uuid('token_envio')->unique();
            $table->timestamps();
            $table->index(['mantenimiento_id', 'estado']);
            $table->index(['solicitado_por_id', 'created_at']);
        });
        Schema::create('lineas_solicitud_material', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitud_material_id')->constrained('solicitudes_material')->restrictOnDelete();
            $table->foreignId('material_id')->constrained('materiales')->restrictOnDelete();
            $table->decimal('cantidad_solicitada', 12, 3);
            $table->decimal('cantidad_autorizada', 12, 3)->nullable();
            $table->decimal('cantidad_entregada', 12, 3)->default(0);
            $table->decimal('cantidad_consumida', 12, 3)->default(0);
            $table->decimal('cantidad_devuelta', 12, 3)->default(0);
            $table->timestamps();
            $table->unique(['solicitud_material_id', 'material_id'], 'lin_sol_material_unico');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lineas_solicitud_material');
        Schema::dropIfExists('solicitudes_material');
    }
};
