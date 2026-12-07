<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, ajuste del asesor: se retiran los reclamos a proveedores y todo el manejo de material defectuoso
 * (reportes de defecto, bloqueo de lotes y cantidades defectuosas o sustituidas en las compras). La base empieza vacía.
 * MySQL: primero las claves foráneas, después los índices y las columnas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('reclamos_proveedor');
        Schema::dropIfExists('reportes_defecto_material');

        Schema::table('lineas_orden_compra', fn (Blueprint $table) => $table->dropColumn(['cantidad_defectuosa', 'cantidad_sustituida']));
        Schema::table('lineas_recepcion_compra', fn (Blueprint $table) => $table->dropColumn('cantidad_defectuosa'));

        Schema::table('lotes_material', function (Blueprint $table) {
            $table->dropForeign(['bloqueado_por_id']);
            $table->dropForeign(['decidido_por_id']);
        });
        Schema::table('lotes_material', function (Blueprint $table) {
            $table->dropIndex(['material_id', 'estado']);
            $table->dropColumn(['estado', 'bloqueado_at', 'bloqueado_por_id', 'motivo_bloqueo', 'decidido_at', 'decidido_por_id']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('El retiro de reclamos y defectos no se revierte: la versión reducida empieza con la base vacía.');
    }
};
