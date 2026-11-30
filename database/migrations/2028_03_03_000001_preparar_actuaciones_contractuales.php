<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('actuaciones_contractuales', function (Blueprint $table) {
            $table->id();
            $table->uuid('token_envio')->unique();
            $table->string('tipo', 32);
            $table->foreignId('contrato_id')->constrained('contratos')->restrictOnDelete();
            $table->unsignedInteger('version_contrato');
            $table->foreignId('proyecto_id')->constrained('proyectos')->restrictOnDelete();
            $table->foreignId('operacion_id')->constrained('operaciones')->restrictOnDelete();
            $table->foreignId('area_id')->constrained('areas')->restrictOnDelete();
            $table->foreignId('proceso_id')->constrained('procesos')->restrictOnDelete();
            $table->foreignId('documento_contrato_id')->constrained('documentos_contrato')->restrictOnDelete();
            $table->foreignId('compromiso_presupuestario_id')->nullable()->constrained('compromisos_presupuestarios')->restrictOnDelete();
            $table->decimal('importe_declarado', 18, 2)->nullable();
            $table->string('naturaleza_acto', 120)->nullable();
            $table->text('motivo');
            $table->char('sha256', 64);
            $table->foreignId('preparada_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->foreign(['contrato_id', 'version_contrato'], 'act_contrato_version_fk')
                ->references(['contrato_id', 'version'])->on('versiones_contrato')->restrictOnDelete();
            $table->index(['operacion_id', 'contrato_id', 'tipo'], 'act_orden_contrato_tipo');
            $table->index(['compromiso_presupuestario_id', 'tipo'], 'act_compromiso_tipo');
        });

        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER act_contrato_sin_update BEFORE UPDATE ON actuaciones_contractuales BEGIN SELECT RAISE(ABORT, 'Actuacion inmutable'); END");
            DB::statement("CREATE TRIGGER act_contrato_sin_delete BEFORE DELETE ON actuaciones_contractuales BEGIN SELECT RAISE(ABORT, 'Actuacion inmutable'); END");
            DB::statement("CREATE TRIGGER act_contrato_tipo BEFORE INSERT ON actuaciones_contractuales WHEN NEW.tipo NOT IN ('conformidad', 'fundamento_liberacion', 'sin_obligaciones') OR (NEW.importe_declarado IS NOT NULL AND NEW.importe_declarado <= 0) BEGIN SELECT RAISE(ABORT, 'Actuacion invalida'); END");
        } elseif (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE actuaciones_contractuales ADD CONSTRAINT act_contrato_tipo_check CHECK (tipo IN ('conformidad', 'fundamento_liberacion', 'sin_obligaciones') AND (importe_declarado IS NULL OR importe_declarado > 0))");
            DB::statement("CREATE TRIGGER act_contrato_sin_update BEFORE UPDATE ON actuaciones_contractuales FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Actuacion inmutable'");
            DB::statement("CREATE TRIGGER act_contrato_sin_delete BEFORE DELETE ON actuaciones_contractuales FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Actuacion inmutable'");
        }
    }

    public function down(): void
    {
        if (DB::table('actuaciones_contractuales')->exists()) {
            throw new RuntimeException('La historia contractual no se revierte destructivamente.');
        }
        Schema::dropIfExists('actuaciones_contractuales');
    }
};
