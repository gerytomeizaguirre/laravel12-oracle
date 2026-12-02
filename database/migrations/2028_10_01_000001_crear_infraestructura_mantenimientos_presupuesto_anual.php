<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Orientación de infraestructura crítica y mantenimiento (demostración académica, migración aditiva).
 *
 * - infraestructuras_criticas: Área → Subárea (opcional) → Infraestructura crítica → Activos (activos.infraestructura_id).
 * - mantenimientos: núcleo operativo sobre activos existentes (preventivo, correctivo, predictivo), con periodicidad
 *   del plan de ejecución, responsable, costos y eliminación lógica con motivo.
 * - tareas_trabajo: tareas que pertenecen obligatoriamente a un mantenimiento o a un proyecto (nunca independientes).
 * - eventos_mantenimiento: historial de ejecución del mantenimiento y de sus tareas.
 * - presupuestos_anuales, asignaciones_presupuesto_area, historial_asignaciones_presupuesto y movimientos_presupuesto:
 *   presupuesto institucional del año distribuido por porcentaje entre áreas y estado de cuenta tipado.
 * - activos.token_publico y reportes_publicos: reporte de fallas sin sesión mediante el QR del activo.
 * - obras_proyecto: ubicación prevista e infraestructura resultante de un proyecto de construcción.
 *
 * No modifica ni elimina tablas ni datos existentes. down() solo retira lo añadido aquí.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('infraestructuras_criticas', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 30)->unique();
            $table->string('nombre', 150);
            $table->foreignId('area_id')->constrained('areas')->restrictOnDelete();
            $table->foreignId('subarea_id')->nullable()->constrained('subareas')->restrictOnDelete();
            $table->string('ubicacion', 200)->nullable();
            $table->text('descripcion')->nullable();
            $table->string('criticidad', 10);
            $table->string('estado', 20)->default('operativa');
            $table->foreignId('creado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['area_id', 'estado']);
        });

        Schema::table('activos', function (Blueprint $table) {
            $table->foreignId('infraestructura_id')->nullable()->after('subarea_id')->constrained('infraestructuras_criticas')->restrictOnDelete();
            $table->string('token_publico', 64)->nullable()->unique();
            $table->timestamp('token_publico_revocado_at')->nullable();
        });

        Schema::create('presupuestos_anuales', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('anio')->unique();
            $table->foreignId('moneda_id')->constrained('monedas')->restrictOnDelete();
            $table->decimal('monto_total', 15, 2);
            $table->boolean('demostrativo')->default(false);
            $table->text('descripcion')->nullable();
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('asignaciones_presupuesto_area', function (Blueprint $table) {
            $table->id();
            $table->foreignId('presupuesto_anual_id')->constrained('presupuestos_anuales')->restrictOnDelete();
            $table->foreignId('area_id')->constrained('areas')->restrictOnDelete();
            $table->decimal('porcentaje', 5, 2);
            $table->timestamps();
            $table->unique(['presupuesto_anual_id', 'area_id'], 'asig_pres_area_unique');
        });

        Schema::create('historial_asignaciones_presupuesto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('presupuesto_anual_id')->constrained('presupuestos_anuales')->restrictOnDelete();
            $table->foreignId('area_id')->nullable()->constrained('areas')->restrictOnDelete();
            $table->string('accion', 30);
            $table->decimal('porcentaje_anterior', 5, 2)->nullable();
            $table->decimal('porcentaje_nuevo', 5, 2)->nullable();
            $table->decimal('monto_anterior', 15, 2)->nullable();
            $table->decimal('monto_nuevo', 15, 2)->nullable();
            $table->string('motivo', 500)->nullable();
            $table->foreignId('registrado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['presupuesto_anual_id', 'created_at'], 'hist_asig_pres_fecha');
        });

        Schema::create('mantenimientos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('activo_id')->constrained('activos')->restrictOnDelete();
            $table->string('tipo', 15);
            $table->string('nombre', 150);
            $table->text('descripcion')->nullable();
            $table->foreignId('catalogo_actividad_id')->nullable()->constrained('catalogo_actividades')->restrictOnDelete();
            $table->string('periodicidad', 20)->default('unica');
            $table->date('fecha_programada');
            $table->date('fecha_fin_programacion')->nullable();
            $table->foreignId('supervisor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('responsable_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('estado', 20)->default('programado');
            $table->text('recursos_utilizados')->nullable();
            $table->text('resultado')->nullable();
            $table->timestamp('iniciado_at')->nullable();
            $table->timestamp('finalizado_at')->nullable();
            $table->foreignId('reporte_publico_id')->nullable();
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->foreignId('eliminado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('motivo_eliminacion', 500)->nullable();
            $table->index(['activo_id', 'tipo']);
            $table->index(['estado', 'fecha_programada']);
            $table->index('responsable_id');
        });

        Schema::create('tareas_trabajo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mantenimiento_id')->nullable()->constrained('mantenimientos')->restrictOnDelete();
            $table->foreignId('proyecto_id')->nullable()->constrained('proyectos')->restrictOnDelete();
            $table->string('descripcion', 255);
            $table->foreignId('responsable_id')->constrained('users')->restrictOnDelete();
            $table->date('fecha_prevista');
            $table->string('estado', 20)->default('pendiente');
            $table->text('comentario')->nullable();
            $table->string('evidencia_ruta', 255)->nullable();
            $table->string('evidencia_nombre', 255)->nullable();
            $table->timestamp('completada_at')->nullable();
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->foreignId('eliminado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('motivo_eliminacion', 500)->nullable();
            $table->index(['responsable_id', 'estado', 'fecha_prevista'], 'tareas_trabajo_resp_estado_fecha');
        });

        Schema::create('eventos_mantenimiento', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mantenimiento_id')->nullable()->constrained('mantenimientos')->restrictOnDelete();
            $table->foreignId('proyecto_id')->nullable()->constrained('proyectos')->restrictOnDelete();
            $table->foreignId('tarea_trabajo_id')->nullable()->constrained('tareas_trabajo')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('accion', 40);
            $table->string('detalle', 500)->nullable();
            $table->timestamp('created_at');
            $table->index(['mantenimiento_id', 'created_at']);
        });

        Schema::create('movimientos_presupuesto', function (Blueprint $table) {
            $table->id();
            $table->string('referencia', 30)->nullable()->unique();
            $table->foreignId('presupuesto_anual_id')->constrained('presupuestos_anuales')->restrictOnDelete();
            $table->foreignId('area_id')->nullable()->constrained('areas')->restrictOnDelete();
            $table->string('origen', 20);
            $table->foreignId('mantenimiento_id')->nullable()->constrained('mantenimientos')->restrictOnDelete();
            $table->foreignId('proyecto_id')->nullable()->constrained('proyectos')->restrictOnDelete();
            $table->string('tipo', 20);
            $table->string('descripcion', 255);
            $table->date('fecha');
            $table->decimal('monto', 15, 2);
            $table->foreignId('moneda_id')->constrained('monedas')->restrictOnDelete();
            $table->foreignId('compromiso_origen_id')->nullable()->constrained('movimientos_presupuesto')->restrictOnDelete();
            $table->foreignId('registrado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['presupuesto_anual_id', 'area_id', 'tipo'], 'mov_pres_area_tipo');
        });

        Schema::create('reportes_publicos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('activo_id')->constrained('activos')->restrictOnDelete();
            $table->text('descripcion');
            $table->string('contacto', 150)->nullable();
            $table->string('foto_ruta', 255)->nullable();
            $table->string('foto_mime', 50)->nullable();
            $table->string('estado', 20)->default('recibido');
            $table->string('motivo_decision', 500)->nullable();
            $table->foreignId('duplicado_de_id')->nullable()->constrained('reportes_publicos')->restrictOnDelete();
            $table->foreignId('revisado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('revisado_at')->nullable();
            $table->foreignId('mantenimiento_id')->nullable()->constrained('mantenimientos')->restrictOnDelete();
            $table->foreignId('verificado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('verificado_at')->nullable();
            $table->string('huella_origen', 64)->nullable();
            $table->timestamps();
            $table->index(['estado', 'created_at']);
        });

        // Datos de obra del proyecto en tabla propia: alterar «proyectos» en SQLite reconstruiría la tabla y rompería los
        // triggers de M10 que la referencian. Una fila por proyecto; la infraestructura resultante es única.
        Schema::create('obras_proyecto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proyecto_id')->unique()->constrained('proyectos')->restrictOnDelete();
            $table->string('ubicacion_prevista', 200)->nullable();
            $table->foreignId('infraestructura_creada_id')->nullable()->unique()->constrained('infraestructuras_criticas')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('obras_proyecto');
        Schema::dropIfExists('reportes_publicos');
        Schema::dropIfExists('movimientos_presupuesto');
        Schema::dropIfExists('eventos_mantenimiento');
        Schema::dropIfExists('tareas_trabajo');
        Schema::dropIfExists('mantenimientos');
        Schema::dropIfExists('historial_asignaciones_presupuesto');
        Schema::dropIfExists('asignaciones_presupuesto_area');
        Schema::dropIfExists('presupuestos_anuales');
        Schema::table('activos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('infraestructura_id');
            $table->dropUnique(['token_publico']);
            $table->dropColumn(['token_publico', 'token_publico_revocado_at']);
        });
        Schema::dropIfExists('infraestructuras_criticas');
    }
};
