<?php

use Illuminate\Database\Migrations\Migration;
use App\Support\Zona;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.4: mantenimiento correctivo sobre el modelo central de órdenes (M5); no crea un segundo sistema de órdenes.
 *
 * - ordenes_correctivas: la necesidad correctiva que originó UNA orden (UNIQUE operacion_id): falla reportada, fecha
 *   del reporte, autor (de la sesión) y origen. El reporte es inmutable; el diagnóstico evoluciona en la intervención.
 * - ticket_id: referencia opcional reservada para M7. No tiene clave foránea porque la tabla de tickets todavía no
 *   existe; la aplicación nunca la rellena. M7 añadirá la clave foránea al crear su tabla.
 * - intervenciones_mantenimiento y revisiones_intervencion: «falla detectada», versionada como el resto del contenido.
 *
 * Aditiva: no modifica datos existentes. down() se niega si hay correctivos o fallas detectadas registradas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ordenes_correctivas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operacion_id');
            $table->string('origen', 20);
            $table->unsignedBigInteger('ticket_id')->nullable();
            $table->text('falla_reportada');
            // Instante en UTC; la interfaz lo presenta en Zona::ZONA.
            $table->timestamp('fecha_reporte');
            $table->foreignId('reportado_por_id');
            $table->timestamps();

            $table->unique('operacion_id', 'ord_corr_operacion_unique');
            $table->index('ticket_id', 'ord_corr_ticket_index');
            $table->index('fecha_reporte', 'ord_corr_fecha_index');
            $table->index('reportado_por_id', 'ord_corr_reportado_index');
            $table->foreign('operacion_id', 'ord_corr_operacion_foreign')->references('id')->on('operaciones')->restrictOnDelete();
            $table->foreign('reportado_por_id', 'ord_corr_reportado_foreign')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::table('intervenciones_mantenimiento', function (Blueprint $table) {
            $table->text('falla_detectada')->nullable();
        });
        Schema::table('revisiones_intervencion', function (Blueprint $table) {
            $table->text('falla_detectada')->nullable();
        });
    }

    /** Reversión con conservación: se detiene si existe algún dato que la migración haya hecho posible. */
    public function down(): void
    {
        if (DB::table('ordenes_correctivas')->exists()
            || DB::table('intervenciones_mantenimiento')->whereNotNull('falla_detectada')->exists()
            || DB::table('revisiones_intervencion')->whereNotNull('falla_detectada')->exists()) {
            throw new RuntimeException('No se revierte M6.4: hay órdenes correctivas o fallas detectadas registradas y deben conservarse.');
        }

        Schema::table('revisiones_intervencion', fn (Blueprint $table) => $table->dropColumn('falla_detectada'));
        Schema::table('intervenciones_mantenimiento', fn (Blueprint $table) => $table->dropColumn('falla_detectada'));
        Schema::dropIfExists('ordenes_correctivas');
    }
};
