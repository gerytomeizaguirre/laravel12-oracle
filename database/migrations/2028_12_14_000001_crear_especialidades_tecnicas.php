<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Equipos de campo: especialidades técnicas del personal (docs/PLANIFICADOR.md). Migración nueva y aditiva: catálogo
 * (Administrador) y asignación a personas (sus Supervisores). Desactivar conserva las asignaciones históricas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('especialidades', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->unique();
            $table->string('nombre', 100);
            $table->boolean('activo')->default(true);
            $table->foreignId('creado_por_id')->constrained('users');
            $table->timestamps();
        });
        Schema::create('especialidad_usuario', function (Blueprint $table) {
            $table->id();
            $table->foreignId('especialidad_id')->constrained('especialidades');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('asignado_por_id')->constrained('users');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['especialidad_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('especialidad_usuario');
        Schema::dropIfExists('especialidades');
    }
};
