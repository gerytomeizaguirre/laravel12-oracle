<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M5.4: recepción técnica (conformidad) de órdenes de trabajo (RF-044/045, ARQUITECTURA §5 y §17).
 *
 * Solo crea una tabla nueva; no altera `operaciones`, `actividades` ni sus estados. Cada solicitud de recepción
 * es un registro independiente con su única decisión; las anteriores nunca se modifican al reenviar.
 *
 * - huella: SHA-256 del estado de ejecución (actividades, tareas y evidencias) al solicitar.
 * - huella_decision: la misma huella al decidir; el cierre técnico exige que el trabajo no cambie después
 *   de declararse conforme.
 * - solicitud_autorizacion_id: autorización técnica vigente al solicitar (NULL en órdenes anteriores a M5.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recepciones_orden', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operacion_id')->constrained('operaciones')->restrictOnDelete();
            $table->unsignedInteger('numero');
            $table->string('estado', 20);
            $table->char('huella', 64);
            $table->json('resumen');
            $table->text('observaciones')->nullable();
            $table->foreignId('solicitada_por_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('reenvio_de_id')->nullable()->constrained('recepciones_orden')->restrictOnDelete();
            $table->foreignId('solicitud_autorizacion_id')->nullable()->constrained('solicitudes_autorizacion')->restrictOnDelete();
            $table->foreignId('decidida_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decidida_at')->nullable();
            $table->char('huella_decision', 64)->nullable();
            $table->text('motivo_decision')->nullable();
            $table->timestamps();

            // Numeración por orden: dos solicitudes simultáneas no obtienen el mismo número.
            $table->unique(['operacion_id', 'numero'], 'recepciones_orden_numero_unico');
            $table->index(['operacion_id', 'estado']);
            $table->index(['decidida_por_id']);
        });
    }

    /** Reversión con conservación: se detiene si hay recepciones registradas. */
    public function down(): void
    {
        if (Schema::hasTable('recepciones_orden') && DB::table('recepciones_orden')->exists()) {
            throw new RuntimeException('La tabla recepciones_orden contiene historial de recepciones: no se revierte. Usa una migración correctiva hacia delante.');
        }
        Schema::dropIfExists('recepciones_orden');
    }
};
