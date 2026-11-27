<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M11.2: tabla estándar de notificaciones de base de datos de Laravel (canal «database»), sin tabla paralela.
 * Añade `clave`, única, para la idempotencia: evento + entidad + transición/versión + destinatario. Migración aditiva;
 * la reversión se niega si ya hay notificaciones, para no perder el historial de avisos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->string('clave', 191)->nullable()->unique();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['notifiable_type', 'notifiable_id', 'read_at'], 'notifications_destinatario_leida_index');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('notifications') && DB::table('notifications')->exists()) {
            throw new RuntimeException('La tabla notifications contiene avisos: la reversión se detiene para conservar el historial.');
        }
        Schema::dropIfExists('notifications');
    }
};
