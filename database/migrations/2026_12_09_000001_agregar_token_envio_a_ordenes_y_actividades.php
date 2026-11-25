<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M5.2: evita duplicar una orden o una actividad por reenvío accidental del formulario (doble clic,
 * volver atrás y reenviar). Cada formulario de alta lleva un identificador de envío generado por el
 * servidor; la base garantiza que solo se registre una vez, también ante solicitudes concurrentes.
 *
 * Solo amplía: columna anulable (los registros anteriores quedan en NULL; un UNIQUE admite varios NULL
 * en SQLite y MySQL) e índice único con nombre corto. No es dato de negocio ni se audita.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operaciones', function (Blueprint $table) {
            $table->string('token_envio', 36)->nullable();
            $table->unique('token_envio', 'operaciones_token_envio_unique');
        });
        Schema::table('actividades', function (Blueprint $table) {
            $table->string('token_envio', 36)->nullable();
            $table->unique('token_envio', 'actividades_token_envio_unique');
        });
    }

    public function down(): void
    {
        Schema::table('actividades', function (Blueprint $table) {
            $table->dropUnique('actividades_token_envio_unique');
            $table->dropColumn('token_envio');
        });
        Schema::table('operaciones', function (Blueprint $table) {
            $table->dropUnique('operaciones_token_envio_unique');
            $table->dropColumn('token_envio');
        });
    }
};
