<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documentos del activo (docs/ACTIVOS_DOCUMENTOS_INFORME.md): garantías, manuales, fichas técnicas y certificados como
 * archivos privados. Migración nueva y aditiva. Un documento no se borra: se retira con motivo y conserva su historia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documentos_activo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activo_id')->constrained('activos');
            $table->string('tipo', 20);
            $table->string('titulo', 150);
            $table->date('vence')->nullable();
            $table->string('ruta', 500)->unique();
            $table->string('nombre_original', 255);
            $table->string('mime', 100);
            $table->unsignedBigInteger('tamano');
            $table->foreignId('subido_por_id')->constrained('users');
            $table->foreignId('retirado_por_id')->nullable()->constrained('users');
            $table->dateTime('retirado_at')->nullable();
            $table->text('motivo_retiro')->nullable();
            $table->uuid('token_envio')->unique();
            $table->timestamps();
            $table->index(['activo_id', 'retirado_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documentos_activo');
    }
};
