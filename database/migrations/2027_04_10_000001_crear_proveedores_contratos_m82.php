<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proveedores', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 32)->nullable()->unique();
            $table->uuid('token_envio')->unique();
            $table->string('razon_social', 180);
            $table->string('razon_clave', 180)->unique();
            $table->string('nombre_comercial', 180)->nullable();
            $table->string('identificador_registral', 80)->nullable()->unique();
            $table->string('contacto_comercial', 150);
            $table->string('correo', 180);
            $table->string('telefono', 40);
            $table->string('direccion', 500)->nullable();
            $table->boolean('activo')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['activo', 'razon_social']);
        });
        Schema::create('versiones_proveedor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proveedor_id')->constrained('proveedores')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->json('datos');
            $table->text('motivo')->nullable();
            $table->foreignId('registrada_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['proveedor_id', 'version']);
        });
        Schema::create('contratos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 32)->nullable()->unique();
            $table->uuid('token_envio')->unique();
            $table->foreignId('proyecto_id')->constrained('proyectos')->restrictOnDelete();
            $table->string('referencia', 100);
            $table->string('referencia_clave', 100);
            $table->string('objeto', 200);
            $table->text('alcance');
            $table->decimal('valor', 18, 2);
            $table->char('moneda', 3);
            $table->date('fecha_formalizacion')->nullable();
            $table->date('fecha_inicio');
            $table->date('fecha_vencimiento');
            $table->string('estado', 20)->default('borrador');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('formalizado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('formalizado_at')->nullable();
            $table->timestamps();
            $table->unique(['proyecto_id', 'referencia_clave']);
            $table->index(['estado', 'fecha_vencimiento']);
        });
        Schema::create('contrato_partes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contrato_id')->constrained('contratos')->restrictOnDelete();
            $table->foreignId('proveedor_id')->constrained('proveedores')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['contrato_id', 'proveedor_id']);
        });
        Schema::create('versiones_contrato', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contrato_id')->constrained('contratos')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->json('datos');
            $table->text('motivo')->nullable();
            $table->foreignId('registrada_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['contrato_id', 'version']);
        });
        Schema::create('documentos_contrato', function (Blueprint $table) {
            $table->id();
            $table->uuid('token_envio')->unique();
            $table->foreignId('contrato_id')->constrained('contratos')->restrictOnDelete();
            $table->unsignedInteger('version_contrato');
            $table->string('tipo', 30);
            $table->string('nombre_original', 255);
            $table->string('ruta', 500)->unique();
            $table->string('mime', 100);
            $table->unsignedBigInteger('tamano');
            $table->foreignId('registrado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->foreign(['contrato_id', 'version_contrato'], 'documentos_contrato_version_foreign')
                ->references(['contrato_id', 'version'])->on('versiones_contrato')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['documentos_contrato', 'versiones_contrato', 'contrato_partes', 'contratos', 'versiones_proveedor', 'proveedores'] as $tabla) {
            if (DB::table($tabla)->exists()) {
                throw new RuntimeException('No se revierte M8.2 con proveedores, contratos o documentos históricos.');
            }
        }
        foreach (['documentos_contrato', 'versiones_contrato', 'contrato_partes', 'contratos', 'versiones_proveedor', 'proveedores'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
