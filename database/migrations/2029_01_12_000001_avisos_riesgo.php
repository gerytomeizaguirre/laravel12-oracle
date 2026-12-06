<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, etapa 8: aviso de riesgo predictivo de un medidor (regresión lineal en Python sobre sus lecturas).
 * Un solo aviso abierto por medidor; el Supervisor programa un mantenimiento predictivo o lo descarta con motivo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('avisos_riesgo', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('medidor_id')->constrained('medidores')->restrictOnDelete();
            $table->foreignId('activo_id')->constrained('activos')->restrictOnDelete();
            $table->string('umbral', 10);
            $table->decimal('valor_umbral', 16, 3);
            $table->date('fecha_estimada');
            $table->decimal('dias_hasta', 10, 2);
            $table->decimal('error_dias', 10, 2)->nullable();
            $table->decimal('r2', 6, 4);
            $table->string('confianza', 10);
            $table->decimal('pendiente', 16, 6);
            $table->unsignedInteger('observaciones');
            $table->string('estado', 20);
            $table->foreignId('mantenimiento_id')->nullable()->constrained('mantenimientos')->restrictOnDelete();
            $table->foreignId('decidido_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decidido_at')->nullable();
            $table->text('motivo')->nullable();
            $table->timestamps();
            $table->index(['medidor_id', 'estado']);
            $table->index(['activo_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('avisos_riesgo');
    }
};
