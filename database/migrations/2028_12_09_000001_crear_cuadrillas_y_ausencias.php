<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Equipos de campo, etapa 2 (docs/EQUIPOS_CAMPO_ETAPA2.md). Migración nueva y aditiva: cuadrillas con integrantes
 * (historial de altas y bajas, un líder), y ausencias del personal. «Cuadrilla» y «líder» no son roles nuevos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cuadrillas', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->unique();
            $table->string('nombre', 150);
            $table->foreignId('area_id')->constrained('areas');
            $table->foreignId('proceso_id')->nullable()->constrained('procesos');
            $table->boolean('activo')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->uuid('token_envio')->unique();
            $table->foreignId('creado_por_id')->constrained('users');
            $table->timestamps();
            $table->index(['area_id', 'activo']);
        });

        Schema::create('cuadrilla_integrantes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cuadrilla_id')->constrained('cuadrillas');
            $table->foreignId('user_id')->constrained('users');
            $table->boolean('lider')->default(false);
            $table->dateTime('desde');
            $table->dateTime('hasta')->nullable();
            // Solo con valor mientras la pertenencia está vigente: una persona integra una sola cuadrilla a la vez.
            $table->foreignId('vigente_user_id')->nullable()->unique()->constrained('users');
            $table->foreignId('agregado_por_id')->constrained('users');
            $table->foreignId('retirado_por_id')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['cuadrilla_id', 'hasta']);
        });

        Schema::create('ausencias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('tipo', 20);
            $table->date('desde');
            $table->date('hasta');
            $table->string('nota', 500)->nullable();
            $table->foreignId('registrada_por_id')->constrained('users');
            $table->foreignId('anulada_por_id')->nullable()->constrained('users');
            $table->dateTime('anulada_at')->nullable();
            $table->text('motivo_anulacion')->nullable();
            $table->uuid('token_envio')->unique();
            $table->timestamps();
            $table->index(['user_id', 'desde', 'hasta']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ausencias');
        Schema::dropIfExists('cuadrilla_integrantes');
        Schema::dropIfExists('cuadrillas');
    }
};
