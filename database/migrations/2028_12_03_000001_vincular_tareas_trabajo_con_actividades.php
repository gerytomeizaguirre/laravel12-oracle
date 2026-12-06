<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 2 de docs/RELACION_PROYECTOS_ORDENES_TAREAS.md (D1, Alternativa B): una tarea de proyecto puede vincularse con
 * una actividad M5 de la orden central de su proyecto. Ampliación pura: la columna es nullable, las tareas existentes
 * quedan sin actividad (no se infiere ningún vínculo) y las tareas de mantenimiento no la usan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tareas_trabajo', function (Blueprint $table) {
            $table->foreignId('actividad_id')->nullable()->after('proyecto_id')->constrained('actividades')->restrictOnDelete();
            $table->index(['proyecto_id', 'actividad_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('tareas_trabajo')->whereNotNull('actividad_id')->exists()) {
            throw new RuntimeException('No se revierte la vinculación: existen tareas vinculadas a actividades que deben conservarse.');
        }
        Schema::table('tareas_trabajo', function (Blueprint $table) {
            $table->dropIndex(['proyecto_id', 'actividad_id']);
            $table->dropConstrainedForeignId('actividad_id');
        });
    }
};
