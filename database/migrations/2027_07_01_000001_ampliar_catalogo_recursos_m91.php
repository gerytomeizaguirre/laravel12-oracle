<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M9.1: amplía el catálogo preliminar `recursos` (M5 anterior) sin crear una tabla paralela ni tocar
 * `reservas_recursos`. Solo añade columnas anulables o con valor inicial: los recursos anteriores quedan
 * sin proceso, subárea ni activo, con versión 1 y sin datos de inactivación.
 *
 * - Contexto: proceso, subárea y activo con claves simples y compuestas hacia (id, proceso_id), como las
 *   órdenes M5.1 (MATCH SIMPLE en SQLite y MySQL/Percona 8.4). `activo_id` es único: un activo M3 se
 *   representa como mucho por un recurso.
 * - Reglas por fila (SQLite: disparadores BEFORE INSERT/UPDATE; MySQL: CHECK con nombre): capacidad
 *   entera positiva, recurso individual = 1 sin unidad, recurso por cantidad con unidad, activo solo para
 *   individuales con proceso, subárea con proceso, versión ≥ 1 e inactivación completa si y solo si el
 *   estado es «inactivo».
 * - SQLite reconstruye la tabla al añadir claves foráneas: los disparadores se crean después. Una migración
 *   futura que reconstruya `recursos` en SQLite debe volver a crearlos.
 * - Percona 8.4 no se ha verificado en este entorno.
 */
return new class extends Migration
{
    /** Condición por fila; `{n}` es «NEW.» en los disparadores de SQLite y vacío en el CHECK de MySQL. */
    private const CONDICION = "{n}cantidad_total >= 1
        AND {n}tipo IN ('individual', 'cantidad')
        AND {n}estado IN ('disponible', 'mantenimiento', 'fuera_servicio', 'inactivo')
        AND ({n}tipo <> 'individual' OR ({n}cantidad_total = 1 AND {n}unidad IS NULL))
        AND ({n}tipo <> 'cantidad' OR {n}unidad IS NOT NULL)
        AND ({n}activo_id IS NULL OR ({n}tipo = 'individual' AND {n}proceso_id IS NOT NULL))
        AND ({n}subarea_id IS NULL OR {n}proceso_id IS NOT NULL)
        AND {n}version >= 1
        AND (({n}estado <> 'inactivo' AND {n}inactivado_at IS NULL AND {n}inactivado_por_id IS NULL AND {n}motivo_inactivacion IS NULL)
            OR ({n}estado = 'inactivo' AND {n}inactivado_at IS NOT NULL AND {n}inactivado_por_id IS NOT NULL AND {n}motivo_inactivacion IS NOT NULL))";

    private static function condicion(string $prefijo): string
    {
        return str_replace('{n}', $prefijo, self::CONDICION);
    }

    public function up(): void
    {
        Schema::table('recursos', function (Blueprint $table) {
            $table->unsignedBigInteger('proceso_id')->nullable();
            $table->unsignedBigInteger('subarea_id')->nullable();
            $table->unsignedBigInteger('activo_id')->nullable();
            $table->text('observaciones')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->uuid('token_envio')->nullable();
            $table->unsignedBigInteger('inactivado_por_id')->nullable();
            $table->timestamp('inactivado_at')->nullable();
            $table->text('motivo_inactivacion')->nullable();

            $table->unique('token_envio', 'recursos_token_envio_unique');
            $table->unique('activo_id', 'recursos_activo_unique');
            $table->index(['proceso_id', 'estado'], 'recursos_proceso_estado_index');
            $table->index(['subarea_id', 'proceso_id'], 'recursos_subarea_proceso_index');
            $table->index(['activo_id', 'proceso_id'], 'recursos_activo_proceso_index');
            $table->index('inactivado_por_id', 'recursos_inactivado_por_index');
            $table->foreign('proceso_id', 'recursos_proceso_id_foreign')->references('id')->on('procesos')->restrictOnDelete();
            $table->foreign('subarea_id', 'recursos_subarea_id_foreign')->references('id')->on('subareas')->restrictOnDelete();
            $table->foreign('activo_id', 'recursos_activo_id_foreign')->references('id')->on('activos')->restrictOnDelete();
            $table->foreign(['subarea_id', 'proceso_id'], 'recursos_subarea_proceso_foreign')
                ->references(['id', 'proceso_id'])->on('subareas')->restrictOnDelete();
            $table->foreign(['activo_id', 'proceso_id'], 'recursos_activo_proceso_foreign')
                ->references(['id', 'proceso_id'])->on('activos')->restrictOnDelete();
            $table->foreign('inactivado_por_id', 'recursos_inactivado_por_foreign')->references('id')->on('users')->restrictOnDelete();
        });

        $driver = DB::connection($this->getConnection())->getDriverName();
        if ($driver === 'sqlite') {
            foreach (['INSERT', 'UPDATE'] as $evento) {
                DB::unprepared('CREATE TRIGGER recursos_m91_'.strtolower($evento)." BEFORE {$evento} ON recursos
                    WHEN NOT (".self::condicion('NEW.').")
                    BEGIN SELECT RAISE(ABORT, 'recurso inconsistente'); END");
            }
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement('ALTER TABLE recursos ADD CONSTRAINT recursos_m91_check CHECK ('.self::condicion('').')');
        }
    }

    public function down(): void
    {
        $conDatos = DB::table('recursos')->where(fn ($q) => $q->whereNotNull('proceso_id')->orWhereNotNull('subarea_id')
            ->orWhereNotNull('activo_id')->orWhereNotNull('observaciones')->orWhereNotNull('token_envio')
            ->orWhereNotNull('inactivado_at')->orWhere('estado', 'inactivo')->orWhere('version', '>', 1))->exists();
        if ($conDatos) {
            throw new RuntimeException('No se revierte M9.1: hay recursos con contexto, versiones, envíos o inactivaciones que deben conservarse.');
        }

        $driver = DB::connection($this->getConnection())->getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS recursos_m91_insert');
            DB::unprepared('DROP TRIGGER IF EXISTS recursos_m91_update');
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement('ALTER TABLE recursos DROP CHECK recursos_m91_check');
        }

        // MySQL elimina claves por nombre; SQLite solo por columnas (reconstruye la tabla).
        $porNombre = $driver !== 'sqlite';
        Schema::table('recursos', function (Blueprint $table) use ($porNombre) {
            foreach ([
                [['inactivado_por_id'], 'recursos_inactivado_por_foreign'],
                [['activo_id', 'proceso_id'], 'recursos_activo_proceso_foreign'],
                [['subarea_id', 'proceso_id'], 'recursos_subarea_proceso_foreign'],
                [['activo_id'], 'recursos_activo_id_foreign'],
                [['subarea_id'], 'recursos_subarea_id_foreign'],
                [['proceso_id'], 'recursos_proceso_id_foreign'],
            ] as [$columnas, $nombre]) {
                $table->dropForeign($porNombre ? $nombre : $columnas);
            }
            $table->dropIndex('recursos_inactivado_por_index');
            $table->dropIndex('recursos_activo_proceso_index');
            $table->dropIndex('recursos_subarea_proceso_index');
            $table->dropIndex('recursos_proceso_estado_index');
            $table->dropUnique('recursos_activo_unique');
            $table->dropUnique('recursos_token_envio_unique');
            $table->dropColumn(['proceso_id', 'subarea_id', 'activo_id', 'observaciones', 'version', 'token_envio',
                'inactivado_por_id', 'inactivado_at', 'motivo_inactivacion']);
        });
    }
};
