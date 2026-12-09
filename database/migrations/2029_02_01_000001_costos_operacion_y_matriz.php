<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Costos de operación, matriz de activos críticos y disparadores por uso (plan v4, docs/PLAN_COSTOS_MATRIZ.md):
 * - tarifa por hora de cada usuario y tarifa congelada en cada registro de tiempo;
 * - tareas de mantenimiento con personal interno o empresa externa (monto de contratación) y sin responsable aún;
 * - período de la matriz como texto, días de la semana y disparador por tiempo, por uso o lo que ocurra primero;
 * - ejecución calculada al cerrar (interna, externa o mixta) para la comparación;
 * - materiales pedidos y consumidos en proyectos de infraestructura.
 * Solo agrega columnas o permite nulos: no borra ni renombra nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->decimal('tarifa_hora', 12, 2)->nullable()->after('cargo');
        });

        Schema::table('registros_tiempo', function (Blueprint $t) {
            $t->decimal('tarifa_hora', 12, 2)->nullable()->after('fin');
        });

        Schema::table('tareas_trabajo', function (Blueprint $t) {
            $t->unsignedBigInteger('responsable_id')->nullable()->change();
            $t->string('periodo_texto', 120)->nullable();
            $t->decimal('costo_contratacion', 14, 2)->nullable();
        });

        Schema::table('mantenimientos', function (Blueprint $t) {
            $t->string('periodo_texto', 120)->nullable();
            $t->string('dias_semana', 20)->nullable();
            $t->string('disparador', 20)->default('tiempo');
            $t->foreignId('medidor_id')->nullable()->constrained('medidores', indexName: 'mantenimientos_medidor_fk')->nullOnDelete();
            $t->decimal('intervalo_uso', 14, 3)->nullable();
            $t->decimal('uso_referencia', 14, 3)->nullable();
            $t->string('ejecucion', 10)->nullable();
            $t->index(['tipo', 'ejecucion'], 'mantenimientos_tipo_ejecucion_idx');
        });

        Schema::table('movimientos_material', function (Blueprint $t) {
            $t->foreignId('proyecto_infraestructura_id')->nullable()
                ->constrained('proyectos_infraestructura', indexName: 'movimientos_material_proyecto_fk')->restrictOnDelete();
        });

        Schema::table('solicitudes_material', function (Blueprint $t) {
            $t->unsignedBigInteger('mantenimiento_id')->nullable()->change();
            $t->foreignId('proyecto_infraestructura_id')->nullable()
                ->constrained('proyectos_infraestructura', indexName: 'solicitudes_material_proyecto_fk')->restrictOnDelete();
            $t->foreignId('infraestructura_origen_id')->nullable()
                ->constrained('infraestructuras_criticas', indexName: 'solicitudes_material_origen_fk')->restrictOnDelete();
        });
    }

    /** Quita solo lo agregado; los nulos permitidos se conservan (puede haber filas que ya los usan). */
    public function down(): void
    {
        Schema::table('solicitudes_material', function (Blueprint $t) {
            $t->dropForeign('solicitudes_material_origen_fk');
            $t->dropForeign('solicitudes_material_proyecto_fk');
            $t->dropColumn(['infraestructura_origen_id', 'proyecto_infraestructura_id']);
        });
        Schema::table('movimientos_material', function (Blueprint $t) {
            $t->dropForeign('movimientos_material_proyecto_fk');
            $t->dropColumn('proyecto_infraestructura_id');
        });
        Schema::table('mantenimientos', function (Blueprint $t) {
            $t->dropIndex('mantenimientos_tipo_ejecucion_idx');
            $t->dropForeign('mantenimientos_medidor_fk');
            $t->dropColumn(['periodo_texto', 'dias_semana', 'disparador', 'medidor_id', 'intervalo_uso', 'uso_referencia', 'ejecucion']);
        });
        Schema::table('tareas_trabajo', function (Blueprint $t) {
            $t->dropColumn(['periodo_texto', 'costo_contratacion']);
        });
        Schema::table('registros_tiempo', function (Blueprint $t) {
            $t->dropColumn('tarifa_hora');
        });
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('tarifa_hora');
        });
    }
};
