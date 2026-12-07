<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, ajuste del asesor: un operador puede trabajar en varias infraestructuras críticas, que le asigna
 * el Administrador. Desaparecen la infraestructura base única y los préstamos temporales de operadores. La base de
 * cada operador se conserva como su primera asignación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('infraestructura_operador', function (Blueprint $table) {
            $table->id();
            $table->foreignId('infraestructura_id')->constrained('infraestructuras_criticas')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('asignado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['infraestructura_id', 'user_id']);
            $table->index('user_id');
        });

        $ahora = now();
        DB::table('users')->whereNotNull('infraestructura_base_id')->orderBy('id')->get(['id', 'infraestructura_base_id'])
            ->each(fn ($u) => DB::table('infraestructura_operador')->insert([
                'infraestructura_id' => $u->infraestructura_base_id, 'user_id' => $u->id, 'created_at' => $ahora, 'updated_at' => $ahora,
            ]));

        Schema::dropIfExists('prestamos_operador');
        Schema::table('users', fn (Blueprint $table) => $table->dropForeign(['infraestructura_base_id']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('infraestructura_base_id'));
    }

    public function down(): void
    {
        throw new RuntimeException('El paso a operadores en varias infraestructuras no se revierte.');
    }
};
