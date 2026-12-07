<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, parte 2 (subetapas 2.4 y 2.5): las solicitudes y órdenes de compra y los movimientos del
 * presupuesto anual se ubican por infraestructura crítica; desaparece la distribución porcentual por áreas (la
 * distribución por infraestructura vive en Finanzas). La versión reducida arranca con base vacía. Sin reversión.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('historial_asignaciones_presupuesto');
        Schema::dropIfExists('asignaciones_presupuesto_area');

        // El índice nuevo se crea antes de quitar el anterior: en MySQL este sostiene la clave del presupuesto.
        Schema::table('movimientos_presupuesto', function (Blueprint $table) {
            $table->foreignId('infraestructura_id')->nullable()->constrained('infraestructuras_criticas')->restrictOnDelete();
            $table->index(['presupuesto_anual_id', 'infraestructura_id', 'tipo'], 'mov_pres_infra_tipo');
        });
        Schema::table('movimientos_presupuesto', function (Blueprint $table) {
            $table->dropForeign(['area_id']);
        });
        Schema::table('movimientos_presupuesto', function (Blueprint $table) {
            $table->dropIndex('mov_pres_area_tipo');
            $table->dropColumn('area_id');
        });

        foreach (['solicitudes_compra', 'ordenes_compra'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->dropForeign(['proceso_id']);
                $table->dropForeign(['area_id']);
            });
            Schema::table($tabla, function (Blueprint $table) use ($tabla) {
                $table->dropIndex($tabla.'_area_id_estado_index');
                $table->dropColumn(['proceso_id', 'area_id']);
            });
            Schema::table($tabla, function (Blueprint $table) {
                $table->foreignId('infraestructura_id')->nullable()->constrained('infraestructuras_criticas')->restrictOnDelete();
                $table->index(['infraestructura_id', 'estado']);
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('El paso de compras y presupuesto a infraestructuras no se revierte: restaura el respaldo previo.');
    }
};
