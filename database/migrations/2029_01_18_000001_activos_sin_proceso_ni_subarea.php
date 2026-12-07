<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Versión reducida: el activo pertenece a una infraestructura y los tipos son globales. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activos', function (Blueprint $table) {
            $table->dropForeign(['subarea_id']);
            $table->dropForeign(['proceso_id']);
        });
        Schema::table('activos', function (Blueprint $table) {
            $table->dropUnique('activos_id_proceso_unique');
            $table->dropIndex(['proceso_id', 'activo']);
            $table->dropIndex(['proceso_id', 'subarea_id']);
            $table->dropColumn(['subarea_id', 'proceso_id']);
        });

        Schema::table('infraestructuras_criticas', function (Blueprint $table) {
            $table->dropForeign(['subarea_id']);
            $table->dropForeign(['area_id']);
        });
        Schema::table('infraestructuras_criticas', function (Blueprint $table) {
            $table->dropIndex(['area_id', 'estado']);
            $table->dropColumn(['subarea_id', 'area_id']);
        });

        Schema::drop('proceso_tipo_activo');
    }

    public function down(): void
    {
        throw new RuntimeException('El retiro de procesos y subáreas no se revierte: restaura el respaldo previo.');
    }
};
