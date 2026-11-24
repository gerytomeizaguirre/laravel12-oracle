<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operaciones', function (Blueprint $table) {
            $table->id();
            // Código de negocio derivado del identificador (OP-AAAA-00001) en la misma transacción del alta.
            // Admite NULL solo durante ese instante; la unicidad la impone la base.
            $table->string('codigo', 20)->nullable()->unique();
            $table->string('nombre', 150);
            $table->text('objetivo');
            $table->text('descripcion')->nullable();
            $table->foreignId('area_id');
            $table->foreignId('supervisor_id');
            $table->string('prioridad', 10);
            $table->string('estado', 20)->default('borrador');
            $table->date('fecha_inicio');
            $table->date('fecha_limite');
            // Fecha real de cierre (UTC): base del indicador de puntualidad de M7.
            $table->timestamp('fecha_cierre')->nullable();
            $table->foreignId('creado_por_id')->nullable();
            $table->timestamps();

            // Índices declarados antes de las claves foráneas para que MySQL los reutilice.
            $table->index(['area_id', 'estado']);
            $table->index(['supervisor_id', 'estado']);
            $table->index('creado_por_id');
            $table->index('estado');
            $table->index('prioridad');
            $table->index('fecha_limite');
            $table->index('created_at');
            // Las operaciones no se eliminan: las áreas y cuentas referidas tampoco pueden borrarse.
            $table->foreign('area_id')->references('id')->on('areas')->restrictOnDelete();
            $table->foreign('supervisor_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('creado_por_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operaciones');
    }
};
