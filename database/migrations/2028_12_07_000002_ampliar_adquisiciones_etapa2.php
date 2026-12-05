<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adquisiciones, etapa 2 (docs/ADQUISICIONES_ETAPA2.md). Migración nueva y aditiva: cotizaciones por solicitud,
 * adjudicación en la orden de compra, facturas del proveedor y sus pagos. El gasto presupuestario sigue registrándose
 * al recibir (etapa 1); la factura y el pago no crean un segundo gasto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cotizaciones_compra', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('solicitud_compra_id')->constrained('solicitudes_compra');
            $table->foreignId('proveedor_id')->constrained('proveedores');
            $table->foreignId('moneda_id')->constrained('monedas');
            $table->date('validez');
            $table->unsignedSmallInteger('plazo_entrega_dias');
            $table->decimal('total', 15, 2);
            $table->text('observaciones')->nullable();
            $table->string('documento_ruta', 500)->nullable()->unique();
            $table->string('documento_nombre', 255)->nullable();
            $table->string('documento_mime', 100)->nullable();
            $table->unsignedBigInteger('documento_tamano')->nullable();
            $table->string('estado', 20);
            $table->text('motivo_descarte')->nullable();
            $table->foreignId('registrada_por_id')->constrained('users');
            $table->uuid('token_envio')->unique();
            $table->timestamps();
            $table->index(['solicitud_compra_id', 'estado']);
        });

        Schema::create('lineas_cotizacion_compra', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cotizacion_compra_id')->constrained('cotizaciones_compra');
            $table->foreignId('linea_solicitud_compra_id')->constrained('lineas_solicitud_compra');
            $table->decimal('precio_unitario', 15, 4);
            $table->decimal('importe', 15, 2);
            $table->unique(['cotizacion_compra_id', 'linea_solicitud_compra_id'], 'lineas_cotizacion_unica');
        });

        Schema::table('ordenes_compra', function (Blueprint $table) {
            $table->foreignId('cotizacion_compra_id')->nullable()->after('solicitud_compra_id')->constrained('cotizaciones_compra');
            $table->text('motivo_adjudicacion')->nullable()->after('condiciones');
        });

        Schema::create('facturas_compra', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('orden_compra_id')->constrained('ordenes_compra');
            $table->foreignId('proveedor_id')->constrained('proveedores');
            $table->string('numero', 60);
            $table->string('numero_clave', 60);
            $table->date('fecha_emision');
            $table->decimal('importe', 15, 2);
            $table->string('documento_ruta', 500)->nullable()->unique();
            $table->string('documento_nombre', 255)->nullable();
            $table->string('documento_mime', 100)->nullable();
            $table->unsignedBigInteger('documento_tamano')->nullable();
            $table->string('estado', 20);
            $table->text('motivo_anulacion')->nullable();
            $table->foreignId('registrada_por_id')->constrained('users');
            $table->foreignId('anulada_por_id')->nullable()->constrained('users');
            $table->uuid('token_envio')->unique();
            $table->timestamps();
            // Un número de factura por proveedor (sin distinguir mayúsculas ni espacios).
            $table->unique(['proveedor_id', 'numero_clave']);
            $table->index(['orden_compra_id', 'estado']);
        });

        Schema::create('pagos_compra', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('factura_compra_id')->constrained('facturas_compra');
            $table->date('fecha');
            $table->decimal('importe', 15, 2);
            $table->string('referencia', 100);
            $table->foreignId('registrado_por_id')->constrained('users');
            $table->uuid('token_envio')->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->index('factura_compra_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pagos_compra');
        Schema::dropIfExists('facturas_compra');
        Schema::table('ordenes_compra', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cotizacion_compra_id');
            $table->dropColumn('motivo_adjudicacion');
        });
        Schema::dropIfExists('lineas_cotizacion_compra');
        Schema::dropIfExists('cotizaciones_compra');
    }
};
