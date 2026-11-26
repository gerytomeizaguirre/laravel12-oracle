<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->timestamp('cerrado_at')->nullable();
        });

        Schema::create('resoluciones_ticket', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->unsignedInteger('numero');
            $table->uuid('token_envio')->unique();
            $table->foreignId('propuesta_por_id')->constrained('users')->restrictOnDelete();
            $table->text('solucion');
            $table->text('resultado');
            $table->text('observaciones')->nullable();
            $table->timestamp('created_at');
            $table->unique(['ticket_id', 'numero']);
            $table->unique(['id', 'ticket_id'], 'resoluciones_ticket_id_ticket_unique');
        });

        // Referencias a evidencias ya cargadas en el ticket: la clave compuesta impide citar evidencias de otro ticket.
        Schema::table('evidencias_ticket', function (Blueprint $table) {
            $table->unique(['id', 'ticket_id'], 'evidencias_ticket_id_ticket_unique');
        });
        Schema::create('evidencias_resolucion_ticket', function (Blueprint $table) {
            $table->foreignId('resolucion_ticket_id');
            $table->foreignId('ticket_id');
            $table->foreignId('evidencia_ticket_id');
            $table->primary(['resolucion_ticket_id', 'evidencia_ticket_id']);
            $table->index(['evidencia_ticket_id', 'ticket_id'], 'evid_resol_ticket_evidencia_index');
            $table->foreign(['resolucion_ticket_id', 'ticket_id'], 'evid_resol_ticket_resolucion_foreign')
                ->references(['id', 'ticket_id'])->on('resoluciones_ticket')->restrictOnDelete();
            $table->foreign(['evidencia_ticket_id', 'ticket_id'], 'evid_resol_ticket_evidencia_foreign')
                ->references(['id', 'ticket_id'])->on('evidencias_ticket')->restrictOnDelete();
        });

        Schema::create('verificaciones_ticket', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->foreignId('resolucion_ticket_id')->unique();
            $table->foreignId('verificada_por_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 20);
            $table->text('motivo')->nullable();
            $table->foreignId('recepcion_orden_id')->nullable()->constrained('recepciones_orden')->restrictOnDelete();
            $table->string('huella_recepcion', 64)->nullable();
            $table->timestamp('created_at');
            $table->foreign(['resolucion_ticket_id', 'ticket_id'], 'verificaciones_ticket_resolucion_foreign')
                ->references(['id', 'ticket_id'])->on('resoluciones_ticket')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('verificaciones_ticket')->exists() || DB::table('resoluciones_ticket')->exists()) {
            throw new RuntimeException('No se revierte M7.4: hay resoluciones o decisiones históricas.');
        }
        Schema::dropIfExists('verificaciones_ticket');
        Schema::dropIfExists('evidencias_resolucion_ticket');
        Schema::dropIfExists('resoluciones_ticket');
        Schema::table('evidencias_ticket', function (Blueprint $table) {
            $table->dropUnique('evidencias_ticket_id_ticket_unique');
        });
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn('cerrado_at');
        });
    }
};
