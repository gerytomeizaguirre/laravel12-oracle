<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vinculos_ticket_proyecto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->foreignId('proyecto_id')->constrained('proyectos')->restrictOnDelete();
            // NULL permite conservar todas las vinculaciones retiradas; UNIQUE impide dos vigentes por ticket.
            $table->foreignId('ticket_activo_id')->nullable()->unique()->constrained('tickets')->restrictOnDelete();
            $table->uuid('token_envio')->unique();
            $table->foreignId('vinculado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('vinculado_at');
            $table->text('motivo')->nullable();
            $table->foreignId('retirado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('retirado_at')->nullable();
            $table->text('motivo_retiro')->nullable();
            $table->timestamps();
            $table->index(['proyecto_id', 'ticket_activo_id']);
            $table->index(['ticket_id', 'vinculado_at']);
        });
        if (DB::getDriverName() === 'sqlite') {
            foreach (['INSERT', 'UPDATE'] as $evento) {
                DB::unprepared('CREATE TRIGGER vinculo_ticket_activo_'.strtolower($evento)." BEFORE {$evento} ON vinculos_ticket_proyecto
                    WHEN (NEW.ticket_activo_id IS NOT NULL AND NEW.ticket_activo_id != NEW.ticket_id)
                        OR (NEW.ticket_activo_id IS NULL AND NEW.retirado_at IS NULL)
                        OR (NEW.ticket_activo_id IS NOT NULL AND NEW.retirado_at IS NOT NULL)
                        OR (NEW.retirado_at IS NOT NULL AND (NEW.retirado_por_id IS NULL OR NEW.motivo_retiro IS NULL))
                    BEGIN SELECT RAISE(ABORT, 'ticket activo inconsistente'); END");
            }
        } elseif (DB::getDriverName() === 'mysql') {
            DB::statement(
    "ALTER TABLE vinculos_ticket_proyecto
     ADD CONSTRAINT vinculo_ticket_activo_check
     CHECK (
         (
             ticket_activo_id IS NOT NULL
             AND ticket_activo_id = ticket_id
             AND retirado_at IS NULL
         )
         OR
         (
             ticket_activo_id IS NULL
             AND retirado_at IS NOT NULL
             AND retirado_por_id IS NOT NULL
             AND motivo_retiro IS NOT NULL
         )
     )"
);
        }
    }

    public function down(): void
    {
        if (DB::table('vinculos_ticket_proyecto')->exists()) {
            throw new RuntimeException('No se revierte M8.5: existen asociaciones históricas de tickets.');
        }
        Schema::dropIfExists('vinculos_ticket_proyecto');
    }
};
