<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, etapa 4: reporte de material defectuoso. Reportarlo bloquea todo el lote; el Supervisor lo libera
 * o confirma el defecto (el lote queda defectuoso y, en la etapa 5, da lugar a un reclamo al proveedor).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reportes_defecto_material', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('lote_material_id')->constrained('lotes_material')->restrictOnDelete();
            $table->foreignId('tarea_trabajo_id')->nullable()->constrained('tareas_trabajo')->restrictOnDelete();
            $table->foreignId('reportado_por_id')->constrained('users')->restrictOnDelete();
            $table->text('descripcion');
            $table->string('evidencia_ruta')->nullable();
            $table->string('evidencia_nombre')->nullable();
            $table->string('estado', 20);
            $table->foreignId('decidido_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decidido_at')->nullable();
            $table->text('motivo_decision')->nullable();
            $table->timestamps();
            $table->index(['lote_material_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reportes_defecto_material');
    }
};
