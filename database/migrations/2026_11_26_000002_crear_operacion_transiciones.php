<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Historial de estados de cada operación, con el motivo exigido al cancelar o devolver a ejecución.
        Schema::create('operacion_transiciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operacion_id');
            $table->string('estado_anterior', 20)->nullable();
            $table->string('estado_nuevo', 20);
            $table->text('motivo')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['operacion_id', 'created_at']);
            $table->index('user_id');
            $table->foreign('operacion_id')->references('id')->on('operaciones')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operacion_transiciones');
    }
};
