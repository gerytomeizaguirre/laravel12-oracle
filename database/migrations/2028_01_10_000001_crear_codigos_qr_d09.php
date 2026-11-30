<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 5 (D-09, B-14): identificadores QR opacos de activos y recursos. Solo añade una tabla.
 *
 * - `token`: 32 bytes aleatorios en base64url (43 caracteres), nunca derivados del ID ni del código; único.
 * - Exactamente uno de `activo_id` o `recurso_id` (CHECK en MySQL/Percona, disparadores equivalentes en SQLite).
 * - `clave_vigente` («activo:ID» o «recurso:ID») es única y se anula al invalidar: un solo QR vigente por ficha, sin
 *   borrar los invalidados, que conservan autor, fecha y motivo.
 * - Sin poblado automático: cada QR se genera por una acción auditada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('codigos_qr', function (Blueprint $table) {
            $table->id();
            $table->string('token', 43)->unique();
            $table->foreignId('activo_id')->nullable()->constrained('activos')->restrictOnDelete();
            $table->foreignId('recurso_id')->nullable()->constrained('recursos')->restrictOnDelete();
            $table->string('clave_vigente', 40)->nullable()->unique();
            $table->string('estado', 20)->default('vigente');
            $table->foreignId('generado_por_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('invalidado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('invalidado_at')->nullable();
            $table->string('motivo_invalidacion', 500)->nullable();
            $table->timestamps();
            $table->index(['activo_id', 'estado']);
            $table->index(['recurso_id', 'estado']);
        });

        $condicion = fn (string $p) => "((({$p}activo_id IS NOT NULL AND {$p}recurso_id IS NULL) OR ({$p}activo_id IS NULL AND {$p}recurso_id IS NOT NULL))"
            ." AND (({$p}estado = 'vigente' AND {$p}clave_vigente IS NOT NULL AND {$p}invalidado_at IS NULL)"
            ." OR ({$p}estado = 'invalidado' AND {$p}clave_vigente IS NULL AND {$p}invalidado_at IS NOT NULL AND {$p}invalidado_por_id IS NOT NULL)))";

        match (DB::getDriverName()) {
            'mysql', 'mariadb' => DB::statement('ALTER TABLE codigos_qr ADD CONSTRAINT codigos_qr_coherencia_check CHECK '.$condicion('')),
            'sqlite' => collect(['insert' => 'INSERT', 'update' => 'UPDATE'])
                ->each(fn (string $evento, string $sufijo) => DB::statement("CREATE TRIGGER codigos_qr_coherencia_check_{$sufijo}"
                    ." BEFORE {$evento} ON codigos_qr FOR EACH ROW WHEN NOT COALESCE({$condicion('NEW.')}, 0)"
                    ." BEGIN SELECT RAISE(ABORT, 'codigos_qr_coherencia_check: una sola ficha y estado coherente'); END")),
            default => throw new RuntimeException('D-09 requiere MySQL/Percona o SQLite para restringir los códigos QR.'),
        };
    }

    public function down(): void
    {
        if (Schema::hasTable('codigos_qr') && DB::table('codigos_qr')->exists()) {
            throw new RuntimeException('No se revierte D-09: existen códigos QR (vigentes o invalidados) que deben conservarse.');
        }
        Schema::dropIfExists('codigos_qr');
    }
};
