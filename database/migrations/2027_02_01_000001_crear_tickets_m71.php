<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 32)->unique();
            $table->uuid('token_envio')->unique();
            $table->string('tipo', 20);
            $table->string('titulo', 150);
            $table->text('descripcion');
            $table->foreignId('proceso_id')->constrained('procesos')->restrictOnDelete();
            $table->foreignId('subarea_id')->nullable()->constrained('subareas')->restrictOnDelete();
            $table->foreignId('activo_id')->nullable()->constrained('activos')->restrictOnDelete();
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->string('prioridad', 20)->nullable();
            $table->string('estado', 30);
            $table->foreignId('responsable_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('clasificado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('clasificado_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['proceso_id', 'estado', 'created_at']);
            $table->index(['creado_por_id', 'created_at']);
            $table->index(['responsable_id', 'created_at']);
            $table->foreign(['subarea_id', 'proceso_id'], 'tickets_subarea_proceso_foreign')
                ->references(['id', 'proceso_id'])->on('subareas')->restrictOnDelete();
            $table->foreign(['activo_id', 'proceso_id'], 'tickets_activo_proceso_foreign')
                ->references(['id', 'proceso_id'])->on('activos')->restrictOnDelete();
        });

        Schema::create('asignaciones_ticket', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->unsignedInteger('numero');
            $table->foreignId('responsable_anterior_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('responsable_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('asignado_por_id')->constrained('users')->restrictOnDelete();
            $table->text('motivo')->nullable();
            $table->timestamps();
            $table->unique(['ticket_id', 'numero']);
        });
    }

    public function down(): void
    {
        if (DB::table('tickets')->exists() || DB::table('asignaciones_ticket')->exists()) {
            throw new RuntimeException('No se revierte M7.1: existen tickets o asignaciones que deben conservarse.');
        }
        Schema::dropIfExists('asignaciones_ticket');
        Schema::dropIfExists('tickets');
    }
};
