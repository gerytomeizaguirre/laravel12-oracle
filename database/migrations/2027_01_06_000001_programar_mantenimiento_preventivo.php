<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.2: programación preventiva. Migración aditiva; no altera filas existentes ni migraciones anteriores.
 *
 * - planes_mantenimiento recibe la configuración explícita para generar órdenes: supervisor a cargo, operador
 *   ejecutor, prioridad y plazo. Son opcionales: un plan sin ellos no genera órdenes (queda bloqueado), nunca se
 *   deducen ni se inventan.
 * - ocurrencias_mantenimiento registra cada fecha programada de un plan. UNIQUE (plan, fecha_programada) impide
 *   ocurrencias duplicadas en la base, con independencia de los bloqueos de fila de cada motor; UNIQUE operacion_id
 *   impide vincular una orden a dos ocurrencias. La orden generada es una fila normal de `operaciones` (M5).
 * - Nada se borra en cascada: planes, órdenes, versiones y cuentas con ocurrencias se conservan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('planes_mantenimiento', function (Blueprint $table) {
            $table->foreignId('supervisor_id')->nullable()->after('responsable_id');
            $table->foreignId('ejecutor_id')->nullable()->after('supervisor_id');
            $table->string('prioridad', 10)->nullable()->after('ejecutor_id');
            $table->unsignedSmallInteger('plazo_dias')->nullable()->after('prioridad');

            $table->index('supervisor_id', 'planes_mnt_supervisor_index');
            $table->index('ejecutor_id', 'planes_mnt_ejecutor_index');
            $table->index(['activo', 'proxima_fecha'], 'planes_mnt_activo_proxima_index');
            $table->foreign('supervisor_id', 'planes_mnt_supervisor_foreign')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('ejecutor_id', 'planes_mnt_ejecutor_foreign')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('ocurrencias_mantenimiento', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_mantenimiento_id');
            $table->date('fecha_programada');
            $table->string('estado', 20);                       // EstadoOcurrencia
            $table->unsignedBigInteger('operacion_id')->nullable();
            $table->unsignedBigInteger('version_catalogo_actividad_id')->nullable();
            $table->json('motivos')->nullable();                // claves de configuración faltante, sin textos libres
            $table->string('origen', 20);                       // programador | manual
            $table->uuid('lote')->nullable();                   // ejecución del programador que la procesó por última vez
            $table->unsignedInteger('intentos')->default(0);
            $table->timestamp('primer_intento_at')->nullable();
            $table->timestamp('ultimo_intento_at')->nullable();
            $table->timestamp('generada_at')->nullable();
            $table->foreignId('revisada_por_id')->nullable();
            $table->timestamp('revisada_at')->nullable();
            $table->string('motivo_revision', 500)->nullable();
            $table->timestamps();

            $table->unique(['plan_mantenimiento_id', 'fecha_programada'], 'ocurr_mnt_plan_fecha_unique');
            $table->unique('operacion_id', 'ocurr_mnt_operacion_unique');
            $table->index(['estado', 'fecha_programada'], 'ocurr_mnt_estado_fecha_index');
            $table->index('version_catalogo_actividad_id', 'ocurr_mnt_version_index');
            $table->index('revisada_por_id', 'ocurr_mnt_revisada_por_index');
            $table->foreign('plan_mantenimiento_id', 'ocurr_mnt_plan_foreign')->references('id')->on('planes_mantenimiento')->restrictOnDelete();
            $table->foreign('operacion_id', 'ocurr_mnt_operacion_foreign')->references('id')->on('operaciones')->restrictOnDelete();
            $table->foreign('version_catalogo_actividad_id', 'ocurr_mnt_version_foreign')->references('id')->on('versiones_catalogo_actividad')->restrictOnDelete();
            $table->foreign('revisada_por_id', 'ocurr_mnt_revisada_por_foreign')->references('id')->on('users')->nullOnDelete();
        });
    }

    /** Reversión con conservación: se detiene si hay ocurrencias o planes con configuración de generación. */
    public function down(): void
    {
        if (Schema::hasTable('ocurrencias_mantenimiento') && DB::table('ocurrencias_mantenimiento')->exists()) {
            throw new RuntimeException('La tabla ocurrencias_mantenimiento contiene ocurrencias: no se revierte. Usa una migración correctiva hacia delante.');
        }
        if (DB::table('planes_mantenimiento')->where(fn ($q) => $q->whereNotNull('supervisor_id')->orWhereNotNull('ejecutor_id')
            ->orWhereNotNull('prioridad')->orWhereNotNull('plazo_dias'))->exists()) {
            throw new RuntimeException('Hay planes con configuración de generación: no se revierte para no perderla.');
        }
        Schema::dropIfExists('ocurrencias_mantenimiento');
        // MySQL elimina claves por nombre; SQLite solo por columnas (reconstruye la tabla), como en 2026_12_02.
        $porNombre = DB::connection($this->getConnection())->getDriverName() !== 'sqlite';
        Schema::table('planes_mantenimiento', function (Blueprint $table) use ($porNombre) {
            $table->dropForeign($porNombre ? 'planes_mnt_supervisor_foreign' : ['supervisor_id']);
            $table->dropForeign($porNombre ? 'planes_mnt_ejecutor_foreign' : ['ejecutor_id']);
            $table->dropIndex('planes_mnt_supervisor_index');
            $table->dropIndex('planes_mnt_ejecutor_index');
            $table->dropIndex('planes_mnt_activo_proxima_index');
            $table->dropColumn(['supervisor_id', 'ejecutor_id', 'prioridad', 'plazo_dias']);
        });
    }
};
