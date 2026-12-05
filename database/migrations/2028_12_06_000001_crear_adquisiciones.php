<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adquisiciones, etapa 1 (docs/ADQUISICIONES_ETAPA1.md). Migración nueva y aditiva: solicitudes de compra, órdenes de
 * compra y recepciones; el presupuesto anual del área financia la compra (D-29) con movimientos de origen «compra».
 * Cantidades DECIMAL(12,3), precios DECIMAL(15,4) e importes DECIMAL(15,2), como M10.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitudes_compra', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('area_id')->constrained('areas');
            $table->foreignId('proceso_id')->constrained('procesos');
            $table->foreignId('solicitante_id')->constrained('users');
            $table->text('justificacion');
            $table->string('estado', 20);
            $table->foreignId('decidida_por_id')->nullable()->constrained('users');
            $table->timestamp('decidida_at')->nullable();
            $table->text('motivo_decision')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->uuid('token_envio')->unique();
            $table->timestamps();
            $table->index(['area_id', 'estado']);
            $table->index('solicitante_id');
        });

        Schema::create('lineas_solicitud_compra', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitud_compra_id')->constrained('solicitudes_compra');
            $table->unsignedSmallInteger('orden');
            $table->foreignId('material_id')->nullable()->constrained('materiales');
            $table->string('descripcion', 200);
            $table->string('unidad', 20);
            $table->decimal('cantidad', 12, 3);
            $table->unique(['solicitud_compra_id', 'orden']);
        });

        Schema::create('ordenes_compra', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('solicitud_compra_id')->constrained('solicitudes_compra');
            $table->foreignId('area_id')->constrained('areas');
            $table->foreignId('proceso_id')->constrained('procesos');
            $table->foreignId('proveedor_id')->constrained('proveedores');
            $table->foreignId('presupuesto_anual_id')->constrained('presupuestos_anuales');
            $table->foreignId('moneda_id')->constrained('monedas');
            $table->date('fecha_entrega');
            $table->text('condiciones')->nullable();
            $table->decimal('total', 15, 2);
            $table->string('estado', 20);
            $table->foreignId('emitida_por_id')->constrained('users');
            $table->timestamp('emitida_at');
            $table->foreignId('finalizada_por_id')->nullable()->constrained('users');
            $table->timestamp('finalizada_at')->nullable();
            $table->text('motivo_finalizacion')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->uuid('token_envio')->unique();
            $table->timestamps();
            $table->index(['area_id', 'estado']);
        });

        Schema::create('lineas_orden_compra', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_compra_id')->constrained('ordenes_compra');
            $table->foreignId('linea_solicitud_compra_id')->constrained('lineas_solicitud_compra');
            $table->unsignedSmallInteger('orden');
            $table->foreignId('material_id')->nullable()->constrained('materiales');
            $table->string('descripcion', 200);
            $table->string('unidad', 20);
            $table->decimal('cantidad', 12, 3);
            $table->decimal('precio_unitario', 15, 4);
            $table->decimal('importe', 15, 2);
            $table->decimal('cantidad_recibida', 12, 3)->default(0);
            $table->unique(['orden_compra_id', 'orden']);
        });

        Schema::create('recepciones_compra', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('orden_compra_id')->constrained('ordenes_compra');
            $table->boolean('conforme');
            $table->text('observaciones')->nullable();
            $table->decimal('importe', 15, 2);
            $table->foreignId('recibida_por_id')->constrained('users');
            $table->uuid('token_envio')->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->index('orden_compra_id');
        });

        Schema::create('lineas_recepcion_compra', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recepcion_compra_id')->constrained('recepciones_compra');
            $table->foreignId('linea_orden_compra_id')->constrained('lineas_orden_compra');
            $table->decimal('cantidad', 12, 3);
            $table->foreignId('movimiento_material_id')->nullable()->constrained('movimientos_material');
        });

        // Movimientos del presupuesto anual originados por una orden de compra (compromiso, gasto y liberación).
        Schema::table('movimientos_presupuesto', function (Blueprint $table) {
            $table->foreignId('orden_compra_id')->nullable()->after('proyecto_id')->constrained('ordenes_compra');
        });
    }

    public function down(): void
    {
        Schema::table('movimientos_presupuesto', function (Blueprint $table) {
            $table->dropConstrainedForeignId('orden_compra_id');
        });
        foreach (['lineas_recepcion_compra', 'recepciones_compra', 'lineas_orden_compra', 'ordenes_compra', 'lineas_solicitud_compra', 'solicitudes_compra'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
