<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procesos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 30)->unique();
            $table->string('nombre', 150);
            $table->text('descripcion')->nullable();
            $table->foreignId('area_id')->nullable()->constrained('areas')->restrictOnDelete();
            $table->foreignId('responsable_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->boolean('activo')->default(true)->index();
            $table->foreignId('creado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('subareas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proceso_id')->constrained('procesos')->restrictOnDelete();
            $table->string('codigo', 30);
            $table->string('nombre', 150);
            $table->text('descripcion')->nullable();
            $table->foreignId('responsable_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->boolean('activo')->default(true);
            $table->foreignId('creado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['proceso_id', 'codigo']);
            $table->index(['proceso_id', 'activo']);
        });

        Schema::create('proceso_usuario', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proceso_id')->constrained('procesos')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->boolean('activo')->default(true);
            $table->timestamps();
            $table->unique(['proceso_id', 'user_id']);
            $table->index(['user_id', 'activo']);
        });
    }

    // Reversibilidad estructural, solo comprobada en memoria. Borra datos NUEVOS:
    // no utilizar como mecanismo de conservación en una instalación poblada.
    public function down(): void
    {
        Schema::dropIfExists('proceso_usuario');
        Schema::dropIfExists('subareas');
        Schema::dropIfExists('procesos');
    }
};
