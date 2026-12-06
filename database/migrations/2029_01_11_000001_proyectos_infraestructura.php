<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, etapa 7: proyectos para crear una infraestructura nueva (los crea y recibe el Administrador, con
 * presupuesto institucional que asigna el Supervisor financiero) o dentro de una existente (los crea y recibe su
 * Supervisor, con el presupuesto de esa infraestructura). Internos, externos o híbridos; cada tarea indica si la hace
 * personal propio o un contratista. Las tablas de proyectos anteriores (orden central) se retiran en la limpieza final.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proyectos_infraestructura', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->string('nombre', 150);
            $table->text('descripcion')->nullable();
            $table->string('alcance', 20);
            $table->string('modalidad', 20);
            $table->foreignId('infraestructura_id')->nullable()->constrained('infraestructuras_criticas')->restrictOnDelete();
            $table->foreignId('area_id')->nullable()->constrained('areas')->restrictOnDelete();
            $table->string('nueva_codigo', 30)->nullable();
            $table->string('nueva_nombre', 150)->nullable();
            $table->string('nueva_criticidad', 20)->nullable();
            $table->foreignId('supervisor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('presupuesto_anual_id')->nullable()->constrained('presupuestos_anuales')->restrictOnDelete();
            $table->decimal('presupuesto_monto', 15, 2)->nullable();
            $table->foreignId('contratista_id')->nullable()->constrained('proveedores')->restrictOnDelete();
            $table->string('contrato', 150)->nullable();
            $table->string('estado', 20);
            $table->text('motivo_cancelacion')->nullable();
            $table->decimal('saldo_devuelto', 15, 2)->nullable();
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('cerrado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cerrado_at')->nullable();
            $table->timestamps();
            $table->index(['infraestructura_id', 'estado']);
            $table->index(['supervisor_id', 'estado']);
        });
        Schema::table('tareas_trabajo', function (Blueprint $table) {
            $table->foreignId('proyecto_infraestructura_id')->nullable()->constrained('proyectos_infraestructura')->restrictOnDelete();
            $table->string('ejecutor', 20)->default('propio');
            $table->foreignId('contratista_id')->nullable()->constrained('proveedores')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tareas_trabajo', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contratista_id');
            $table->dropConstrainedForeignId('proyecto_infraestructura_id');
            $table->dropColumn('ejecutor');
        });
        Schema::dropIfExists('proyectos_infraestructura');
    }
};
