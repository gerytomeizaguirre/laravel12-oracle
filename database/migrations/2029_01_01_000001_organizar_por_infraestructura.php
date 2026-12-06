<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, etapa 1 (docs/SIGO_VERSION_REDUCIDA.md §2–§3): la infraestructura crítica pasa a ser el eje de la
 * organización y del acceso. Cada infraestructura tiene un Supervisor titular; cada operador, una infraestructura base;
 * el Supervisor financiero es una designación exclusiva sobre un Supervisor. La sustitución temporal del titular y el
 * préstamo temporal de operadores quedan registrados con su período. Ampliación pura: no borra ni infiere datos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('infraestructuras_criticas', function (Blueprint $table) {
            $table->foreignId('supervisor_id')->nullable()->after('area_id')->constrained('users')->restrictOnDelete();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('infraestructura_base_id')->nullable()->after('area_id')->constrained('infraestructuras_criticas')->restrictOnDelete();
            $table->boolean('supervisor_financiero')->default(false)->after('infraestructura_base_id');
        });

        Schema::create('sustituciones_supervisor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('infraestructura_id')->constrained('infraestructuras_criticas')->restrictOnDelete();
            $table->foreignId('titular_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('sustituto_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('inicio');
            $table->timestamp('fin');
            $table->string('motivo', 500);
            $table->foreignId('designado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('terminada_at')->nullable();
            $table->foreignId('terminada_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('motivo_termino', 500)->nullable();
            $table->timestamps();
            $table->index(['infraestructura_id', 'inicio', 'fin']);
            $table->index(['sustituto_id', 'inicio', 'fin']);
        });

        Schema::create('prestamos_operador', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operador_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('origen_id')->constrained('infraestructuras_criticas')->restrictOnDelete();
            $table->foreignId('destino_id')->constrained('infraestructuras_criticas')->restrictOnDelete();
            $table->foreignId('mantenimiento_id')->nullable()->constrained('mantenimientos')->restrictOnDelete();
            $table->foreignId('proyecto_id')->nullable()->constrained('proyectos')->restrictOnDelete();
            $table->date('inicio');
            $table->date('fin');
            $table->string('motivo', 500);
            $table->string('estado', 20);
            $table->foreignId('solicitado_por_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('decidido_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decidido_at')->nullable();
            $table->string('motivo_decision', 500)->nullable();
            $table->date('prorroga_hasta')->nullable();
            $table->foreignId('prorroga_solicitada_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('motivo_prorroga', 500)->nullable();
            $table->timestamp('finalizado_at')->nullable();
            $table->timestamps();
            $table->index(['operador_id', 'estado']);
            $table->index(['destino_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prestamos_operador');
        Schema::dropIfExists('sustituciones_supervisor');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('infraestructura_base_id');
            $table->dropColumn('supervisor_financiero');
        });
        Schema::table('infraestructuras_criticas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supervisor_id');
        });
    }
};
