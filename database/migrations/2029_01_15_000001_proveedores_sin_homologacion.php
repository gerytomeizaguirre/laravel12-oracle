<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, parte 2 (subetapa 2.4): proveedores y contratistas forman un registro simple y común, sin
 * homologación ni alcance por área o proceso. La versión reducida arranca con base vacía. Sin reversión.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('alcances_homologacion');
        Schema::dropIfExists('solicitudes_homologacion');
        Schema::table('proveedores', function (Blueprint $table) {
            $table->dropConstrainedForeignId('proceso_id');
            $table->dropConstrainedForeignId('area_id');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('El retiro de la homologación de proveedores no se revierte: restaura el respaldo previo.');
    }
};
