<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Verificación en 2 pasos (TOTP, RFC 6238), D-35 provisional (docs/VERIFICACION_DOS_PASOS.md). Migración nueva y
 * aditiva sobre `users`: secreto y códigos de recuperación cifrados con la clave de la aplicación (los códigos además
 * con hash), confirmación y último intervalo usado (un código no se acepta dos veces).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('dos_pasos_secreto')->nullable();
            $table->dateTime('dos_pasos_confirmado_at')->nullable();
            $table->text('dos_pasos_recuperacion')->nullable();
            $table->unsignedBigInteger('dos_pasos_ultimo_paso')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['dos_pasos_secreto', 'dos_pasos_confirmado_at', 'dos_pasos_recuperacion', 'dos_pasos_ultimo_paso']);
        });
    }
};
