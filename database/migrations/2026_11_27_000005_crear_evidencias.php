<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Evidencias privadas. En M4 pertenecen a una actividad; M6 añadirá su vínculo con incidencias.
        // El archivo vive en el disco privado con nombre generado y solo se entrega por descarga autorizada.
        Schema::create('evidencias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actividad_id');
            $table->foreignId('user_id')->nullable();
            $table->string('nombre_original', 255);
            $table->string('ruta', 255)->unique();
            $table->string('mime', 100);
            $table->unsignedInteger('tamano');
            $table->timestamp('created_at')->nullable();

            $table->index(['actividad_id', 'created_at']);
            $table->index('user_id');
            $table->foreign('actividad_id')->references('id')->on('actividades')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('evidencias');
    }
};
