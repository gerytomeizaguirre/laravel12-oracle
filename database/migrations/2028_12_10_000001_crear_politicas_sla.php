<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plazos de atención (SLA) de tickets, D-34 provisional (docs/SLA_TICKETS.md). Migración nueva y aditiva: políticas por
 * prioridad en versiones inmutables. No modifica tickets: el cumplimiento se calcula con las marcas reales existentes
 * (IndicadoresTicket) y la versión vigente cuando se fijó la prioridad.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('politicas_sla', function (Blueprint $table) {
            $table->id();
            $table->string('prioridad', 20);
            $table->unsignedInteger('horas_respuesta');
            $table->unsignedInteger('horas_resolucion');
            $table->dateTime('vigente_desde');
            $table->text('motivo');
            $table->foreignId('registrada_por_id')->constrained('users');
            $table->uuid('token_envio')->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['prioridad', 'vigente_desde']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('politicas_sla');
    }
};
