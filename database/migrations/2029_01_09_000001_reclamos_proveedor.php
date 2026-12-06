<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, etapa 5: recepción con cantidad defectuosa (separada, ligada a la compra, el proveedor y el lote,
 * nunca entra al inventario) y reclamo al proveedor: abierto, enviado, sustitución recibida, reembolso por confirmar
 * o confirmado por el Supervisor financiero, rechazado y cerrado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lineas_orden_compra', function (Blueprint $table) {
            $table->decimal('cantidad_defectuosa', 12, 3)->default(0);
            $table->decimal('cantidad_sustituida', 12, 3)->default(0);
        });
        Schema::table('lineas_recepcion_compra', function (Blueprint $table) {
            $table->decimal('cantidad_defectuosa', 12, 3)->default(0);
        });
        Schema::create('reclamos_proveedor', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('orden_compra_id')->nullable()->constrained('ordenes_compra')->restrictOnDelete();
            $table->foreignId('linea_orden_compra_id')->nullable()->constrained('lineas_orden_compra')->restrictOnDelete();
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->restrictOnDelete();
            $table->foreignId('material_id')->nullable()->constrained('materiales')->restrictOnDelete();
            $table->string('lote', 40)->nullable();
            $table->foreignId('reporte_defecto_material_id')->nullable()->constrained('reportes_defecto_material')->restrictOnDelete();
            $table->decimal('cantidad', 12, 3);
            $table->text('motivo');
            $table->string('estado', 30);
            $table->foreignId('abierto_por_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('enviado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('enviado_at')->nullable();
            $table->string('respuesta', 20)->nullable();
            $table->foreignId('respuesta_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('respuesta_at')->nullable();
            $table->decimal('cantidad_sustituida', 12, 3)->default(0);
            $table->string('lote_sustitucion', 40)->nullable();
            $table->decimal('importe_reembolso', 15, 2)->nullable();
            $table->foreignId('reembolso_confirmado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reembolso_confirmado_at')->nullable();
            $table->foreignId('cerrado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cerrado_at')->nullable();
            $table->text('observaciones')->nullable();
            $table->timestamps();
            $table->index(['orden_compra_id', 'estado']);
            $table->index(['proveedor_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reclamos_proveedor');
        Schema::table('lineas_recepcion_compra', fn (Blueprint $table) => $table->dropColumn('cantidad_defectuosa'));
        Schema::table('lineas_orden_compra', fn (Blueprint $table) => $table->dropColumn(['cantidad_defectuosa', 'cantidad_sustituida']));
    }
};
