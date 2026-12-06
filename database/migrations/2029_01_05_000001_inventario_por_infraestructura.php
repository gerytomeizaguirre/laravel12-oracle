<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, etapa 4: inventario por infraestructura y estado del lote. El material y el almacén pertenecen a
 * una infraestructura (en transición, también al área). Un lote puede quedar bloqueado (defecto reportado) o
 * confirmado como defectuoso; ninguno de los dos se entrega ni se traslada.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['materiales', 'almacenes'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->foreignId('infraestructura_id')->nullable()->constrained('infraestructuras_criticas')->restrictOnDelete();
                $table->index(['infraestructura_id', 'activo']);
            });
        }
        Schema::table('lotes_material', function (Blueprint $table) {
            $table->string('estado', 20)->default('disponible');
            $table->timestamp('bloqueado_at')->nullable();
            $table->foreignId('bloqueado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('motivo_bloqueo')->nullable();
            $table->timestamp('decidido_at')->nullable();
            $table->foreignId('decidido_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->index(['material_id', 'estado']);
        });
        // Correspondencia revisada: el material o el almacén de un área con una sola infraestructura vigente pasa a ella.
        $unicas = DB::table('infraestructuras_criticas')->where('estado', '!=', 'dada_de_baja')->select('area_id', DB::raw('min(id) as id'))
            ->groupBy('area_id')->havingRaw('count(*) = 1')->pluck('id', 'area_id');
        foreach ($unicas as $area => $infraestructura) {
            DB::table('materiales')->where('area_id', $area)->whereNull('infraestructura_id')->update(['infraestructura_id' => $infraestructura]);
            DB::table('almacenes')->where('area_id', $area)->whereNull('infraestructura_id')->update(['infraestructura_id' => $infraestructura]);
        }
    }

    public function down(): void
    {
        Schema::table('lotes_material', function (Blueprint $table) {
            $table->dropIndex(['material_id', 'estado']);
            $table->dropConstrainedForeignId('bloqueado_por_id');
            $table->dropConstrainedForeignId('decidido_por_id');
            $table->dropColumn(['estado', 'bloqueado_at', 'motivo_bloqueo', 'decidido_at']);
        });
        foreach (['materiales', 'almacenes'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->dropIndex(['infraestructura_id', 'activo']);
                $table->dropConstrainedForeignId('infraestructura_id');
            });
        }
    }
};
