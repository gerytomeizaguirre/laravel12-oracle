<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inventario, etapa 2 (docs/INVENTARIO_ETAPA2.md). Migración nueva y aditiva: almacenes, lotes con vencimiento,
 * traslados entre materiales (de la misma o de otra área) y conteos físicos. No modifica existencias ni movimientos
 * registrados: los materiales existentes quedan sin almacén y sin control de lotes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('almacenes', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->unique();
            $table->string('nombre', 150);
            $table->foreignId('area_id')->constrained('areas');
            $table->string('ubicacion', 150)->nullable();
            $table->boolean('activo')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->uuid('token_envio')->unique();
            $table->foreignId('creado_por_id')->constrained('users');
            $table->timestamps();
            $table->index(['area_id', 'activo']);
        });

        Schema::table('materiales', function (Blueprint $table) {
            $table->foreignId('almacen_id')->nullable()->after('proceso_id')->constrained('almacenes');
            $table->boolean('controla_lotes')->default(false)->after('unidad');
        });

        Schema::create('lotes_material', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_id')->constrained('materiales');
            $table->string('lote', 40);
            $table->date('vence')->nullable();
            $table->decimal('existencia', 12, 3)->default(0);
            $table->timestamps();
            $table->unique(['material_id', 'lote']);
            $table->index(['material_id', 'vence']);
        });

        Schema::create('traslados_material', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('material_origen_id')->constrained('materiales');
            $table->foreignId('area_destino_id')->constrained('areas');
            $table->foreignId('material_destino_id')->nullable()->constrained('materiales');
            $table->decimal('cantidad', 12, 3);
            $table->decimal('costo_unitario', 15, 4)->nullable();
            $table->string('estado', 20);
            $table->text('motivo');
            $table->foreignId('enviado_por_id')->constrained('users');
            $table->foreignId('recibido_por_id')->nullable()->constrained('users');
            $table->timestamp('recibido_at')->nullable();
            $table->foreignId('cancelado_por_id')->nullable()->constrained('users');
            $table->timestamp('cancelado_at')->nullable();
            $table->text('motivo_cancelacion')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->uuid('token_envio')->unique();
            $table->timestamps();
            $table->index(['area_destino_id', 'estado']);
        });

        Schema::create('conteos_inventario', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('area_id')->constrained('areas');
            $table->foreignId('almacen_id')->nullable()->constrained('almacenes');
            $table->string('estado', 20);
            $table->foreignId('creado_por_id')->constrained('users');
            $table->foreignId('presentado_por_id')->nullable()->constrained('users');
            $table->timestamp('presentado_at')->nullable();
            $table->foreignId('decidido_por_id')->nullable()->constrained('users');
            $table->timestamp('decidido_at')->nullable();
            $table->text('motivo')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->uuid('token_envio')->unique();
            $table->timestamps();
            $table->index(['area_id', 'estado']);
        });

        Schema::create('lineas_conteo_inventario', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conteo_inventario_id')->constrained('conteos_inventario');
            $table->foreignId('material_id')->constrained('materiales');
            $table->decimal('existencia_sistema', 12, 3);
            $table->decimal('cantidad_contada', 12, 3)->nullable();
            $table->unique(['conteo_inventario_id', 'material_id']);
        });

        Schema::table('movimientos_material', function (Blueprint $table) {
            $table->foreignId('traslado_material_id')->nullable()->after('mantenimiento_id')->constrained('traslados_material');
            $table->foreignId('conteo_inventario_id')->nullable()->after('traslado_material_id')->constrained('conteos_inventario');
        });

        Schema::table('lineas_conteo_inventario', function (Blueprint $table) {
            $table->foreignId('movimiento_material_id')->nullable()->constrained('movimientos_material');
        });

        // Reparto de un movimiento entre lotes (FEFO en las salidas); solo para materiales con control de lotes.
        Schema::create('movimiento_lote', function (Blueprint $table) {
            $table->id();
            $table->foreignId('movimiento_material_id')->constrained('movimientos_material');
            $table->foreignId('lote_material_id')->constrained('lotes_material');
            $table->decimal('cantidad', 12, 3);
            $table->unique(['movimiento_material_id', 'lote_material_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('movimiento_lote');
        Schema::table('lineas_conteo_inventario', fn (Blueprint $t) => $t->dropConstrainedForeignId('movimiento_material_id'));
        Schema::table('movimientos_material', function (Blueprint $table) {
            $table->dropConstrainedForeignId('conteo_inventario_id');
            $table->dropConstrainedForeignId('traslado_material_id');
        });
        Schema::dropIfExists('lineas_conteo_inventario');
        Schema::dropIfExists('conteos_inventario');
        Schema::dropIfExists('traslados_material');
        Schema::dropIfExists('lotes_material');
        Schema::table('materiales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('almacen_id');
            $table->dropColumn('controla_lotes');
        });
        Schema::dropIfExists('almacenes');
    }
};
