<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan v4 (C-8): horas extra por persona y día, calculadas de sus tramos de tiempo (lo que pasa de la jornada diaria,
 * hasta el máximo diario) y su autorización: el Supervisor de la infraestructura aprueba las de un operador y el
 * Administrador las de un Supervisor. Solo agrega una tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('horas_extra', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users', indexName: 'horas_extra_user_fk')->restrictOnDelete();
            $t->date('fecha');
            $t->decimal('horas_trabajadas', 6, 2);
            $t->decimal('horas_extra', 6, 2);
            $t->decimal('horas_excedidas', 6, 2)->default(0);
            $t->string('estado', 20)->default('por_autorizar');
            $t->foreignId('decidido_por_id')->nullable()->constrained('users', indexName: 'horas_extra_decidido_fk')->restrictOnDelete();
            $t->timestamp('decidido_at')->nullable();
            $t->string('motivo', 500)->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'fecha'], 'horas_extra_persona_dia');
            $t->index(['estado', 'fecha'], 'horas_extra_estado_fecha');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('horas_extra');
    }
};
