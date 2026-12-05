<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plazos de atención (SLA) en mantenimientos correctivos (docs/SLA_MANTENIMIENTOS.md). Migración aditiva:
 * - politicas_sla.ambito: «ticket» (las versiones existentes) o «mantenimiento»; cada ámbito tiene sus propias versiones.
 * - mantenimientos.prioridad y prioridad_fijada_at: opcionales; sin valores retroactivos.
 * Columnas nulas o con valor por defecto, sin claves foráneas: no reconstruye tablas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('politicas_sla', function (Blueprint $table) {
            $table->string('ambito', 20)->default('ticket');
            $table->index(['ambito', 'prioridad', 'vigente_desde']);
        });
        Schema::table('mantenimientos', function (Blueprint $table) {
            $table->string('prioridad', 10)->nullable();
            $table->timestamp('prioridad_fijada_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mantenimientos', function (Blueprint $table) {
            $table->dropColumn(['prioridad', 'prioridad_fijada_at']);
        });
        Schema::table('politicas_sla', function (Blueprint $table) {
            $table->dropIndex(['ambito', 'prioridad', 'vigente_desde']);
            $table->dropColumn('ambito');
        });
    }
};
