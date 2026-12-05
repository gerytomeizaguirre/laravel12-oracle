<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inventario de consumo, etapa 1 (docs/INVENTARIO_CONSUMO_ETAPA1.md). Migración nueva y aditiva: no toca recursos ni
 * reservas de M9. Un material es un consumible custodiado por un área (D-31); su existencia es el resultado del libro de
 * movimientos, que no se edita ni se borra. Cantidades DECIMAL(12,3) y costos DECIMAL(15,4), como M10 (Dinero).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('materiales', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->unique();
            $table->string('nombre', 150);
            $table->string('unidad', 20);
            $table->foreignId('area_id')->constrained('areas');
            $table->foreignId('proceso_id')->nullable()->constrained('procesos');
            $table->string('ubicacion', 150)->nullable();
            $table->text('descripcion')->nullable();
            $table->decimal('existencia', 12, 3)->default(0);
            $table->decimal('stock_minimo', 12, 3)->nullable();
            $table->decimal('punto_reorden', 12, 3)->nullable();
            // D-30: costo promedio ponderado en la moneda del material; null hasta la primera entrada valorada.
            $table->foreignId('moneda_id')->constrained('monedas');
            $table->decimal('costo_promedio', 15, 4)->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamp('inactivado_at')->nullable();
            $table->foreignId('inactivado_por_id')->nullable()->constrained('users');
            $table->unsignedInteger('version')->default(1);
            $table->uuid('token_envio')->unique();
            $table->foreignId('creado_por_id')->constrained('users');
            $table->timestamps();
            $table->index(['area_id', 'activo']);
            $table->index('proceso_id');
        });

        Schema::create('movimientos_material', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_id')->constrained('materiales');
            $table->string('tipo', 20);
            $table->decimal('cantidad', 12, 3);
            $table->decimal('existencia_resultante', 12, 3);
            $table->decimal('costo_unitario', 15, 4)->nullable();
            $table->decimal('costo_promedio_resultante', 15, 4)->nullable();
            // Contexto del consumo o la devolución: una actividad de M5 o un mantenimiento de M6 (exactamente uno).
            $table->foreignId('actividad_id')->nullable()->constrained('actividades');
            $table->foreignId('mantenimiento_id')->nullable()->constrained('mantenimientos');
            $table->string('referencia', 100)->nullable();
            $table->text('motivo')->nullable();
            $table->foreignId('actor_id')->constrained('users');
            $table->uuid('token_envio')->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['material_id', 'id']);
            $table->index('actividad_id');
            $table->index('mantenimiento_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('movimientos_material');
        Schema::dropIfExists('materiales');
    }
};
