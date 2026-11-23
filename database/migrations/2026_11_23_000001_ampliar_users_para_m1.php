<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('rol', 30)->default('operador');
            // Ninguna cuenta preexistente recibe acceso automáticamente.
            $table->boolean('activo')->default(false);
            $table->string('telefono', 30)->nullable();
            $table->string('cargo', 120)->nullable();
            $table->timestamp('ultimo_acceso_at')->nullable();
            $table->index(['rol', 'activo']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['rol', 'activo']);
            $table->dropColumn(['rol', 'activo', 'telefono', 'cargo', 'ultimo_acceso_at']);
        });
    }
};
