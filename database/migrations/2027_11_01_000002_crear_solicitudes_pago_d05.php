<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitudes_pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pago_id')->constrained('pagos')->restrictOnDelete();
            $table->foreignId('abierta_pago_id')->nullable()->unique()->constrained('pagos')->restrictOnDelete();
            $table->unsignedInteger('version_pago');
            $table->char('huella', 64);
            $table->string('estado', 20);
            $table->foreignId('solicitado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('solicitado_at');
            $table->uuid('token_envio')->unique();
            $table->foreignId('autorizado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('autorizado_at')->nullable();
            $table->uuid('token_decision')->nullable()->unique();
            $table->timestamp('desactualizado_at')->nullable();
            $table->timestamps();
            $table->index(['pago_id', 'id'], 'sol_pago_historial');
        });
    }

    public function down(): void
    {
        if (DB::table('solicitudes_pago')->exists()) {
            throw new RuntimeException('Las solicitudes de pago conservan decisiones históricas y no se revierten con datos.');
        }
        Schema::dropIfExists('solicitudes_pago');
    }
};
