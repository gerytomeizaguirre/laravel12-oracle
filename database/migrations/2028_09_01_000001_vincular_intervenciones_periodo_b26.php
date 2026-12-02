<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * B-26 (D-03 §2.5, A-08): una intervención M6.3 puede vincularse al período de indisponibilidad B-25 de su activo.
 *
 * - Columna nullable en la intervención y en sus revisiones inmutables: las intervenciones anteriores quedan sin
 *   período y conservan `indisponibilidad_minutos` como dato legado (no se convierte ni se rellena).
 * - FK restrictiva: un período vinculado no puede eliminarse. Un período puede tener varias intervenciones; cada
 *   intervención, como máximo un período.
 *
 * Aditiva: no modifica datos existentes. down() se niega si hay algún vínculo registrado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intervenciones_mantenimiento', function (Blueprint $table) {
            $table->foreignId('periodo_indisponibilidad_id')->nullable()
                ->constrained('periodos_indisponibilidad')->restrictOnDelete();
        });
        Schema::table('revisiones_intervencion', function (Blueprint $table) {
            $table->foreignId('periodo_indisponibilidad_id')->nullable()
                ->constrained('periodos_indisponibilidad')->restrictOnDelete();
        });
    }

    /** Reversión con conservación: se detiene si alguna intervención o revisión está vinculada a un período. */
    public function down(): void
    {
        if (DB::table('intervenciones_mantenimiento')->whereNotNull('periodo_indisponibilidad_id')->exists()
            || DB::table('revisiones_intervencion')->whereNotNull('periodo_indisponibilidad_id')->exists()) {
            throw new RuntimeException('No se revierte B-26: hay intervenciones vinculadas a períodos de indisponibilidad.');
        }

        // SQLite reconstruye la tabla para quitar la columna, y las FK que apuntan a las intervenciones (revisiones,
        // lecturas) fallarían en la copia intermedia. PRAGMA foreign_keys no actúa dentro de la transacción de la
        // migración; defer_foreign_keys sí: aplaza la comprobación al commit, cuando la tabla vuelve a ser consistente.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA defer_foreign_keys = ON');
        }
        Schema::table('revisiones_intervencion', function (Blueprint $table) {
            $table->dropConstrainedForeignId('periodo_indisponibilidad_id');
        });
        Schema::table('intervenciones_mantenimiento', function (Blueprint $table) {
            $table->dropConstrainedForeignId('periodo_indisponibilidad_id');
        });
    }
};
