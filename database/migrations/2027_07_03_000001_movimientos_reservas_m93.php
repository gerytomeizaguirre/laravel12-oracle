<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M9.3: historial físico de las reservas (entregas y devoluciones) sin sustituir los cuatro estados.
 *
 * - `reservas_recursos.cantidad_devuelta`: acumulado de unidades devueltas (0 en filas heredadas, sin backfill).
 *   Una reserva en uso siempre conserva al menos una unidad pendiente; solo en uso o liberada puede tener
 *   devoluciones. Las liberadas heredadas conservan 0 (se liberaron sin movimientos).
 * - `movimientos_reserva`: una fila por entrega o devolución, con actor, responsable, instante del servidor,
 *   cantidad, pendiente posterior y token idempotente. Una sola entrega por reserva (`reserva_entregada_id`
 *   único, compatible con MySQL y SQLite). La terna (reserva, recurso, orden) se ata a la reserva por clave
 *   compuesta: un movimiento no puede apuntar a otro recurso u orden.
 */
return new class extends Migration
{
    private const RESERVA = "{n}cantidad_devuelta >= 0 AND {n}cantidad_devuelta <= {n}cantidad
        AND ({n}cantidad_devuelta = 0 OR {n}estado IN ('en_uso', 'liberada'))
        AND ({n}estado <> 'en_uso' OR {n}cantidad_devuelta < {n}cantidad)";

    private const MOVIMIENTO = "{n}tipo IN ('entrega', 'devolucion')
    AND {n}cantidad > 0
    AND {n}pendiente_despues >= 0
    AND (
        (
            {n}tipo = 'entrega'
            AND {n}reserva_entregada_id IS NOT NULL
            AND {n}reserva_entregada_id = {n}reserva_id
            AND {n}responsable_id IS NOT NULL
        )
        OR
        (
            {n}tipo = 'devolucion'
            AND {n}reserva_entregada_id IS NULL
        )
    )";

    public function up(): void
    {
        Schema::table('reservas_recursos', function (Blueprint $table) {
            $table->unsignedInteger('cantidad_devuelta')->default(0);
            $table->unique(['id', 'recurso_id', 'operacion_id'], 'reservas_identidad_unique');
        });

        Schema::create('movimientos_reserva', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('reserva_id');
            $table->foreignId('recurso_id');
            $table->foreignId('operacion_id');
            $table->string('tipo', 20);
            $table->unsignedInteger('cantidad');
            $table->unsignedInteger('pendiente_despues');
            $table->foreignId('actor_id');
            $table->foreignId('responsable_id')->nullable();
            $table->timestamp('ocurrido_at');
            $table->text('observaciones')->nullable();
            $table->uuid('token_envio')->unique();
            $table->char('huella_envio', 64);
            $table->unsignedBigInteger('reserva_entregada_id')->nullable()->unique();
            $table->timestamps();

            $table->index(['reserva_id', 'id']);
            $table->index(['recurso_id', 'ocurrido_at']);
            $table->foreign(['reserva_id', 'recurso_id', 'operacion_id'], 'movimientos_reserva_identidad_foreign')
                ->references(['id', 'recurso_id', 'operacion_id'])->on('reservas_recursos')->restrictOnDelete();
            $table->foreign('recurso_id')->references('id')->on('recursos')->restrictOnDelete();
            $table->foreign('operacion_id')->references('id')->on('operaciones')->restrictOnDelete();
            $table->foreign('actor_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('responsable_id')->references('id')->on('users')->restrictOnDelete();
        });

        $driver = DB::connection($this->getConnection())->getDriverName();
        foreach (['reservas_recursos' => ['reservas_m93', self::RESERVA], 'movimientos_reserva' => ['movimientos_m93', self::MOVIMIENTO]] as $tabla => [$nombre, $condicion]) {
            if ($driver === 'sqlite') {
                foreach (['INSERT', 'UPDATE'] as $evento) {
                    $c = str_replace('{n}', 'NEW.', $condicion);
                    DB::unprepared("CREATE TRIGGER {$nombre}_".strtolower($evento)." BEFORE {$evento} ON {$tabla}
                        WHEN NOT ({$c}) BEGIN SELECT RAISE(ABORT, 'movimiento de reserva inconsistente'); END");
                }
            } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$nombre}_check CHECK (".str_replace('{n}', '', $condicion).')');
            }
        }
        if ($driver === 'sqlite') {
            // El historial no se edita ni se borra desde la aplicación; en SQLite también lo impide la base.
            DB::unprepared("CREATE TRIGGER movimientos_m93_sin_borrado BEFORE DELETE ON movimientos_reserva
                BEGIN SELECT RAISE(ABORT, 'el historial de movimientos no se elimina'); END");
        }
    }

    public function down(): void
    {
        if (DB::table('movimientos_reserva')->exists() || DB::table('reservas_recursos')->where('cantidad_devuelta', '>', 0)->exists()) {
            throw new RuntimeException('No se revierte M9.3: hay movimientos físicos de reservas que deben conservarse.');
        }
        $driver = DB::connection($this->getConnection())->getDriverName();
        if ($driver === 'sqlite') {
            foreach (['reservas_m93_insert', 'reservas_m93_update', 'movimientos_m93_insert', 'movimientos_m93_update', 'movimientos_m93_sin_borrado'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE reservas_recursos DROP CHECK reservas_m93_check');
        }
        Schema::dropIfExists('movimientos_reserva');
        Schema::table('reservas_recursos', function (Blueprint $table) {
            $table->dropUnique('reservas_identidad_unique');
            $table->dropColumn('cantidad_devuelta');
        });
    }
};
