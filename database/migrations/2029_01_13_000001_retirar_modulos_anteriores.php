<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versión reducida, migración destructiva final (primera parte): retira de la base los módulos que ya no existen en el
 * código. Requiere un respaldo verificado antes de aplicarse sobre datos reales; no tiene reversión.
 *
 * - Tablas eliminadas: órdenes de trabajo y actividades (M5) con su autorización, recepción y cierre financiero; catálogo
 *   de actividades (M4); planes, ocurrencias, ciclos e intervenciones (M6); órdenes correctivas; recursos y reservas
 *   (M9); proyectos anteriores con su cronograma, entregables, contratos, garantías y designaciones (M8); presupuesto
 *   por orden, compromisos, gastos, pagos y conciliación (M10); cuadrillas, ausencias, especialidades, inspecciones,
 *   plazos SLA, encuestas y el ciclo anterior de tickets.
 * - Columnas retiradas de tablas que se conservan: las referencias a esas tablas en tareas, lecturas, alertas, eventos,
 *   movimientos de material y de presupuesto, registros de tiempo, préstamos, mantenimientos y códigos QR. Los préstamos
 *   pasan a referir, opcionalmente, un proyecto de infraestructura.
 * - Datos: los QR de recursos y las tareas de proyectos anteriores (con sus operadores y su tiempo) se eliminan; los
 *   eventos y reportes de defecto que las citaban conservan su texto sin la referencia. Los movimientos de material y de
 *   presupuesto se conservan sin la referencia a la orden o el proyecto anterior. La bitácora de auditoría no se toca.
 *
 * Áreas, subáreas y procesos se retiran en una migración posterior, cuando los módulos vigentes dejen de usarlos.
 */
return new class extends Migration
{
    private const TABLAS = [
        'actividad_notas', 'actividad_reprogramaciones', 'actividad_transiciones', 'actividades', 'actuaciones_contractuales',
        'ajustes_poscierre', 'aplicaciones_catalogo', 'asignaciones_ejecutor', 'asignaciones_ticket', 'ausencias', 'catalogo_actividades',
        'ciclos_mantenimiento', 'cierres_financieros', 'comprobantes_gasto', 'comprobantes_pago', 'compromisos_presupuestarios',
        'conciliaciones_financieras', 'contrato_partes', 'contratos', 'criterios_version_actividad', 'cuadrilla_integrantes', 'cuadrillas',
        'decisiones_entregable', 'designaciones_contractuales', 'designaciones_economicas', 'documentos_contrato', 'documentos_garantia',
        'encuestas_ticket', 'entregables_proyecto', 'especialidad_usuario', 'especialidades', 'eventos_designacion_contractual',
        'eventos_designacion_economica', 'evidencias', 'evidencias_correccion_economica', 'evidencias_entregable', 'evidencias_resolucion_ticket',
        'evidencias_ticket', 'fotos_inspeccion', 'garantias_contrato', 'gastos', 'hallazgos_inspeccion', 'historial_cronograma_proyecto',
        'hitos_proyecto', 'inspecciones', 'inspecciones_mantenimiento', 'intervenciones_mantenimiento', 'movimientos_compromiso',
        'movimientos_gasto', 'movimientos_pago', 'movimientos_reserva', 'obras_proyecto', 'ocurrencias_mantenimiento',
        'operacion_reprogramaciones', 'operacion_transiciones', 'operaciones', 'ordenes_correctivas', 'pagos', 'partidas_presupuesto',
        'planes_mantenimiento', 'plantillas_inspeccion', 'politicas_sla', 'preguntas_inspeccion', 'presentaciones_entregable', 'presupuestos',
        'proyectos', 'reaperturas_cierre_financiero', 'reaperturas_ticket', 'recepciones_orden', 'rectificaciones_verificacion_ticket',
        'recursos', 'reintegros_pago', 'reservas_recursos', 'resoluciones_ticket', 'respuestas_inspeccion', 'revisiones_intervencion',
        'seguimientos_ticket', 'solicitudes_anulacion_gasto', 'solicitudes_anulacion_pago', 'solicitudes_autorizacion',
        'solicitudes_cierre_compromiso', 'solicitudes_pago', 'solicitudes_prestamo_recurso', 'tareas', 'verificaciones_firma_contrato',
        'verificaciones_ticket', 'versiones_catalogo_actividad', 'versiones_contrato', 'versiones_garantia', 'versiones_plantilla_inspeccion',
        'versiones_presupuesto', 'versiones_proyecto', 'vinculos_ticket_orden', 'vinculos_ticket_proyecto',
    ];

    public function up(): void
    {
        $motor = DB::getDriverName();
        if (! in_array($motor, ['mysql', 'mariadb', 'sqlite'], true)) {
            throw new RuntimeException('La retirada de módulos requiere MySQL/Percona o SQLite.');
        }

        // 1. Comprobación previa: nada se modifica si quedan datos que la versión reducida no sabe conservar.
        $tareasAnteriores = DB::table('tareas_trabajo')->whereNotNull('proyecto_id')->pluck('id');
        if ($tareasAnteriores->isNotEmpty() && DB::table('solicitudes_material')->whereIn('tarea_trabajo_id', $tareasAnteriores)->exists()) {
            throw new RuntimeException('Hay solicitudes de material de tareas de proyectos anteriores: revísalas antes de retirar los módulos.');
        }

        // 2. Datos que dependían de los módulos retirados.
        DB::table('codigos_qr')->whereNotNull('recurso_id')->delete();
        if ($tareasAnteriores->isNotEmpty()) {
            DB::table('tarea_trabajo_operador')->whereIn('tarea_trabajo_id', $tareasAnteriores)->delete();
            DB::table('registros_tiempo')->whereIn('tarea_trabajo_id', $tareasAnteriores)->delete();
            DB::table('eventos_mantenimiento')->whereIn('tarea_trabajo_id', $tareasAnteriores)->update(['tarea_trabajo_id' => null]);
            DB::table('reportes_defecto_material')->whereIn('tarea_trabajo_id', $tareasAnteriores)->update(['tarea_trabajo_id' => null]);
            DB::table('tareas_trabajo')->whereIn('id', $tareasAnteriores)->delete();
        }
        DB::table('registros_tiempo')->whereNotNull('proyecto_id')->whereNull('mantenimiento_id')->whereNull('tarea_trabajo_id')->delete();

        // 3. Referencias de tablas vigentes a las tablas que se retiran.
        // MySQL no deja quitar un índice que sostiene una clave foránea: primero las claves, luego índices y columnas.
        Schema::table('tareas_trabajo', function (Blueprint $table) {
            $table->dropForeign(['actividad_id']);
            $table->dropForeign(['proyecto_id']);
        });
        Schema::table('tareas_trabajo', function (Blueprint $table) {
            $table->dropIndex(['proyecto_id', 'actividad_id']);
            $table->dropColumn(['actividad_id', 'proyecto_id']);
        });
        Schema::table('movimientos_material', function (Blueprint $table) {
            $table->dropForeign(['actividad_id']);
        });
        Schema::table('movimientos_material', function (Blueprint $table) {
            $table->dropIndex(['actividad_id']);
            $table->dropColumn('actividad_id');
        });
        Schema::table('lecturas_medidor', function (Blueprint $table) {
            $table->dropForeign(['intervencion_mantenimiento_id']);
            $table->dropForeign(['operacion_id']);
        });
        Schema::table('lecturas_medidor', function (Blueprint $table) {
            $table->dropUnique('lect_med_intervencion_unique');
            $table->dropColumn(['intervencion_mantenimiento_id', 'operacion_id']);
        });
        foreach (['alertas_condicion' => 'operacion_id', 'eventos_mantenimiento' => 'proyecto_id', 'movimientos_presupuesto' => 'proyecto_id',
            'registros_tiempo' => 'proyecto_id', 'mantenimientos' => 'catalogo_actividad_id'] as $tabla => $columna) {
            Schema::table($tabla, fn (Blueprint $table) => $table->dropConstrainedForeignId($columna));
        }
        Schema::table('prestamos_operador', function (Blueprint $table) {
            $table->dropConstrainedForeignId('proyecto_id');
        });
        Schema::table('prestamos_operador', function (Blueprint $table) {
            $table->foreignId('proyecto_infraestructura_id')->nullable()->after('mantenimiento_id')
                ->constrained('proyectos_infraestructura')->restrictOnDelete();
        });
        $this->codigosQrSoloActivos($motor);

        // 4. Tablas de los módulos retirados (sus disparadores y restricciones desaparecen con ellas).
        Schema::disableForeignKeyConstraints();
        try {
            foreach (self::TABLAS as $tabla) {
                Schema::dropIfExists($tabla);
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    /** Un QR identifica solo un activo: la coherencia exige activo_id y un estado válido. */
    private function codigosQrSoloActivos(string $motor): void
    {
        if ($motor === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS codigos_qr_coherencia_check_insert');
            DB::statement('DROP TRIGGER IF EXISTS codigos_qr_coherencia_check_update');
        } else {
            DB::statement('ALTER TABLE codigos_qr DROP CHECK codigos_qr_coherencia_check');
        }
        Schema::table('codigos_qr', function (Blueprint $table) {
            $table->dropForeign(['recurso_id']);
        });
        Schema::table('codigos_qr', function (Blueprint $table) {
            $table->dropIndex(['recurso_id', 'estado']);
            $table->dropColumn('recurso_id');
        });

        $condicion = fn (string $p) => "({$p}activo_id IS NOT NULL"
            ." AND (({$p}estado = 'vigente' AND {$p}clave_vigente IS NOT NULL AND {$p}invalidado_at IS NULL)"
            ." OR ({$p}estado = 'invalidado' AND {$p}clave_vigente IS NULL AND {$p}invalidado_at IS NOT NULL AND {$p}invalidado_por_id IS NOT NULL)))";
        if ($motor === 'sqlite') {
            foreach (['insert' => 'INSERT', 'update' => 'UPDATE'] as $sufijo => $evento) {
                DB::statement("CREATE TRIGGER codigos_qr_coherencia_check_{$sufijo} BEFORE {$evento} ON codigos_qr FOR EACH ROW"
                    ." WHEN NOT COALESCE({$condicion('NEW.')}, 0)"
                    ." BEGIN SELECT RAISE(ABORT, 'codigos_qr_coherencia_check: un activo y estado coherente'); END");
            }
        } else {
            DB::statement('ALTER TABLE codigos_qr ADD CONSTRAINT codigos_qr_coherencia_check CHECK '.$condicion(''));
        }
    }

    public function down(): void
    {
        throw new RuntimeException('La retirada de los módulos anteriores no se revierte: restaura el respaldo previo a esta migración.');
    }
};
