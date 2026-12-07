<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, parte 2 (subetapa 2.8, final): desaparecen las áreas, los procesos y las subáreas. Se borran sus
 * tablas, la supervisión y los aprobadores por área, los accesos por proceso, el área principal de las cuentas y el área
 * de los proyectos de infraestructura nueva. La versión reducida arranca con base vacía. Sin reversión.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('aprobadores_area');
        Schema::dropIfExists('area_supervisor');
        Schema::dropIfExists('proceso_usuario');
        Schema::dropIfExists('subareas');
        Schema::dropIfExists('procesos');

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['area_id']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_area_id_index');
            $table->dropColumn('area_id');
        });
        Schema::table('proyectos_infraestructura', function (Blueprint $table) {
            $table->dropConstrainedForeignId('area_id');
        });

        Schema::dropIfExists('areas');
    }

    public function down(): void
    {
        throw new RuntimeException('El retiro de áreas, procesos y subáreas no se revierte: restaura el respaldo previo.');
    }
};
