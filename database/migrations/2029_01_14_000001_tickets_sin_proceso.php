<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, parte 2 (subetapa 2.6): el ticket se ubica por su activo y su infraestructura; deja de guardar el
 * proceso y la subárea. La versión reducida arranca con base vacía: no hay datos que trasladar. Sin reversión.
 */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL las identifica por su nombre; SQLite solo por sus columnas.
        $porNombre = DB::getDriverName() !== 'sqlite';
        Schema::table('tickets', function (Blueprint $table) use ($porNombre) {
            $table->dropForeign($porNombre ? 'tickets_subarea_proceso_foreign' : ['subarea_id', 'proceso_id']);
            $table->dropForeign($porNombre ? 'tickets_activo_proceso_foreign' : ['activo_id', 'proceso_id']);
            $table->dropForeign(['subarea_id']);
            $table->dropForeign(['proceso_id']);
        });
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex(['proceso_id', 'estado', 'created_at']);
            $table->dropColumn(['subarea_id', 'proceso_id']);
            $table->index(['infraestructura_id', 'estado', 'created_at']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('El retiro de procesos y subáreas no se revierte: restaura el respaldo previo.');
    }
};
