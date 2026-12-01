<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * B-11 (D-07 §4 y §4.4.5): trazabilidad de la independencia del revisor técnico en M5.4.
 * - recepciones_orden.observaciones_decision: observaciones del revisor también al declarar conforme (antes se
 *   sustituían por la declaración fija de D-07).
 * - recepciones_orden.independencia: copia, al decidir, de quién preparó, ejecutó y supervisó el trabajo revisado y
 *   de quién lo revisó. Un cambio posterior de responsables no altera la historia.
 * - Una recepción decidida no se modifica (trigger): una corrección posterior exige una recepción nueva.
 *
 * B-13 (D-07 §4.1): relación explícita y verificable entre tickets y órdenes generales o preventivas, con la misma
 * estructura de vigencia que M8.5 (una asociación vigente por ticket; las retiradas se conservan con motivo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recepciones_orden', function (Blueprint $table) {
            $table->text('observaciones_decision')->nullable();
            $table->json('independencia')->nullable();
        });

        Schema::create('vinculos_ticket_orden', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->foreignId('operacion_id')->constrained('operaciones')->restrictOnDelete();
            // Tipo de orden al asociar: general o preventiva. Correctivos (M6.4/M7.3) y proyectos (M8.5) tienen su relación.
            $table->string('tipo_orden', 20);
            // NULL conserva las asociaciones retiradas; UNIQUE impide dos vigentes para el mismo ticket.
            $table->foreignId('ticket_activo_id')->nullable()->unique()->constrained('tickets')->restrictOnDelete();
            $table->uuid('token_envio')->unique();
            $table->foreignId('vinculado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('vinculado_at');
            $table->text('motivo')->nullable();
            $table->foreignId('retirado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('retirado_at')->nullable();
            $table->text('motivo_retiro')->nullable();
            $table->timestamps();
            $table->index(['operacion_id', 'ticket_activo_id'], 'vto_orden_activo');
            $table->index(['ticket_id', 'vinculado_at'], 'vto_ticket_fecha');
        });

        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER recepcion_decidida_inmutable BEFORE UPDATE ON recepciones_orden
                WHEN OLD.decidida_por_id IS NOT NULL BEGIN SELECT RAISE(ABORT, 'Recepcion decidida inmutable'); END");
            foreach (['INSERT', 'UPDATE'] as $evento) {
                DB::unprepared('CREATE TRIGGER vto_coherente_'.strtolower($evento)." BEFORE {$evento} ON vinculos_ticket_orden
                    WHEN NEW.tipo_orden NOT IN ('general', 'preventiva')
                        OR (NEW.ticket_activo_id IS NOT NULL AND NEW.ticket_activo_id != NEW.ticket_id)
                        OR (NEW.ticket_activo_id IS NULL AND NEW.retirado_at IS NULL)
                        OR (NEW.ticket_activo_id IS NOT NULL AND NEW.retirado_at IS NOT NULL)
                        OR (NEW.retirado_at IS NOT NULL AND (NEW.retirado_por_id IS NULL OR NEW.motivo_retiro IS NULL))
                    BEGIN SELECT RAISE(ABORT, 'vinculo ticket-orden inconsistente'); END");
            }
            DB::unprepared("CREATE TRIGGER vto_historia_permanente BEFORE UPDATE ON vinculos_ticket_orden
                WHEN OLD.retirado_at IS NOT NULL OR NEW.ticket_id != OLD.ticket_id OR NEW.operacion_id != OLD.operacion_id
                    OR NEW.tipo_orden != OLD.tipo_orden OR NEW.token_envio != OLD.token_envio
                    OR NEW.vinculado_por_id != OLD.vinculado_por_id OR NEW.vinculado_at != OLD.vinculado_at
                BEGIN SELECT RAISE(ABORT, 'vinculo ticket-orden permanente'); END");
            DB::unprepared("CREATE TRIGGER vto_sin_delete BEFORE DELETE ON vinculos_ticket_orden
                BEGIN SELECT RAISE(ABORT, 'vinculo ticket-orden permanente'); END");
        } elseif (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER recepcion_decidida_inmutable BEFORE UPDATE ON recepciones_orden FOR EACH ROW
                BEGIN IF OLD.decidida_por_id IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recepcion decidida inmutable'; END IF; END");
            DB::statement("ALTER TABLE vinculos_ticket_orden ADD CONSTRAINT vto_coherente_check CHECK (
                tipo_orden IN ('general', 'preventiva')
                AND ((ticket_activo_id IS NOT NULL AND ticket_activo_id = ticket_id AND retirado_at IS NULL)
                    OR (ticket_activo_id IS NULL AND retirado_at IS NOT NULL AND retirado_por_id IS NOT NULL AND motivo_retiro IS NOT NULL)))");
            DB::unprepared("CREATE TRIGGER vto_historia_permanente BEFORE UPDATE ON vinculos_ticket_orden FOR EACH ROW
                BEGIN IF OLD.retirado_at IS NOT NULL OR NEW.ticket_id <> OLD.ticket_id OR NEW.operacion_id <> OLD.operacion_id
                    OR NEW.tipo_orden <> OLD.tipo_orden OR NEW.token_envio <> OLD.token_envio
                    OR NEW.vinculado_por_id <> OLD.vinculado_por_id OR NEW.vinculado_at <> OLD.vinculado_at
                THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vinculo ticket-orden permanente'; END IF; END");
            DB::unprepared("CREATE TRIGGER vto_sin_delete BEFORE DELETE ON vinculos_ticket_orden FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vinculo ticket-orden permanente'");
        }
    }

    /** Reversión con conservación: se niega si ya hay asociaciones o decisiones con la trazabilidad nueva. */
    public function down(): void
    {
        if (Schema::hasTable('vinculos_ticket_orden') && DB::table('vinculos_ticket_orden')->exists()) {
            throw new RuntimeException('No se revierte B-13: existen asociaciones históricas de tickets con órdenes.');
        }
        if (DB::table('recepciones_orden')->whereNotNull('independencia')->orWhereNotNull('observaciones_decision')->exists()) {
            throw new RuntimeException('No se revierte B-11: hay recepciones decididas con su registro de independencia.');
        }
        foreach (['recepcion_decidida_inmutable', 'vto_coherente_insert', 'vto_coherente_update', 'vto_historia_permanente', 'vto_sin_delete'] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
        Schema::dropIfExists('vinculos_ticket_orden');
        Schema::table('recepciones_orden', function (Blueprint $table) {
            $table->dropColumn(['observaciones_decision', 'independencia']);
        });
    }
};
