<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, parte 2 (subetapa 2.3): el inventario pertenece solo a la infraestructura crítica. Materiales y
 * almacenes pierden el área y el proceso; los traslados apuntan a la infraestructura de destino y los conteos a la
 * infraestructura contada. La versión reducida arranca con base vacía. Sin reversión.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('materiales', function (Blueprint $table) {
            $table->dropForeign(['proceso_id']);
            $table->dropForeign(['area_id']);
        });
        Schema::table('materiales', function (Blueprint $table) {
            $table->dropIndex('materiales_area_id_activo_index');
            $table->dropIndex('materiales_proceso_id_index');
            $table->dropColumn(['proceso_id', 'area_id']);
        });

        Schema::table('almacenes', function (Blueprint $table) {
            $table->dropForeign(['area_id']);
        });
        Schema::table('almacenes', function (Blueprint $table) {
            $table->dropIndex('almacenes_area_id_activo_index');
            $table->dropColumn('area_id');
        });

        Schema::table('traslados_material', function (Blueprint $table) {
            $table->dropForeign(['area_destino_id']);
        });
        Schema::table('traslados_material', function (Blueprint $table) {
            $table->dropIndex('traslados_material_area_destino_id_estado_index');
            $table->dropColumn('area_destino_id');
        });
        Schema::table('traslados_material', function (Blueprint $table) {
            $table->foreignId('infraestructura_destino_id')->nullable()->constrained('infraestructuras_criticas')->restrictOnDelete();
            $table->index(['infraestructura_destino_id', 'estado']);
        });

        Schema::table('conteos_inventario', function (Blueprint $table) {
            $table->dropForeign(['area_id']);
        });
        Schema::table('conteos_inventario', function (Blueprint $table) {
            $table->dropIndex('conteos_inventario_area_id_estado_index');
            $table->dropColumn('area_id');
        });
        Schema::table('conteos_inventario', function (Blueprint $table) {
            $table->foreignId('infraestructura_id')->nullable()->constrained('infraestructuras_criticas')->restrictOnDelete();
            $table->index(['infraestructura_id', 'estado']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('El paso del inventario a infraestructuras no se revierte: restaura el respaldo previo.');
    }
};
