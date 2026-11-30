<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D-04 (§2.4, D1–D11): designaciones económicas nominales. Cada fila es una designación con sus parámetros originales,
 * que nunca se sobrescriben (D11): revocar la desactiva y libera `clave_alcance`, de modo que una nueva designación
 * del mismo alcance crea otra fila. Sin límites monetarios en SIGO 1.1 (D3). Una designación excepcional identifica
 * un acto pendiente concreto de una operación (D4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('designaciones_economicas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('facultad', 30);
            $table->foreignId('area_id')->constrained('areas')->restrictOnDelete();
            $table->foreignId('proceso_id')->nullable()->constrained('procesos')->restrictOnDelete();
            $table->foreignId('operacion_id')->nullable()->constrained('operaciones')->restrictOnDelete();
            // Solo las designaciones activas ocupan su clave; al revocarse queda en NULL (los NULL no chocan en el índice).
            $table->string('clave_alcance', 200)->nullable()->unique();
            $table->boolean('excepcional')->default(false);
            // D4: acto pendiente que la excepción autoriza (tipo, id y, para gastos, la versión del borrador).
            $table->string('acto_tipo', 30)->nullable();
            $table->unsignedBigInteger('acto_id')->nullable();
            $table->unsignedInteger('acto_version')->nullable();
            $table->timestamp('vigente_desde');
            $table->timestamp('vigente_hasta')->nullable();
            $table->boolean('activa')->default(true);
            $table->timestamp('revocada_at')->nullable();
            $table->string('causa_revocacion', 30)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'facultad', 'activa'], 'design_econ_usuario_facultad');
            $table->index(['area_id', 'proceso_id', 'operacion_id'], 'design_econ_alcance');
            $table->index(['acto_tipo', 'acto_id', 'activa'], 'design_econ_acto');
        });

        Schema::create('eventos_designacion_economica', function (Blueprint $table) {
            $table->id();
            $table->foreignId('designacion_economica_id')->constrained('designaciones_economicas')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('accion', 20);
            $table->string('causa', 30)->nullable();
            $table->string('motivo', 500);
            $table->timestamp('created_at');
            $table->index(['designacion_economica_id', 'created_at'], 'evento_design_econ_historial');
        });

        // Coherencia simétrica en los dos motores. Las relaciones (acto de la operación, área del proceso) se validan
        // en la Action con las filas bloqueadas.
        $excepcion = '((excepcional = 0 AND acto_tipo IS NULL AND acto_id IS NULL AND acto_version IS NULL)'
            .' OR (excepcional = 1 AND operacion_id IS NOT NULL AND acto_tipo IS NOT NULL AND acto_id IS NOT NULL AND vigente_hasta IS NOT NULL))';
        $estado = '((activa = 1 AND clave_alcance IS NOT NULL AND revocada_at IS NULL AND causa_revocacion IS NULL)'
            .' OR (activa = 0 AND clave_alcance IS NULL AND revocada_at IS NOT NULL AND causa_revocacion IS NOT NULL))';
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE designaciones_economicas ADD CONSTRAINT design_econ_excepcion CHECK {$excepcion}");
            DB::statement("ALTER TABLE designaciones_economicas ADD CONSTRAINT design_econ_estado CHECK {$estado}");
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach (['insert' => 'INSERT', 'update' => 'UPDATE'] as $sufijo => $evento) {
                DB::statement("CREATE TRIGGER design_econ_excepcion_{$sufijo} BEFORE {$evento} ON designaciones_economicas"
                    .' WHEN NOT '.str_replace(['excepcional', 'operacion_id', 'acto_tipo', 'acto_id', 'acto_version', 'vigente_hasta'],
                        ['NEW.excepcional', 'NEW.operacion_id', 'NEW.acto_tipo', 'NEW.acto_id', 'NEW.acto_version', 'NEW.vigente_hasta'], $excepcion)
                    ." BEGIN SELECT RAISE(ABORT, 'Designación excepcional incoherente'); END");
                DB::statement("CREATE TRIGGER design_econ_estado_{$sufijo} BEFORE {$evento} ON designaciones_economicas"
                    .' WHEN NOT '.str_replace(['activa', 'clave_alcance', 'revocada_at', 'causa_revocacion'],
                        ['NEW.activa', 'NEW.clave_alcance', 'NEW.revocada_at', 'NEW.causa_revocacion'], $estado)
                    ." BEGIN SELECT RAISE(ABORT, 'Estado de designación incoherente'); END");
            }
            // D11: una designación revocada no vuelve a activarse; se registra otra.
            DB::statement('CREATE TRIGGER design_econ_sin_reactivacion BEFORE UPDATE ON designaciones_economicas'
                ." WHEN OLD.activa = 0 BEGIN SELECT RAISE(ABORT, 'Una designación revocada no se reactiva'); END");
        }
    }

    public function down(): void
    {
        if (DB::table('eventos_designacion_economica')->exists() || DB::table('designaciones_economicas')->exists()) {
            throw new RuntimeException('Hay designaciones o eventos históricos: no se revierten.');
        }
        Schema::dropIfExists('eventos_designacion_economica');
        Schema::dropIfExists('designaciones_economicas');
    }
};
