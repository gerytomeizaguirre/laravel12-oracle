<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Una solicitud pendiente no es una reserva y no ocupa capacidad.
        Schema::create('solicitudes_prestamo_recurso', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recurso_id')->constrained('recursos')->restrictOnDelete();
            $table->foreignId('operacion_id')->constrained('operaciones')->restrictOnDelete();
            $table->foreignId('solicitante_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('cantidad');
            $table->dateTime('inicio');
            $table->dateTime('fin');
            $table->string('finalidad', 500);
            $table->string('estado', 24)->default('pendiente');
            $table->uuid('token_envio')->unique();
            $table->string('huella_envio', 64);
            $table->timestamps();
            $table->index(['recurso_id', 'estado', 'inicio', 'fin'], 'prestamo_recurso_estado_periodo');
            $table->index(['operacion_id', 'estado'], 'prestamo_operacion_estado');
            $table->index(['solicitante_id', 'created_at'], 'prestamo_solicitante_fecha');
        });
    }

    /** Reversión con conservación: se niega si ya hay solicitudes registradas (no se borra historia). */
    public function down(): void
    {
        if (Schema::hasTable('solicitudes_prestamo_recurso') && DB::table('solicitudes_prestamo_recurso')->exists()) {
            throw new RuntimeException('Hay solicitudes de préstamo registradas: la reversión de B-17 eliminaría historia.');
        }
        Schema::dropIfExists('solicitudes_prestamo_recurso');
    }
};
