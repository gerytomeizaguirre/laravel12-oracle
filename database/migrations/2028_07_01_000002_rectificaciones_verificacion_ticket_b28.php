<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Las verificaciones existentes ocupan el ciclo 1: antes solo admitían una decisión por propuesta.
        Schema::table('verificaciones_ticket', function (Blueprint $table) {
            $table->unsignedSmallInteger('ciclo')->default(1);
        });
        Schema::table('verificaciones_ticket', function (Blueprint $table) {
            $table->index(['resolucion_ticket_id', 'id'], 'verificaciones_ticket_resolucion_historial_index');
            // Una decisión por ciclo: la siguiente solo existe tras rectificar la anterior, que se conserva.
            $table->unique(['resolucion_ticket_id', 'ciclo'], 'verificaciones_ticket_resolucion_ciclo_unique');
            $table->dropUnique('verificaciones_ticket_resolucion_ticket_id_unique');
        });
        // Destino de FK compuestas; B-19 (reaperturas_ticket) crea el mismo índice con el mismo nombre.
        if (! Schema::hasIndex('verificaciones_ticket', 'verificaciones_ticket_id_ticket_unique')) {
            Schema::table('verificaciones_ticket', function (Blueprint $table) {
                $table->unique(['id', 'ticket_id'], 'verificaciones_ticket_id_ticket_unique');
            });
        }

        Schema::create('rectificaciones_verificacion_ticket', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->foreignId('verificacion_ticket_id');
            $table->uuid('token_envio')->unique();
            $table->foreignId('solicitada_por_id')->constrained('users')->restrictOnDelete();
            $table->text('motivo');
            $table->foreignId('evidencia_ticket_id')->unique();
            $table->string('estado', 20)->default('pendiente');
            $table->foreignId('decidida_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('motivo_decision')->nullable();
            $table->timestamp('decidida_at')->nullable();
            $table->timestamps();
            $table->index(['ticket_id', 'estado']);
            $table->index(['verificacion_ticket_id', 'estado'], 'rectificaciones_verificacion_estado_index');
            $table->foreign(['verificacion_ticket_id', 'ticket_id'], 'rectificaciones_verificacion_ticket_foreign')
                ->references(['id', 'ticket_id'])->on('verificaciones_ticket')->restrictOnDelete();
            $table->foreign(['evidencia_ticket_id', 'ticket_id'], 'rectificaciones_evidencia_ticket_foreign')
                ->references(['id', 'ticket_id'])->on('evidencias_ticket')->restrictOnDelete();
        });

        // Integración B-19/B-28: la rectificación autorizada abre un ciclo en reaperturas_ticket (origen
        // «rectificacion») ligado a su solicitud. El índice único impide dos ciclos por una misma rectificación.
        // Requiere la migración 2028_07_01_000001 (B-19/B-20), que se ejecuta antes por su nombre.
        Schema::table('reaperturas_ticket', function (Blueprint $table) {
            $table->foreignId('rectificacion_verificacion_ticket_id')->nullable()
                ->unique('reaperturas_ticket_rectificacion_unique');
            $table->foreign('rectificacion_verificacion_ticket_id', 'reaperturas_ticket_rectificacion_foreign')
                ->references('id')->on('rectificaciones_verificacion_ticket')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('rectificaciones_verificacion_ticket')->exists()
            || DB::table('verificaciones_ticket')->select('resolucion_ticket_id')->groupBy('resolucion_ticket_id')
                ->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('No se revierte B-28: existe historial de rectificación o verificaciones sucesivas.');
        }
        Schema::table('reaperturas_ticket', function (Blueprint $table) {
            $table->dropUnique('reaperturas_ticket_rectificacion_unique');
        });
        Schema::table('reaperturas_ticket', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rectificacion_verificacion_ticket_id');
        });
        Schema::dropIfExists('rectificaciones_verificacion_ticket');
        Schema::table('verificaciones_ticket', function (Blueprint $table) {
            $table->unique('resolucion_ticket_id');
        });
        Schema::table('verificaciones_ticket', function (Blueprint $table) {
            $table->dropIndex('verificaciones_ticket_resolucion_historial_index');
            $table->dropUnique('verificaciones_ticket_resolucion_ciclo_unique');
            // Si existe reaperturas_ticket (B-19), su FK compuesta sigue necesitando este índice.
            if (! Schema::hasTable('reaperturas_ticket')) {
                $table->dropUnique('verificaciones_ticket_id_ticket_unique');
            }
        });
        Schema::table('verificaciones_ticket', function (Blueprint $table) {
            $table->dropColumn('ciclo');
        });
    }
};
