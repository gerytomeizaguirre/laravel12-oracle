<?php

use Illuminate\Database\Migrations\Migration;
use App\Support\Zona;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 5 (mejora 2): inspecciones dinámicas. Solo añade tablas; no modifica ni puebla tablas existentes.
 *
 * - `plantillas_inspeccion`: identidad con código permanente y restricción opcional a un tipo de activo.
 * - `versiones_plantilla_inspeccion` y `preguntas_inspeccion`: contenido inmutable; editar publica la versión N+1.
 * - `inspecciones`: cada registro conserva la versión usada, su contexto (proceso → subárea → activo; orden →
 *   actividad) y la confirmación autenticada (actor, instante y SHA-256 del contenido). Una vez registrada no se
 *   modifica ni se borra (disparadores en SQLite y MySQL/Percona), y no crea órdenes, tickets ni sanciones.
 * - `respuestas_inspeccion`, `fotos_inspeccion` (archivos privados) y `hallazgos_inspeccion`: también inmutables.
 */
return new class extends Migration
{
    private const INMUTABLES = ['inspecciones', 'respuestas_inspeccion', 'fotos_inspeccion', 'hallazgos_inspeccion',
        'versiones_plantilla_inspeccion', 'preguntas_inspeccion'];

    public function up(): void
    {
        Schema::create('plantillas_inspeccion', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 40)->unique();
            $table->foreignId('tipo_activo_id')->nullable()->constrained('tipos_activo')->restrictOnDelete();
            $table->boolean('activa')->default(true);
            $table->unsignedInteger('version_actual')->default(1);
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['activa', 'tipo_activo_id']);
        });

        Schema::create('versiones_plantilla_inspeccion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plantilla_inspeccion_id')->constrained('plantillas_inspeccion')->restrictOnDelete();
            $table->unsignedInteger('numero');
            $table->unsignedInteger('version_base')->nullable();
            $table->string('nombre', 150);
            $table->text('instrucciones')->nullable();
            $table->foreignId('publicada_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['plantilla_inspeccion_id', 'numero'], 'ver_insp_plantilla_numero_unique');
        });

        Schema::create('preguntas_inspeccion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('version_plantilla_inspeccion_id')->constrained('versiones_plantilla_inspeccion')->restrictOnDelete();
            $table->unsignedSmallInteger('orden');
            $table->string('seccion', 100)->nullable();
            $table->string('enunciado', 300);
            $table->string('tipo', 20); // si_no, medicion, texto
            $table->boolean('valor_esperado')->nullable(); // si_no: respuesta conforme
            $table->string('unidad', 30)->nullable();
            $table->decimal('minimo', 14, 4)->nullable();
            $table->decimal('maximo', 14, 4)->nullable();
            $table->boolean('obligatoria')->default(true);
            $table->boolean('requiere_foto')->default(false);
            $table->timestamps();
            $table->unique(['version_plantilla_inspeccion_id', 'orden'], 'preg_insp_version_orden_unique');
        });

        Schema::create('inspecciones', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 40)->unique();
            $table->string('token_envio', 64)->nullable()->unique();
            $table->foreignId('plantilla_inspeccion_id')->constrained('plantillas_inspeccion')->restrictOnDelete();
            $table->foreignId('version_plantilla_inspeccion_id')->constrained('versiones_plantilla_inspeccion')->restrictOnDelete();
            $table->foreignId('proceso_id')->constrained('procesos')->restrictOnDelete();
            $table->foreignId('subarea_id')->nullable()->constrained('subareas')->restrictOnDelete();
            $table->foreignId('activo_id')->nullable()->constrained('activos')->restrictOnDelete();
            $table->foreignId('operacion_id')->nullable()->constrained('operaciones')->restrictOnDelete();
            $table->foreignId('actividad_id')->nullable()->constrained('actividades')->restrictOnDelete();
            $table->string('resultado', 20); // conforme, no_conforme
            $table->text('observaciones')->nullable();
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            // Instante de la confirmación en UTC; la interfaz lo presenta en Zona::ZONA.
            $table->timestamp('firmada_at');
            $table->char('firma_hash', 64);
            $table->timestamps();
            $table->index(['proceso_id', 'firmada_at']);
            $table->index(['activo_id', 'firmada_at']);
            $table->index('operacion_id');
            $table->index('actividad_id');
            $table->index(['creado_por_id', 'firmada_at']);
        });

        Schema::create('respuestas_inspeccion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inspeccion_id')->constrained('inspecciones')->restrictOnDelete();
            $table->foreignId('pregunta_inspeccion_id')->constrained('preguntas_inspeccion')->restrictOnDelete();
            $table->boolean('valor_si_no')->nullable();
            $table->decimal('valor_numero', 14, 4)->nullable();
            $table->text('valor_texto')->nullable();
            $table->boolean('conforme')->nullable(); // null: pregunta de texto o sin responder (opcional)
            $table->string('comentario', 1000)->nullable();
            $table->timestamps();
            $table->unique(['inspeccion_id', 'pregunta_inspeccion_id'], 'resp_insp_inspeccion_pregunta_unique');
        });

        Schema::create('fotos_inspeccion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inspeccion_id')->constrained('inspecciones')->restrictOnDelete();
            $table->foreignId('respuesta_inspeccion_id')->nullable()->constrained('respuestas_inspeccion')->restrictOnDelete();
            $table->string('ruta', 255)->unique();
            $table->string('nombre_original', 160);
            $table->string('mime', 50);
            $table->unsignedInteger('tamano');
            $table->char('sha256', 64);
            $table->timestamps();
        });

        Schema::create('hallazgos_inspeccion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inspeccion_id')->constrained('inspecciones')->restrictOnDelete();
            $table->foreignId('respuesta_inspeccion_id')->nullable()->constrained('respuestas_inspeccion')->restrictOnDelete();
            $table->string('descripcion', 1000);
            $table->string('prioridad', 20);
            $table->timestamps();
        });

        foreach (self::INMUTABLES as $tabla) {
            foreach (['UPDATE', 'DELETE'] as $evento) {
                $nombre = $tabla.'_inmutable_'.strtolower($evento);
                match (DB::getDriverName()) {
                    'sqlite' => DB::statement("CREATE TRIGGER {$nombre} BEFORE {$evento} ON {$tabla} FOR EACH ROW"
                        ." BEGIN SELECT RAISE(ABORT, '{$nombre}: registro de inspección inmutable'); END"),
                    'mysql', 'mariadb' => DB::unprepared("CREATE TRIGGER {$nombre} BEFORE {$evento} ON {$tabla} FOR EACH ROW"
                        ." SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$nombre}: registro de inspección inmutable'"),
                    default => throw new RuntimeException('Las inspecciones requieren MySQL/Percona o SQLite.'),
                };
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('plantillas_inspeccion') && DB::table('plantillas_inspeccion')->exists()) {
            throw new RuntimeException('No se revierten las inspecciones: existen plantillas o registros que deben conservarse.');
        }
        foreach (self::INMUTABLES as $tabla) {
            foreach (['update', 'delete'] as $evento) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$tabla}_inmutable_{$evento}");
            }
        }
        foreach (['hallazgos_inspeccion', 'fotos_inspeccion', 'respuestas_inspeccion', 'inspecciones', 'preguntas_inspeccion',
            'versiones_plantilla_inspeccion', 'plantillas_inspeccion'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
