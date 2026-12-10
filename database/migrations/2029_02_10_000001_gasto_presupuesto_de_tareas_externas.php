<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gasto en el presupuesto de las tareas de mantenimiento hechas por una empresa externa: cada movimiento generado al
 * completar la tarea (o al corregir su monto) queda ligado a ella, para no registrarlo dos veces y para que Contabilidad
 * no lo sume también como «Otros costos». Solo agrega una columna opcional: no cambia datos existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movimientos_presupuesto', function (Blueprint $t) {
            $t->foreignId('tarea_trabajo_id')->nullable()->constrained('tareas_trabajo', indexName: 'mov_pres_tarea_fk')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('movimientos_presupuesto', function (Blueprint $t) {
            $t->dropConstrainedForeignId('tarea_trabajo_id');
        });
    }
};
