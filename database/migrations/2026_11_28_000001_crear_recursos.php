<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Catálogo de recursos (M5). Cada recurso pertenece a un área custodio; no se eliminan desde la
        // aplicación: un recurso retirado pasa a «fuera de servicio» y conserva sus reservas históricas.
        Schema::create('recursos', function (Blueprint $table) {
            $table->id();
            // Prefijo de categoría + id; se asigna tras insertar (nunca count() + 1).
            $table->string('codigo', 20)->nullable()->unique();
            $table->string('nombre', 150);
            $table->string('categoria', 20);
            $table->string('tipo', 20);
            $table->string('marca_modelo', 150)->nullable();
            $table->string('numero_serie', 100)->nullable();
            $table->unsignedInteger('cantidad_total')->default(1);
            $table->string('unidad', 20)->nullable();
            $table->string('estado', 20)->default('disponible');
            $table->foreignId('area_id');
            $table->string('ubicacion', 150)->nullable();
            $table->text('descripcion')->nullable();
            $table->foreignId('creado_por_id')->nullable();
            $table->timestamps();

            $table->index(['area_id', 'estado']);
            $table->index('categoria');
            $table->index('tipo');
            $table->index('estado');
            $table->index('creado_por_id');
            $table->foreign('area_id')->references('id')->on('areas')->restrictOnDelete();
            $table->foreign('creado_por_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recursos');
    }
};
