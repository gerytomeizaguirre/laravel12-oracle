<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('evidencias', function (Blueprint $table) {
            // Los registros históricos permanecen sin reclasificación ni huella fabricada.
            $table->string('clasificacion', 32)->nullable();
            $table->unsignedInteger('numero_version')->nullable();
            $table->foreignId('evidencia_anterior_id')->nullable()->unique()->constrained('evidencias')->restrictOnDelete();
            $table->text('motivo_version')->nullable();
            $table->char('sha256', 64)->nullable();
        });

        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER evidencias_b15_sin_update BEFORE UPDATE ON evidencias WHEN OLD.numero_version IS NOT NULL OR EXISTS (SELECT 1 FROM evidencias WHERE evidencia_anterior_id = OLD.id) BEGIN SELECT RAISE(ABORT, 'Evidencia versionada inmutable'); END");
            DB::statement("CREATE TRIGGER evidencias_b15_sin_delete BEFORE DELETE ON evidencias WHEN OLD.numero_version IS NOT NULL OR EXISTS (SELECT 1 FROM evidencias WHERE evidencia_anterior_id = OLD.id) BEGIN SELECT RAISE(ABORT, 'Evidencia versionada inmutable'); END");
            DB::statement("CREATE TRIGGER evidencias_b15_clase BEFORE INSERT ON evidencias WHEN NEW.clasificacion IS NOT NULL AND NEW.clasificacion NOT IN ('operativa', 'operativa_sensible') BEGIN SELECT RAISE(ABORT, 'Clasificacion invalida'); END");
        } elseif (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE evidencias ADD CONSTRAINT evidencias_b15_clase_check CHECK (clasificacion IS NULL OR clasificacion IN ('operativa', 'operativa_sensible'))");
            DB::statement("CREATE TRIGGER evidencias_b15_sin_update BEFORE UPDATE ON evidencias FOR EACH ROW BEGIN IF OLD.numero_version IS NOT NULL OR EXISTS (SELECT 1 FROM evidencias WHERE evidencia_anterior_id = OLD.id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Evidencia versionada inmutable'; END IF; END");
            DB::statement("CREATE TRIGGER evidencias_b15_sin_delete BEFORE DELETE ON evidencias FOR EACH ROW BEGIN IF OLD.numero_version IS NOT NULL OR EXISTS (SELECT 1 FROM evidencias WHERE evidencia_anterior_id = OLD.id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Evidencia versionada inmutable'; END IF; END");
        }
    }

    public function down(): void
    {
        if (DB::table('evidencias')->whereNotNull('numero_version')->exists()) {
            throw new RuntimeException('No se revierten evidencias documentales versionadas.');
        }
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS evidencias_b15_sin_update');
            DB::statement('DROP TRIGGER IF EXISTS evidencias_b15_sin_delete');
            DB::statement('DROP TRIGGER IF EXISTS evidencias_b15_clase');
        } elseif (DB::getDriverName() === 'mysql') {
            DB::statement('DROP TRIGGER IF EXISTS evidencias_b15_sin_update');
            DB::statement('DROP TRIGGER IF EXISTS evidencias_b15_sin_delete');
        }
        Schema::table('evidencias', function (Blueprint $table) {
            $table->dropForeign(['evidencia_anterior_id']);
            $table->dropUnique(['evidencia_anterior_id']);
            $table->dropColumn(['clasificacion', 'numero_version', 'motivo_version', 'sha256']);
            $table->dropColumn('evidencia_anterior_id');
        });
    }
};
