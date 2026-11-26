<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M8.1 (RF-062, RF-063): ficha especializada de proyecto sobre una orden central de M5.
 *
 * - proyectos: UNA orden central por proyecto y UN proyecto por orden (UNIQUE operacion_id, NOT NULL, FK restrictiva).
 *   Proceso, subárea, activo, área, supervisor, nombre, objetivo, fechas y estado operativo viven en la orden: aquí
 *   solo se guarda lo que M5 no representa (alcance, modalidad declarada y coordinador interno opcional).
 *   Código público único derivado del identificador; token_envio único para descartar dobles envíos.
 * - versiones_proyecto: instantáneas inmutables (versión 1 al registrar, N+1 por edición) con el motivo del cambio.
 *
 * Aditiva: no altera tablas existentes. La reversión se niega si hay proyectos o versiones registradas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proyectos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 32)->nullable()->unique();
            $table->uuid('token_envio')->unique();
            $table->foreignId('operacion_id')->unique('proyectos_operacion_unique')->constrained('operaciones')->restrictOnDelete();
            $table->text('alcance');
            $table->string('modalidad', 20);
            $table->foreignId('coordinador_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['modalidad', 'created_at']);
            $table->index(['coordinador_id', 'created_at']);
        });

        Schema::create('versiones_proyecto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proyecto_id')->constrained('proyectos')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('nombre', 150);
            $table->text('objetivo');
            $table->text('alcance');
            $table->string('modalidad', 20);
            $table->foreignId('coordinador_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('fecha_inicio');
            $table->date('fecha_limite');
            $table->text('motivo')->nullable();
            $table->foreignId('registrada_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['proyecto_id', 'version']);
        });
    }

    public function down(): void
    {
        if (DB::table('proyectos')->exists() || DB::table('versiones_proyecto')->exists()) {
            throw new RuntimeException('No se revierte M8.1: existen proyectos registrados que deben conservarse.');
        }
        Schema::dropIfExists('versiones_proyecto');
        Schema::dropIfExists('proyectos');
    }
};
