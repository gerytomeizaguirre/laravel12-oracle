<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2 (proyectos híbridos): justificación de la ejecución mixta. Migración aditiva: columnas nulas en la ficha y en
 * cada versión inmutable, sin rellenar datos históricos (un proyecto mixto anterior queda sin justificación y la ficha
 * pide completarla antes de planificar o iniciar). No cambia ninguna otra columna ni restricción.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proyectos', function (Blueprint $table) {
            $table->text('justificacion_mixta')->nullable()->after('modalidad');
        });
        Schema::table('versiones_proyecto', function (Blueprint $table) {
            $table->text('justificacion_mixta')->nullable()->after('modalidad');
        });
    }

    public function down(): void
    {
        Schema::table('versiones_proyecto', function (Blueprint $table) {
            $table->dropColumn('justificacion_mixta');
        });
        Schema::table('proyectos', function (Blueprint $table) {
            $table->dropColumn('justificacion_mixta');
        });
    }
};
