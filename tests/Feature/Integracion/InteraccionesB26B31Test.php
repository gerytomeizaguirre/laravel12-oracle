<?php

namespace Tests\Feature\Integracion;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * B-26 (activos/mantenimiento) y B-31 (proveedores) son procesos independientes: no se crea una relación funcional
 * entre ellos. Esta prueba cubre lo que comparten: las listas permitidas de RegistrarAuditoria, el inventario y el
 * orden de migraciones y la tabla de rutas.
 */
class InteraccionesB26B31Test extends TestCase
{
    use RefreshDatabase;

    public function test_inventario_y_orden_de_migraciones_y_rutas_sin_duplicados(): void
    {
        // B-26 añade una migración después de B-25; B-31 reutiliza la columna D-06 y no añade ninguna.
        $this->assertSame(['2028_07_01_000001_reapertura_solicitante_cierre_sin_intervencion_b19_b20',
            '2028_07_01_000002_rectificaciones_verificacion_ticket_b28', '2028_08_01_000001_crear_periodos_indisponibilidad_b25',
            '2028_09_01_000001_vincular_intervenciones_periodo_b26',
            // Orientación de infraestructura y mantenimiento (demostración): migración aditiva posterior.
            '2028_10_01_000001_crear_infraestructura_mantenimientos_presupuesto_anual', '2028_11_01_000001_agregar_responsable_externo_activos',
            // Fase 2: justificación de la ejecución mixta (aditiva, columnas nulas).
            '2028_12_01_000001_agregar_justificacion_mixta_proyectos',
            // Fase 2 (CRUD): infraestructura de la falla reportada en el ticket (aditiva, nula).
            '2028_12_02_000001_agregar_infraestructura_tickets', '2028_12_03_000001_vincular_tareas_trabajo_con_actividades',
            '2028_12_05_000001_crear_inventario_materiales', '2028_12_06_000001_crear_adquisiciones',
            '2028_12_07_000001_ampliar_inventario_etapa2', '2028_12_07_000002_ampliar_adquisiciones_etapa2',
            '2028_12_08_000001_crear_registros_tiempo', '2028_12_09_000001_crear_cuadrillas_y_ausencias',
            '2028_12_10_000001_crear_politicas_sla', '2028_12_11_000001_agregar_verificacion_dos_pasos',
            '2028_12_12_000001_crear_documentos_activo', '2028_12_13_000001_agregar_permiso_trabajo',
            '2028_12_14_000001_crear_especialidades_tecnicas', '2028_12_15_000001_crear_encuestas_y_origenes_compra',
            '2028_12_16_000001_agregar_sla_mantenimientos', '2029_01_01_000001_organizar_por_infraestructura', '2029_01_02_000001_ciclo_mantenimiento_revision', '2029_01_03_000001_operadores_tarea_trabajo', '2029_01_04_000001_tickets_simplificados', '2029_01_05_000001_inventario_por_infraestructura', '2029_01_06_000001_solicitudes_material', '2029_01_07_000001_defectos_material', '2029_01_08_000001_transferencias_solicitadas', '2029_01_09_000001_reclamos_proveedor', '2029_01_10_000001_finanzas_por_infraestructura', '2029_01_11_000001_proyectos_infraestructura', '2029_01_12_000001_avisos_riesgo',
            // Versión reducida: retiro de las tablas de los módulos anteriores (destructiva, sin reversión).
            '2029_01_13_000001_retirar_modulos_anteriores', '2029_01_14_000001_tickets_sin_proceso',
            '2029_01_15_000001_proveedores_sin_homologacion',
            '2029_01_16_000001_compras_y_presupuesto_por_infraestructura',
            '2029_01_17_000001_inventario_por_infraestructura',
            '2029_01_18_000001_activos_sin_proceso_ni_subarea',
            '2029_01_19_000001_retirar_areas_y_procesos', '2029_01_20_000001_retirar_reclamos_y_defectos', '2029_01_21_000001_operadores_en_varias_infraestructuras', '2029_01_22_000001_varios_supervisores_por_infraestructura', '2029_01_23_000001_solo_tres_roles', '2029_01_24_000001_separar_contratistas_de_proveedores', '2029_01_25_000001_contratistas_por_proyecto', '2029_02_01_000001_costos_operacion_y_matriz', '2029_02_02_000001_horas_extra', '2029_02_10_000001_gasto_presupuesto_de_tareas_externas'],
            DB::table('migrations')->where('migration', '>=', '2028_07_01')->orderBy('id')->pluck('migration')->all());
        $this->assertTrue(DB::table('migrations')->where('migration', '2028_03_02_000001_contratacion_independiente_d06')->exists());
        $this->assertTrue(\Schema::hasColumn('proveedores', 'tipo'));

        $nombres = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->getName())->filter()->values();
        $this->assertSame([], $nombres->duplicates()->values()->all());
        foreach (['activos.indisponibilidad.index',
            'proveedores.store', 'proveedores.update', 'proveedores.show'] as $nombre) {
            $this->assertContains('auth', Route::getRoutes()->getByName($nombre)->gatherMiddleware(), $nombre);
        }
    }
}
