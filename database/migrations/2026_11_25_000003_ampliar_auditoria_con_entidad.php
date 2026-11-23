<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Entidad principal del evento (usuario, área y, más adelante, otros módulos).
        // Los eventos anteriores quedan sin entidad y siguen identificados por user_id.
        Schema::table('eventos_auditoria', function (Blueprint $table) {
            $table->string('entidad_tipo', 40)->nullable();
            $table->unsignedBigInteger('entidad_id')->nullable();
            $table->index(['entidad_tipo', 'entidad_id']);
        });
    }

    public function down(): void
    {
        Schema::table('eventos_auditoria', function (Blueprint $table) {
            $table->dropIndex(['entidad_tipo', 'entidad_id']);
            $table->dropColumn(['entidad_tipo', 'entidad_id']);
        });
    }
};
