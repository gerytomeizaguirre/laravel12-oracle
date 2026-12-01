<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * B-19 y B-20 (D-07 §4.2 y §4.4.2), solo aditiva:
 * - resoluciones_ticket.sin_intervencion: la propuesta de cierre sin intervención del Supervisor del proceso reutiliza la
 *   numeración, las evidencias citadas y la verificación independiente de M7.4. Las filas existentes quedan en false.
 * - reaperturas_ticket: ciclo de reapertura con identidad y fecha propias (actor, motivo, verificación que pierde vigencia,
 *   cierre que se reabre y orden relacionada en ese momento). `cerrado_at` se anula al reabrir y no basta para la historia.
 * - tickets.ticket_anterior_id: el solicitante registra un ticket nuevo vinculado a uno cerrado (plazo vencido u orden
 *   finalizada); el ticket anterior y su recepción histórica no cambian.
 * - verificaciones_ticket (id, ticket_id) único, para que una reapertura solo cite verificaciones del mismo ticket.
 */
return new class extends Migration
{
    // SQLite reconstruye tickets al quitar la FK autorreferente. Bajo la transacción automática de Laravel,
    // esa reconstrucción no puede desactivar temporalmente las FK y falla aun sin datos B-19.
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::transaction(fn () => $this->crearEsquema());

            return;
        }

        $this->crearEsquema();
    }

    private function crearEsquema(): void
    {
        Schema::table('resoluciones_ticket', function (Blueprint $table) {
            $table->boolean('sin_intervencion')->default(false);
        });

        Schema::table('verificaciones_ticket', function (Blueprint $table) {
            $table->unique(['id', 'ticket_id'], 'verificaciones_ticket_id_ticket_unique');
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->foreignId('ticket_anterior_id')->nullable()->constrained('tickets')->restrictOnDelete();
        });

        Schema::create('reaperturas_ticket', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->unsignedInteger('numero');
            $table->uuid('token_envio')->unique();
            $table->string('origen', 30);
            $table->foreignId('solicitada_por_id')->constrained('users')->restrictOnDelete();
            $table->text('motivo');
            $table->foreignId('verificacion_ticket_id');
            $table->timestamp('cerrado_at_anterior');
            $table->string('estado_nuevo', 30);
            $table->foreignId('seguimiento_ticket_id')->unique();
            $table->foreignId('operacion_id')->nullable()->constrained('operaciones')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['ticket_id', 'numero']);
            $table->index(['ticket_id', 'created_at']);
            $table->foreign(['verificacion_ticket_id', 'ticket_id'], 'reaperturas_ticket_verificacion_foreign')
                ->references(['id', 'ticket_id'])->on('verificaciones_ticket')->restrictOnDelete();
            $table->foreign(['seguimiento_ticket_id', 'ticket_id'], 'reaperturas_ticket_seguimiento_foreign')
                ->references(['id', 'ticket_id'])->on('seguimientos_ticket')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite' && DB::transactionLevel() > 0) {
            throw new RuntimeException('No se revierte B-19/B-20 dentro de una transacción externa de SQLite; conserva el esquema y reintenta fuera de ella.');
        }
        if (DB::table('reaperturas_ticket')->exists() || DB::table('resoluciones_ticket')->where('sin_intervencion', true)->exists()
            || DB::table('tickets')->whereNotNull('ticket_anterior_id')->exists()) {
            throw new RuntimeException('No se revierte B-19/B-20: hay reaperturas, cierres sin intervención o tickets vinculados históricos.');
        }
        Schema::dropIfExists('reaperturas_ticket');
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ticket_anterior_id');
        });
        Schema::table('verificaciones_ticket', function (Blueprint $table) {
            $table->dropUnique('verificaciones_ticket_id_ticket_unique');
        });
        Schema::table('resoluciones_ticket', function (Blueprint $table) {
            $table->dropColumn('sin_intervencion');
        });
    }
};
