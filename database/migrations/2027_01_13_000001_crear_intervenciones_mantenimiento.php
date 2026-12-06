<?php

use Illuminate\Database\Migrations\Migration;
use App\Support\Zona;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.3: registro técnico de intervenciones e historial de correcciones.
 *
 * - Una intervención por orden de trabajo (UNIQUE operacion_id): un reenvío no crea un segundo registro.
 * - El activo, la ocurrencia y el plan de origen se fijan en el servidor a partir de la orden; ninguna referencia
 *   se borra en cascada, de modo que el registro se conserva aunque el activo o el plan se desactiven.
 * - Cada versión guardada queda en revisiones_intervencion (inmutable, UNIQUE por número) con su autor y,
 *   en las correcciones, el motivo.
 *
 * Aditiva: no modifica tablas existentes. down() se niega si hay intervenciones registradas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intervenciones_mantenimiento', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operacion_id');
            $table->foreignId('activo_id')->nullable();
            $table->foreignId('ocurrencia_mantenimiento_id')->nullable();
            $table->foreignId('plan_mantenimiento_id')->nullable();
            $table->string('tipo', 20);
            $table->string('resultado', 20);
            // Instantes en UTC; la interfaz los presenta en Zona::ZONA.
            $table->timestamp('inicio_real');
            $table->timestamp('fin_real');
            $table->foreignId('ejecutor_id');
            $table->unsignedInteger('indisponibilidad_minutos')->nullable();
            $table->text('diagnostico');
            $table->text('trabajo_realizado');
            $table->text('observaciones')->nullable();
            $table->text('recomendaciones')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('registrada_por_id');
            $table->foreignId('actualizada_por_id');
            $table->timestamps();

            $table->unique('operacion_id', 'interv_mnt_operacion_unique');
            $table->unique('ocurrencia_mantenimiento_id', 'interv_mnt_ocurrencia_unique');
            $table->index(['activo_id', 'fin_real'], 'interv_mnt_activo_fin_index');
            $table->index('plan_mantenimiento_id', 'interv_mnt_plan_index');
            $table->index('ejecutor_id', 'interv_mnt_ejecutor_index');
            $table->foreign('operacion_id', 'interv_mnt_operacion_foreign')->references('id')->on('operaciones')->restrictOnDelete();
            $table->foreign('activo_id', 'interv_mnt_activo_foreign')->references('id')->on('activos')->restrictOnDelete();
            $table->foreign('ocurrencia_mantenimiento_id', 'interv_mnt_ocurrencia_foreign')->references('id')->on('ocurrencias_mantenimiento')->restrictOnDelete();
            $table->foreign('plan_mantenimiento_id', 'interv_mnt_plan_foreign')->references('id')->on('planes_mantenimiento')->restrictOnDelete();
            $table->foreign('ejecutor_id', 'interv_mnt_ejecutor_foreign')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('registrada_por_id', 'interv_mnt_registrada_foreign')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('actualizada_por_id', 'interv_mnt_actualizada_foreign')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('revisiones_intervencion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('intervencion_mantenimiento_id');
            $table->unsignedInteger('numero');
            $table->foreignId('activo_id')->nullable();
            $table->string('tipo', 20);
            $table->string('resultado', 20);
            $table->timestamp('inicio_real');
            $table->timestamp('fin_real');
            $table->foreignId('ejecutor_id');
            $table->unsignedInteger('indisponibilidad_minutos')->nullable();
            $table->text('diagnostico');
            $table->text('trabajo_realizado');
            $table->text('observaciones')->nullable();
            $table->text('recomendaciones')->nullable();
            // Obligatorio en las correcciones (número > 1); nulo en el registro inicial.
            $table->string('motivo', 500)->nullable();
            $table->json('campos')->nullable();
            $table->foreignId('autor_id');
            $table->timestamp('created_at')->nullable();

            $table->unique(['intervencion_mantenimiento_id', 'numero'], 'rev_interv_numero_unique');
            $table->index('autor_id', 'rev_interv_autor_index');
            $table->foreign('intervencion_mantenimiento_id', 'rev_interv_intervencion_foreign')->references('id')->on('intervenciones_mantenimiento')->restrictOnDelete();
            $table->foreign('activo_id', 'rev_interv_activo_foreign')->references('id')->on('activos')->restrictOnDelete();
            $table->foreign('ejecutor_id', 'rev_interv_ejecutor_foreign')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('autor_id', 'rev_interv_autor_foreign')->references('id')->on('users')->restrictOnDelete();
        });
    }

    /** Reversión con conservación: se detiene si existe algún registro técnico. */
    public function down(): void
    {
        if (DB::table('intervenciones_mantenimiento')->exists()) {
            throw new RuntimeException('No se revierte M6.3: hay intervenciones registradas y su historial técnico debe conservarse.');
        }

        Schema::dropIfExists('revisiones_intervencion');
        Schema::dropIfExists('intervenciones_mantenimiento');
    }
};
