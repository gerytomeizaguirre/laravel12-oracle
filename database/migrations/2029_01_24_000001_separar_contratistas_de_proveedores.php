<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, ajuste del asesor: los contratistas de proyectos se separan de los proveedores de compras. Se
 * conserva un solo registro con su clase; los que ya figuran como contratista de un proyecto o de una tarea pasan a
 * contratista y el resto queda como proveedor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proveedores', function (Blueprint $table) {
            $table->string('clase', 20)->default('proveedor')->after('tipo');
            $table->index(['clase', 'activo']);
        });
        $contratistas = DB::table('proyectos_infraestructura')->whereNotNull('contratista_id')->pluck('contratista_id')
            ->merge(DB::table('tareas_trabajo')->whereNotNull('contratista_id')->pluck('contratista_id'))->unique()->values();
        if ($contratistas->isNotEmpty()) {
            DB::table('proveedores')->whereIn('id', $contratistas)->update(['clase' => 'contratista']);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('La separación de contratistas no se revierte.');
    }
};
