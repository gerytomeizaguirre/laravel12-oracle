<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activos', function (Blueprint $table) {
            $table->string('responsable_nombre', 150)->nullable()->after('responsable_id');
        });
    }

    public function down(): void
    {
        if (DB::table('activos')->whereNotNull('responsable_nombre')->exists()) {
            throw new RuntimeException('No se elimina el nombre de responsables externos registrados.');
        }

        Schema::table('activos', function (Blueprint $table) {
            $table->dropColumn('responsable_nombre');
        });
    }
};
