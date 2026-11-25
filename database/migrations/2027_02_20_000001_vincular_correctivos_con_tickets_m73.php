<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ordenes_correctivas', function (Blueprint $table) {
            $table->unique('ticket_id', 'ord_corr_ticket_unique');
            $table->foreign('ticket_id', 'ord_corr_ticket_foreign')->references('id')->on('tickets')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('ordenes_correctivas')->whereNotNull('ticket_id')->exists()) {
            throw new RuntimeException('No se revierte M7.3: existen correctivos vinculados a tickets.');
        }

        if (DB::getDriverName() === 'sqlite') {
            if (DB::table('ordenes_correctivas')->exists()) {
                throw new RuntimeException('SQLite no revierte la clave foránea con correctivos históricos; conserva los datos y usa una migración hacia delante.');
            }
            // SQLite no admite DROP FOREIGN KEY. Solo reconstruir una tabla vacía.
            Schema::drop('ordenes_correctivas');
            Schema::create('ordenes_correctivas', function (Blueprint $table) {
                $table->id();
                $table->foreignId('operacion_id');
                $table->string('origen', 20);
                $table->unsignedBigInteger('ticket_id')->nullable();
                $table->text('falla_reportada');
                $table->timestamp('fecha_reporte');
                $table->foreignId('reportado_por_id');
                $table->timestamps();
                $table->unique('operacion_id', 'ord_corr_operacion_unique');
                $table->index('ticket_id', 'ord_corr_ticket_index');
                $table->index('fecha_reporte', 'ord_corr_fecha_index');
                $table->index('reportado_por_id', 'ord_corr_reportado_index');
                $table->foreign('operacion_id', 'ord_corr_operacion_foreign')->references('id')->on('operaciones')->restrictOnDelete();
                $table->foreign('reportado_por_id', 'ord_corr_reportado_foreign')->references('id')->on('users')->restrictOnDelete();
            });

            return;
        }

        Schema::table('ordenes_correctivas', function (Blueprint $table) {
            $table->dropForeign('ord_corr_ticket_foreign');
            $table->dropUnique('ord_corr_ticket_unique');
        });
    }
};
