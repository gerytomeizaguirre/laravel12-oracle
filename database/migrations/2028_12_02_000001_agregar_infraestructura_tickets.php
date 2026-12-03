<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2 (CRUD): «Reportar falla» desde una infraestructura crítica. Migración aditiva: el ticket M7 conserva la
 * infraestructura de la que se reportó la falla, también cuando no se conoce el activo concreto (activo_id sigue
 * siendo opcional y el proceso sigue siendo el control de acceso). Columna nula, sin rellenar tickets anteriores.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->foreignId('infraestructura_id')->nullable()->after('activo_id')
                ->constrained('infraestructuras_criticas')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('infraestructura_id');
        });
    }
};
