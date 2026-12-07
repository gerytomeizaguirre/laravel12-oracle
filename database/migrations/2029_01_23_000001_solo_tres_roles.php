<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, ajuste del asesor: solo tres roles (Administrador, Supervisor y Operador). Las cuentas Auditor pasan
 * a Supervisor, sin infraestructura hasta que el Administrador se la asigne, y desaparece la designación de Supervisor
 * financiero: el presupuesto anual lo pone y reparte el Administrador y cada Supervisor maneja el de su infraestructura.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('rol', 'auditor')->update(['rol' => 'supervisor', 'updated_at' => now()]);
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('supervisor_financiero'));
    }

    public function down(): void
    {
        throw new RuntimeException('El paso a tres roles no se revierte.');
    }
};
