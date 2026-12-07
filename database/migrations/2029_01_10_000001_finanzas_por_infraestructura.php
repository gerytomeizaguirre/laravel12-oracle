<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, etapa 6: el Supervisor financiero distribuye el presupuesto institucional entre las
 * infraestructuras (puede quedar saldo sin distribuir), propone reasignaciones que el Supervisor de origen aprueba
 * total o parcialmente (o rechaza) y ejecuta, y cierra el ejercicio: los saldos vuelven al presupuesto institucional.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('presupuestos_anuales', function (Blueprint $table) {
            $table->string('estado', 20)->default('abierto');
            $table->timestamp('cerrado_at')->nullable();
            $table->foreignId('cerrado_por_id')->nullable()->constrained('users')->restrictOnDelete();
        });
        Schema::create('asignaciones_presupuesto_infraestructura', function (Blueprint $table) {
            $table->id();
            // Nombres explícitos: los implícitos superan los 64 caracteres que admite MySQL.
            $table->foreignId('presupuesto_anual_id')->constrained('presupuestos_anuales', indexName: 'asig_pres_infra_presupuesto_foreign')->restrictOnDelete();
            $table->foreignId('infraestructura_id')->constrained('infraestructuras_criticas', indexName: 'asig_pres_infra_infraestructura_foreign')->restrictOnDelete();
            $table->decimal('monto', 15, 2);
            $table->foreignId('asignado_por_id')->constrained('users')->restrictOnDelete();
            $table->decimal('saldo_devuelto', 15, 2)->nullable();
            $table->timestamps();
            $table->unique(['presupuesto_anual_id', 'infraestructura_id'], 'asig_pres_infra_unica');
        });
        Schema::create('reasignaciones_presupuesto', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('presupuesto_anual_id')->constrained('presupuestos_anuales')->restrictOnDelete();
            $table->foreignId('origen_infraestructura_id')->constrained('infraestructuras_criticas')->restrictOnDelete();
            $table->foreignId('destino_infraestructura_id')->constrained('infraestructuras_criticas')->restrictOnDelete();
            $table->decimal('monto_propuesto', 15, 2);
            $table->decimal('monto_aprobado', 15, 2)->nullable();
            $table->string('estado', 20);
            $table->text('motivo');
            $table->foreignId('propuesto_por_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('decidido_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decidido_at')->nullable();
            $table->text('motivo_decision')->nullable();
            $table->foreignId('ejecutado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('ejecutado_at')->nullable();
            $table->timestamps();
            $table->index(['presupuesto_anual_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reasignaciones_presupuesto');
        Schema::dropIfExists('asignaciones_presupuesto_infraestructura');
        Schema::table('presupuestos_anuales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cerrado_por_id');
            $table->dropColumn(['estado', 'cerrado_at']);
        });
    }
};
