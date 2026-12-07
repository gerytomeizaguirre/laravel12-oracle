<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, ajuste del asesor: una infraestructura crítica puede tener varios Supervisores, todos con las
 * mismas facultades. Desaparecen el titular único y las sustituciones temporales. El titular actual se conserva como
 * su primer Supervisor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('infraestructura_supervisor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('infraestructura_id')->constrained('infraestructuras_criticas')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('asignado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['infraestructura_id', 'user_id']);
            $table->index('user_id');
        });

        $ahora = now();
        DB::table('infraestructuras_criticas')->whereNotNull('supervisor_id')->orderBy('id')->get(['id', 'supervisor_id'])
            ->each(fn ($i) => DB::table('infraestructura_supervisor')->insert([
                'infraestructura_id' => $i->id, 'user_id' => $i->supervisor_id, 'created_at' => $ahora, 'updated_at' => $ahora,
            ]));

        Schema::dropIfExists('sustituciones_supervisor');
        Schema::table('infraestructuras_criticas', fn (Blueprint $table) => $table->dropForeign(['supervisor_id']));
        Schema::table('infraestructuras_criticas', fn (Blueprint $table) => $table->dropColumn('supervisor_id'));
    }

    public function down(): void
    {
        throw new RuntimeException('El paso a varios Supervisores por infraestructura no se revierte.');
    }
};
