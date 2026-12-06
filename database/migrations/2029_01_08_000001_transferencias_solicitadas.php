<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, etapa 4: transferencia de materiales solicitada por el Supervisor de destino y autorizada (total o
 * parcialmente) o rechazada por el de origen. Al autorizar sale del origen (en tránsito); el destino la recibe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('traslados_material', function (Blueprint $table) {
            $table->decimal('cantidad_solicitada', 12, 3)->nullable();
            $table->foreignId('solicitado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('decidido_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decidido_at')->nullable();
            $table->text('motivo_rechazo')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('traslados_material', function (Blueprint $table) {
            $table->dropConstrainedForeignId('solicitado_por_id');
            $table->dropConstrainedForeignId('decidido_por_id');
            $table->dropColumn(['cantidad_solicitada', 'decidido_at', 'motivo_rechazo']);
        });
    }
};
