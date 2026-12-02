<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('designaciones_contractuales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('facultad', 20);
            $table->foreignId('area_id')->constrained('areas')->restrictOnDelete();
            $table->foreignId('proceso_id')->nullable()->constrained('procesos')->restrictOnDelete();
            $table->string('clave_alcance', 160)->nullable()->unique();
            $table->timestamp('vigente_desde');
            $table->timestamp('vigente_hasta');
            $table->boolean('activa')->default(true);
            $table->timestamp('revocada_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'facultad', 'activa'], 'design_contr_usuario_facultad');
            $table->index(['area_id', 'proceso_id', 'activa'], 'design_contr_alcance');
        });
        Schema::create('eventos_designacion_contractual', function (Blueprint $table) {
            $table->id();
            // Nombre explícito: el automático supera los 64 caracteres de MySQL/Percona.
            $table->foreignId('designacion_contractual_id')
                ->constrained('designaciones_contractuales', 'id', 'eventos_designacion_contractual_designacion_foreign')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('accion', 20);
            $table->string('motivo', 500);
            $table->timestamp('created_at');
        });
        Schema::table('proveedores', function (Blueprint $table) {
            $table->string('tipo', 20)->nullable();
            $table->foreignId('area_id')->nullable()->constrained('areas')->restrictOnDelete();
            $table->foreignId('proceso_id')->nullable()->constrained('procesos')->restrictOnDelete();
        });
        Schema::create('documentos_proveedor', function (Blueprint $table) {
            $table->id();
            $table->uuid('token_envio')->unique();
            $table->foreignId('proveedor_id')->constrained('proveedores')->restrictOnDelete();
            $table->unsignedInteger('version_proveedor');
            $table->string('tipo', 100);
            $table->string('nombre_original', 255);
            $table->string('ruta', 500)->unique();
            $table->string('mime', 100);
            $table->unsignedBigInteger('tamano');
            $table->foreignId('registrado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->foreign(['proveedor_id', 'version_proveedor'], 'doc_proveedor_version_fk')
                ->references(['proveedor_id', 'version'])->on('versiones_proveedor')->restrictOnDelete();
        });
        Schema::create('solicitudes_homologacion', function (Blueprint $table) {
            $table->id();
            $table->uuid('token_envio')->unique();
            $table->foreignId('proveedor_id')->constrained('proveedores')->restrictOnDelete();
            $table->unsignedInteger('version_proveedor');
            $table->foreignId('solicitada_por_id')->constrained('users')->restrictOnDelete();
            $table->string('estado', 20)->default('pendiente');
            $table->foreignId('decidida_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decidida_at')->nullable();
            $table->text('motivo');
            $table->text('motivo_decision')->nullable();
            $table->timestamps();
            $table->foreign(['proveedor_id', 'version_proveedor'], 'sol_hom_version_fk')
                ->references(['proveedor_id', 'version'])->on('versiones_proveedor')->restrictOnDelete();
            $table->index(['proveedor_id', 'estado']);
        });
        Schema::create('alcances_homologacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitud_homologacion_id')->constrained('solicitudes_homologacion')->restrictOnDelete();
            $table->foreignId('area_id')->constrained('areas')->restrictOnDelete();
            $table->foreignId('proceso_id')->constrained('procesos')->restrictOnDelete();
            $table->unique(['solicitud_homologacion_id', 'proceso_id'], 'alc_hom_solicitud_proceso');
            $table->index(['proceso_id', 'area_id']);
        });
        Schema::table('contratos', function (Blueprint $table) {
            $table->boolean('requiere_garantia')->default(false);
        });
        Schema::table('garantias_contrato', function (Blueprint $table) {
            $table->unsignedInteger('version_contrato')->nullable();
            $table->index(['contrato_id', 'version_contrato'], 'garantia_contrato_version_idx');
        });
        Schema::create('verificaciones_firma_contrato', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contrato_id')->constrained('contratos')->restrictOnDelete();
            $table->unsignedInteger('version_contrato');
            $table->foreignId('documento_contrato_id')->constrained('documentos_contrato')->restrictOnDelete();
            $table->foreignId('verificada_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('verificada_at');
            $table->char('sha256', 64);
            $table->string('resultado', 20);
            $table->text('observaciones');
            $table->timestamps();
            $table->unique(['contrato_id', 'version_contrato'], 'firma_contrato_version_unique');
            $table->foreign(['contrato_id', 'version_contrato'], 'firma_contrato_version_fk')
                ->references(['contrato_id', 'version'])->on('versiones_contrato')->restrictOnDelete();
        });

        // Evita reactivar por escritura SQL directa; la revocación conserva la fila y libera la clave única.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER design_contr_sin_reactivacion BEFORE UPDATE ON designaciones_contractuales WHEN OLD.activa = 0 BEGIN SELECT RAISE(ABORT, 'Designacion revocada'); END");
        } elseif (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE designaciones_contractuales ADD CONSTRAINT design_contr_estado CHECK ((activa = 1 AND clave_alcance IS NOT NULL AND revocada_at IS NULL) OR (activa = 0 AND clave_alcance IS NULL AND revocada_at IS NOT NULL))');
        }
    }

    public function down(): void
    {
        foreach (['verificaciones_firma_contrato', 'alcances_homologacion', 'solicitudes_homologacion', 'documentos_proveedor', 'eventos_designacion_contractual', 'designaciones_contractuales'] as $tabla) {
            if (DB::table($tabla)->exists()) {
                throw new RuntimeException('La contratación tiene historia: no se revierte destructivamente.');
            }
        }
        Schema::dropIfExists('verificaciones_firma_contrato');
        Schema::dropIfExists('alcances_homologacion');
        Schema::dropIfExists('solicitudes_homologacion');
        Schema::dropIfExists('documentos_proveedor');
        Schema::dropIfExists('eventos_designacion_contractual');
        Schema::dropIfExists('designaciones_contractuales');
        Schema::table('contratos', fn (Blueprint $table) => $table->dropColumn('requiere_garantia'));
        Schema::table('garantias_contrato', function (Blueprint $table) {
            $table->dropIndex('garantia_contrato_version_idx');
            $table->dropColumn('version_contrato');
        });
        Schema::table('proveedores', function (Blueprint $table) {
            $table->dropConstrainedForeignId('proceso_id');
            $table->dropConstrainedForeignId('area_id');
            $table->dropColumn('tipo');
        });
    }
};
