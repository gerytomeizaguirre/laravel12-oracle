<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('periodos_indisponibilidad', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activo_id')->constrained('activos')->restrictOnDelete();
            $table->foreignId('abierto_activo_id')->nullable()->unique()->constrained('activos')->restrictOnDelete();
            $table->dateTime('inicio_real_at', 6);
            $table->dateTime('inicio_registrado_at', 6);
            $table->dateTime('fin_real_at', 6)->nullable();
            $table->dateTime('fin_registrado_at', 6)->nullable();
            $table->boolean('programada');
            $table->string('causa', 500);
            $table->unsignedInteger('revision')->default(1);
            $table->uuid('token_apertura')->unique();
            $table->uuid('token_cierre')->nullable()->unique();
            $table->foreignId('registrado_por_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('restablecido_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['activo_id', 'inicio_real_at']);
            $table->index(['activo_id', 'fin_real_at']);
        });
        Schema::create('correcciones_periodo_indisponibilidad', function (Blueprint $table) {
            $table->id();
            // Nombre explícito: el automático supera los 64 caracteres de MySQL/Percona.
            $table->foreignId('periodo_indisponibilidad_id')
                ->constrained('periodos_indisponibilidad', 'id', 'correcciones_periodo_indisp_periodo_foreign')->restrictOnDelete();
            $table->uuid('token_envio')->unique();
            $table->string('causa_anterior', 500);
            $table->string('causa_nueva', 500);
            $table->boolean('programada_anterior');
            $table->boolean('programada_nueva');
            $table->string('motivo', 1000);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->timestamp('created_at');
            $table->unique(['periodo_indisponibilidad_id', 'revision'], 'correcciones_periodo_revision_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('periodos_indisponibilidad')->exists() || DB::table('correcciones_periodo_indisponibilidad')->exists()) {
            throw new RuntimeException('No se revierte B-25 con períodos históricos.');
        }
        Schema::dropIfExists('correcciones_periodo_indisponibilidad');
        Schema::dropIfExists('periodos_indisponibilidad');
    }
};
