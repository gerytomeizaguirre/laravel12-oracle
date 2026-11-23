<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('areas', function (Blueprint $table) {
            $table->id();
            // Código de negocio estable: lo define el administrador y no cambia después del alta.
            $table->string('codigo', 20)->unique();
            $table->string('nombre', 120);
            $table->text('descripcion')->nullable();
            // Las áreas se desactivan; nunca se eliminan para conservar su historia.
            $table->boolean('activo')->default(true);
            $table->foreignId('responsable_id')->nullable();
            $table->foreignId('creado_por_id')->nullable();
            $table->timestamps();

            $table->index('nombre');
            $table->index('activo');
            // Índices declarados antes de las claves foráneas para que MySQL los reutilice.
            $table->index('responsable_id');
            $table->index('creado_por_id');
            $table->foreign('responsable_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('creado_por_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('areas');
    }
};
