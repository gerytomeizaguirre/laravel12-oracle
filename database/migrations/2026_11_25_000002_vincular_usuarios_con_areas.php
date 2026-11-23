<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Área principal del usuario. Nullable: las cuentas existentes, incluido el
        // administrador inicial, conservan sus datos y no reciben un área automática.
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('area_id')->nullable();
            $table->index('area_id');
            $table->foreign('area_id')->references('id')->on('areas')->restrictOnDelete();
        });

        // Relación explícita de supervisión, separada del área principal.
        Schema::create('area_supervisor', function (Blueprint $table) {
            $table->foreignId('area_id');
            $table->foreignId('user_id');
            $table->timestamps();

            $table->primary(['area_id', 'user_id']);
            $table->index('user_id');
            $table->foreign('area_id')->references('id')->on('areas')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('area_supervisor');

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['area_id']);
            $table->dropIndex(['area_id']);
            $table->dropColumn('area_id');
        });
    }
};
