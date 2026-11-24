<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Trazabilidad de estados de cada actividad, con el motivo exigido al cancelar.
        Schema::create('actividad_transiciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actividad_id');
            $table->string('estado_anterior', 20)->nullable();
            $table->string('estado_nuevo', 20);
            $table->text('motivo')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['actividad_id', 'created_at']);
            $table->index('user_id');
            $table->foreign('actividad_id')->references('id')->on('actividades')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('actividad_transiciones');
    }
};
