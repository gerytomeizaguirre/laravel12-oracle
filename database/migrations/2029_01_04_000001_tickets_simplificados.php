<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, etapa 3: ticket con cinco estados (Registrado, En evaluación, Con mantenimiento, Resuelto,
 * Descartado). El Supervisor genera el correctivo (tickets.mantenimiento_id) o lo descarta con motivo; el cierre del
 * correctivo lo resuelve. Las tablas del ciclo anterior (asignaciones, seguimientos, verificaciones, etc.) se
 * conservan hasta la migración final de limpieza.
 */
return new class extends Migration
{
    private const A_NUEVO = [
        'pendiente_clasificacion' => 'registrado', 'pendiente_asignacion' => 'en_evaluacion', 'asignado' => 'en_evaluacion',
        'en_atencion' => 'en_evaluacion', 'pendiente_verificacion' => 'en_evaluacion', 'cerrado' => 'resuelto',
    ];

    private const A_ANTERIOR = [
        'registrado' => 'pendiente_clasificacion', 'en_evaluacion' => 'pendiente_asignacion', 'con_mantenimiento' => 'en_atencion',
        'resuelto' => 'cerrado', 'descartado' => 'cerrado',
    ];

    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->foreignId('mantenimiento_id')->nullable()->unique()->constrained('mantenimientos')->restrictOnDelete();
            $table->foreignId('evaluado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('evaluado_at')->nullable();
            $table->text('motivo_descarte')->nullable();
            $table->timestamp('descartado_at')->nullable();
            $table->timestamp('resuelto_at')->nullable();
        });
        foreach (self::A_NUEVO as $anterior => $nuevo) {
            DB::table('tickets')->where('estado', $anterior)->update(['estado' => $nuevo]);
        }
        DB::table('tickets')->where('estado', 'resuelto')->whereNull('resuelto_at')->update(['resuelto_at' => DB::raw('cerrado_at')]);
    }

    public function down(): void
    {
        foreach (self::A_ANTERIOR as $nuevo => $anterior) {
            DB::table('tickets')->where('estado', $nuevo)->update(['estado' => $anterior]);
        }
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropForeign(['mantenimiento_id']);
            $table->dropUnique(['mantenimiento_id']);
            $table->dropColumn('mantenimiento_id');
            $table->dropConstrainedForeignId('evaluado_por_id');
            $table->dropColumn(['evaluado_at', 'motivo_descarte', 'descartado_at', 'resuelto_at']);
        });
    }
};
