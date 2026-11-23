<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Cuentas creadas por un administrador hasta que la persona establece su contraseña.
            $table->boolean('contrasena_pendiente')->default(false);
            $table->timestamp('invitacion_enviada_at')->nullable();
            $table->foreignId('creado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->index('creado_por_id');
        });

        Schema::table('eventos_auditoria', function (Blueprint $table) {
            // user_id es la cuenta afectada; actor_id, quien ejecutó la acción.
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            // Solo valores no sensibles permitidos (rol y estado), con antes/después.
            $table->json('valores')->nullable();
            $table->index('actor_id');
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('eventos_auditoria', function (Blueprint $table) {
            $table->dropForeign(['actor_id']);
            $table->dropIndex(['actor_id']);
            $table->dropIndex(['user_id']);
            $table->dropColumn(['actor_id', 'valores']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['creado_por_id']);
            $table->dropIndex(['creado_por_id']);
            $table->dropColumn(['contrasena_pendiente', 'invitacion_enviada_at', 'creado_por_id']);
        });
    }
};
