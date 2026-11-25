<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M5.3: planificación y autorización de órdenes de trabajo (RF-039–042, ARQUITECTURA §5 y §16).
 *
 * Solo crea tablas nuevas; no altera `operaciones`, `actividades` ni sus estados. El estado de autorización
 * de una orden se deriva de sus solicitudes, por lo que las órdenes anteriores quedan sin solicitudes y
 * conservan su comportamiento si ya estaban iniciadas.
 *
 * - aprobadores_area: capacidad explícita (no un rol) de decidir autorizaciones técnicas de las órdenes de
 *   un área, designada por el Administrador entre los supervisores del área. Revocar desactiva sin borrar.
 * - solicitudes_autorizacion: una fila por solicitud (revisión numerada por orden y tipo) con la huella y
 *   la copia del alcance solicitado, solicitante, observaciones y, cuando existe, la única decisión.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aprobadores_area', function (Blueprint $table) {
            $table->id();
            $table->foreignId('area_id')->constrained('areas')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->boolean('activo')->default(true);
            $table->foreignId('designado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revocado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revocado_at')->nullable();
            $table->timestamps();

            $table->unique(['area_id', 'user_id'], 'aprobadores_area_unico');
            $table->index(['user_id', 'activo']);
        });

        Schema::create('solicitudes_autorizacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operacion_id')->constrained('operaciones')->restrictOnDelete();
            $table->string('tipo', 20);
            $table->unsignedInteger('numero');
            $table->string('estado', 20);
            // SHA-256 del alcance autorizable; la copia permite consultar qué versión se solicitó.
            $table->char('huella', 64);
            $table->json('alcance');
            $table->text('observaciones')->nullable();
            $table->foreignId('solicitada_por_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('reenvio_de_id')->nullable()->constrained('solicitudes_autorizacion')->restrictOnDelete();
            $table->foreignId('decidida_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decidida_at')->nullable();
            $table->text('motivo_decision')->nullable();
            $table->timestamps();

            // Numeración por orden y tipo: dos solicitudes simultáneas no obtienen el mismo número.
            $table->unique(['operacion_id', 'tipo', 'numero'], 'solicitudes_autorizacion_numero_unico');
            $table->index(['operacion_id', 'tipo', 'estado']);
            $table->index(['decidida_por_id']);
        });
    }

    /**
     * Reversión con conservación: solo elimina las tablas si están vacías. Con solicitudes o designaciones
     * registradas se detiene, porque borrarlas perdería el historial de autorizaciones.
     */
    public function down(): void
    {
        foreach (['solicitudes_autorizacion', 'aprobadores_area'] as $tabla) {
            if (Schema::hasTable($tabla) && DB::table($tabla)->exists()) {
                throw new RuntimeException("La tabla {$tabla} contiene historial de autorizaciones: no se revierte. Usa una migración correctiva hacia delante.");
            }
        }
        Schema::dropIfExists('solicitudes_autorizacion');
        Schema::dropIfExists('aprobadores_area');
    }
};
