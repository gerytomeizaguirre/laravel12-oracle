<?php

namespace Tests\Feature\Integracion;

use App\Actions\Activos\GestionarIndisponibilidad;
use App\Actions\Proyectos\GestionarDesignacionContractual;
use App\Actions\Proyectos\GestionProveedores;
use App\Enums\EstadoOperacion;
use App\Enums\FacultadContractual;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * B-26 (activos/mantenimiento) y B-31 (proveedores) son procesos independientes: no se crea una relación funcional
 * entre ellos. Esta prueba cubre lo que comparten: las listas permitidas de RegistrarAuditoria, el inventario y el
 * orden de migraciones y la tabla de rutas.
 */
class InteraccionesB26B31Test extends TestCase
{
    use ConAutorizacionTecnica, ContextoActivos, RefreshDatabase;

    public function test_bitacora_conserva_las_claves_de_cada_entrega_sin_textos_libres_ni_cruces(): void
    {
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 8, 0, 0, Operacion::ZONA));
        $admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $proceso = $this->proceso(['area_id' => $area->id]);
        $bomba = $this->activo($proceso, $this->tipo([$proceso]));
        $laura = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $area->supervisores()->attach($laura->id);
        $pedro = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        foreach ([$laura, $pedro] as $persona) {
            $proceso->usuarios()->attach($persona, ['activo' => true]);
        }

        // B-26: período B-25 e intervención vinculada.
        $periodo = app(GestionarIndisponibilidad::class)->abrir($laura, $bomba,
            ['causa' => 'Fuga en el sello de la bomba', 'programada' => '0', 'token_apertura' => (string) Str::uuid()]);
        $orden = Operacion::factory()->en($area, $laura)->create(['proceso_id' => $proceso->id, 'activo_id' => $bomba->id]);
        Actividad::factory()->en($orden, $pedro)->create();
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 10, 0, 0, Operacion::ZONA));
        $this->actingAs($pedro)->post(route('operaciones.intervencion.store', $orden), [
            'tipo' => 'correctiva', 'resultado' => 'resuelta', 'ejecutor_id' => $pedro->id, 'periodo_indisponibilidad_id' => $periodo->id,
            'inicio_real' => '2027-03-01T08:30', 'fin_real' => '2027-03-01T09:15', 'diagnostico' => 'Sello desgastado en la cara rotativa.',
            'trabajo_realizado' => 'Cambio del sello y purga de la línea.', 'observaciones' => '', 'recomendaciones' => '',
        ])->assertSessionHasNoErrors();

        // B-31: proveedor persona individual.
        app(GestionarDesignacionContractual::class)->designar($admin, ['user_id' => $laura->id, 'facultad' => FacultadContractual::Gestor->value,
            'area_id' => $area->id, 'proceso_id' => $proceso->id, 'vigente_desde' => now()->format('Y-m-d H:i:s'),
            'vigente_hasta' => now()->addYear()->format('Y-m-d H:i:s'), 'motivo' => 'Designación para la prueba cruzada.']);
        $proveedor = app(GestionProveedores::class)->crear($laura, ['token_envio' => (string) Str::uuid(), 'tipo' => 'persona',
            'area_id' => $area->id, 'proceso_id' => $proceso->id, 'razon_social' => 'Rosa Elvira Mejía', 'contacto_comercial' => 'Rosa Mejía',
            'correo' => 'rmejia@ejemplo.test', 'telefono' => '3333-4444']);

        $intervencion = DB::table('eventos_auditoria')->where('accion', 'operacion.intervencion_registrada')->sole();
        $alta = DB::table('eventos_auditoria')->where('accion', 'proveedor.creado')->sole();
        $valoresIntervencion = json_decode((string) $intervencion->valores, true);
        $valoresAlta = json_decode((string) $alta->valores, true);
        $this->assertSame(['antes' => null, 'despues' => $periodo->id], $valoresIntervencion['periodo_indisponibilidad_id']);
        $this->assertSame('persona', $valoresAlta['tipo']);
        $this->assertSame((int) $proveedor->id, (int) $alta->entidad_id);
        // Cada entidad conserva solo sus claves: el tipo no aparece en la orden ni el período en el proveedor.
        $this->assertArrayNotHasKey('tipo', $valoresIntervencion);
        $this->assertArrayNotHasKey('periodo_indisponibilidad_id', $valoresAlta);
        $bitacora = DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE);
        foreach (['Fuga en el sello', 'Sello desgastado', 'Rosa Elvira', 'rmejia', '3333-4444'] as $texto) {
            $this->assertStringNotContainsString($texto, $bitacora);
        }
    }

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
            '2028_12_16_000001_agregar_sla_mantenimientos', '2029_01_01_000001_organizar_por_infraestructura', '2029_01_02_000001_ciclo_mantenimiento_revision', '2029_01_03_000001_operadores_tarea_trabajo', '2029_01_04_000001_tickets_simplificados', '2029_01_05_000001_inventario_por_infraestructura', '2029_01_06_000001_solicitudes_material', '2029_01_07_000001_defectos_material', '2029_01_08_000001_transferencias_solicitadas', '2029_01_09_000001_reclamos_proveedor', '2029_01_10_000001_finanzas_por_infraestructura', '2029_01_11_000001_proyectos_infraestructura', '2029_01_12_000001_avisos_riesgo'],
            DB::table('migrations')->where('migration', '>=', '2028_07_01')->orderBy('id')->pluck('migration')->all());
        $this->assertTrue(DB::table('migrations')->where('migration', '2028_03_02_000001_contratacion_independiente_d06')->exists());
        $this->assertTrue(\Schema::hasColumn('proveedores', 'tipo'));

        $nombres = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->getName())->filter()->values();
        $this->assertSame([], $nombres->duplicates()->values()->all());
        foreach (['operaciones.intervencion.store', 'operaciones.intervencion.update', 'activos.indisponibilidad.index',
            'proveedores.store', 'proveedores.update', 'proveedores.show'] as $nombre) {
            $this->assertContains('auth', Route::getRoutes()->getByName($nombre)->gatherMiddleware(), $nombre);
        }
    }
}
