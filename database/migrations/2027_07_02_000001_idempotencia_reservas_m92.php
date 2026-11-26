<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CONDICION = "{n}cantidad > 0 AND {n}inicio < {n}fin
        AND {n}estado IN ('reservada', 'en_uso', 'liberada', 'cancelada')
        AND (({n}token_envio IS NULL AND {n}huella_envio IS NULL)
            OR ({n}token_envio IS NOT NULL AND {n}huella_envio IS NOT NULL))";

    public function up(): void
    {
        // Endurecer solo con datos coherentes: con filas heredadas que incumplan la regla, MySQL rechazaría el CHECK
        // con un error opaco y, en SQLite, el disparador impediría después cancelarlas o liberarlas. No se corrige
        // ningún dato automáticamente: se detiene con un recuento para revisión.
        $incoherentes = DB::table('reservas_recursos')->where(fn ($q) => $q->where('cantidad', '<', 1)
            ->orWhereColumn('inicio', '>=', 'fin')
            ->orWhereNotIn('estado', ['reservada', 'en_uso', 'liberada', 'cancelada']))->count();
        if ($incoherentes > 0) {
            throw new RuntimeException("M9.2 no se aplica: {$incoherentes} reservas heredadas tienen cantidad, período o estado inválidos. Revísalas antes de migrar.");
        }

        Schema::table('reservas_recursos', function (Blueprint $table) {
            // Las reservas heredadas conservan NULL; solo las nuevas llevan clave de reintento.
            $table->uuid('token_envio')->nullable()->unique('reservas_token_envio_unique');
            $table->char('huella_envio', 64)->nullable();
            $table->index(['recurso_id', 'estado', 'fin', 'inicio'], 'reservas_m92_periodo_index');
        });
        $driver = DB::connection($this->getConnection())->getDriverName();
        if ($driver === 'sqlite') {
            foreach (['INSERT', 'UPDATE'] as $evento) {
                $condicion = str_replace('{n}', 'NEW.', self::CONDICION);
                DB::unprepared('CREATE TRIGGER reservas_m92_'.strtolower($evento)." BEFORE {$evento} ON reservas_recursos
                    WHEN NOT ({$condicion}) BEGIN SELECT RAISE(ABORT, 'reserva inconsistente'); END");
            }
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE reservas_recursos ADD CONSTRAINT reservas_m92_check CHECK ('.str_replace('{n}', '', self::CONDICION).')');
        }
    }

    public function down(): void
    {
        if (DB::table('reservas_recursos')->exists()) {
            throw new RuntimeException('No se revierte M9.2: hay reservas históricas que deben conservarse.');
        }
        $driver = DB::connection($this->getConnection())->getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS reservas_m92_insert');
            DB::unprepared('DROP TRIGGER IF EXISTS reservas_m92_update');
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE reservas_recursos DROP CHECK reservas_m92_check');
        }
        Schema::table('reservas_recursos', function (Blueprint $table) {
            $table->dropIndex('reservas_m92_periodo_index');
            $table->dropUnique('reservas_token_envio_unique');
            $table->dropColumn(['token_envio', 'huella_envio']);
        });
    }
};
