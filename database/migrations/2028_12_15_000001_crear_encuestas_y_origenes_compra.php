<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Encuesta de satisfacción del ticket y solicitud de compra desde el trabajo (docs/SATISFACCION_COMPRA_DESDE_TRABAJO.md).
 * Migración nueva y aditiva: dos tablas nuevas; no altera tickets, mantenimientos ni solicitudes de compra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('encuestas_ticket', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->unique()->constrained('tickets')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users');
            // Fotografía al responder: quién atendió y en qué proceso, para el informe aunque el ticket cambie después.
            $table->foreignId('responsable_id')->nullable()->constrained('users');
            $table->foreignId('proceso_id')->constrained('procesos');
            $table->unsignedTinyInteger('calificacion');
            $table->text('comentario')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['proceso_id', 'created_at']);
        });

        Schema::create('origenes_solicitud_compra', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitud_compra_id')->unique()->constrained('solicitudes_compra')->restrictOnDelete();
            $table->foreignId('ticket_id')->nullable()->constrained('tickets')->restrictOnDelete();
            $table->foreignId('mantenimiento_id')->nullable()->constrained('mantenimientos')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index('ticket_id');
            $table->index('mantenimiento_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('origenes_solicitud_compra');
        Schema::dropIfExists('encuestas_ticket');
    }
};
