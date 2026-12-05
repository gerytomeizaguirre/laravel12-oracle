<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Permiso de trabajo (D-36 provisional; docs/PERMISO_TRABAJO.md). Migración nueva y aditiva:
 * - una plantilla de inspección puede ser el permiso de trabajo de su tipo de activo;
 * - `inspecciones_mantenimiento` vincula una inspección con el mantenimiento que habilita. Es una tabla aparte para no
 *   alterar `inspecciones`, que es inmutable y está protegida con triggers (en SQLite, agregarle una clave foránea
 *   reconstruiría la tabla y borraría esos triggers). El vínculo no forma parte de la huella de integridad.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plantillas_inspeccion', function (Blueprint $table) {
            $table->boolean('permiso_trabajo')->default(false)->after('activa');
        });
        Schema::create('inspecciones_mantenimiento', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inspeccion_id')->unique()->constrained('inspecciones')->restrictOnDelete();
            $table->foreignId('mantenimiento_id')->constrained('mantenimientos')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index('mantenimiento_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inspecciones_mantenimiento');
        Schema::table('plantillas_inspeccion', function (Blueprint $table) {
            $table->dropColumn('permiso_trabajo');
        });
    }
};
