<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, etapa 3: ciclo del mantenimiento Planificado → Aprobado → En ejecución → En revisión → Cerrado
 * (o Cancelado). Los valores guardados «programado» y «finalizado» se conservan (Planificado y Cerrado). La revisión
 * de calidad del Supervisor queda registrada con su lista de verificación; el preventivo cerrado enlaza su siguiente
 * ocurrencia (única por origen, para no duplicarla).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mantenimientos', function (Blueprint $table) {
            $table->timestamp('aprobado_at')->nullable();
            $table->foreignId('aprobado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('revision_solicitada_at')->nullable();
            $table->foreignId('mantenimiento_origen_id')->nullable()->unique()->constrained('mantenimientos')->restrictOnDelete();
        });
        Schema::create('revisiones_mantenimiento', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mantenimiento_id')->constrained('mantenimientos')->restrictOnDelete();
            $table->foreignId('revisor_id')->constrained('users')->restrictOnDelete();
            $table->boolean('conforme');
            $table->json('lista');
            $table->text('observaciones')->nullable();
            $table->timestamps();
            $table->index(['mantenimiento_id', 'created_at']);
        });
        Schema::table('tareas_trabajo', function (Blueprint $table) {
            $table->timestamp('reabierta_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tareas_trabajo', function (Blueprint $table) {
            $table->dropColumn('reabierta_at');
        });
        Schema::dropIfExists('revisiones_mantenimiento');
        Schema::table('mantenimientos', function (Blueprint $table) {
            $table->dropForeign(['mantenimiento_origen_id']);
            $table->dropUnique(['mantenimiento_origen_id']);
            $table->dropColumn('mantenimiento_origen_id');
            $table->dropConstrainedForeignId('aprobado_por_id');
            $table->dropColumn(['aprobado_at', 'revision_solicitada_at']);
        });
    }
};
