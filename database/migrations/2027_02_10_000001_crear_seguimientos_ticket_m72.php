<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seguimientos_ticket', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->uuid('token_envio')->nullable()->unique();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('tipo', 20);
            $table->text('nota');
            $table->string('estado_anterior', 30)->nullable();
            $table->string('estado_nuevo', 30)->nullable();
            $table->timestamp('created_at');
            $table->unique(['id', 'ticket_id'], 'seguimientos_ticket_id_ticket_unique');
            $table->index(['ticket_id', 'created_at', 'id']);
        });

        Schema::create('evidencias_ticket', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->foreignId('seguimiento_ticket_id')->unique();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('nombre_original', 255);
            $table->string('ruta', 500)->unique();
            $table->string('mime', 100);
            $table->unsignedBigInteger('tamano');
            $table->timestamp('created_at');
            $table->foreign(['seguimiento_ticket_id', 'ticket_id'], 'evidencias_ticket_seguimiento_foreign')
                ->references(['id', 'ticket_id'])->on('seguimientos_ticket')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('evidencias_ticket')->exists() || DB::table('seguimientos_ticket')->exists()) {
            throw new RuntimeException('No se revierte M7.2: existen seguimientos o evidencias que deben conservarse.');
        }
        Schema::dropIfExists('evidencias_ticket');
        Schema::dropIfExists('seguimientos_ticket');
    }
};
