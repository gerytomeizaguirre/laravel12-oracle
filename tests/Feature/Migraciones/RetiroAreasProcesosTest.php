<?php

namespace Tests\Feature\Migraciones;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Versión reducida: tras la migración final no quedan áreas, procesos ni subáreas en el esquema ni en las rutas. */
class RetiroAreasProcesosTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_esquema_no_conserva_areas_procesos_ni_subareas(): void
    {
        foreach (['areas', 'procesos', 'subareas', 'proceso_usuario', 'area_supervisor', 'aprobadores_area', 'proceso_tipo_activo'] as $tabla) {
            $this->assertFalse(Schema::hasTable($tabla), $tabla);
        }
        foreach (['users', 'proyectos_infraestructura', 'infraestructuras_criticas', 'activos', 'tickets', 'materiales', 'almacenes',
            'solicitudes_compra', 'ordenes_compra', 'proveedores', 'movimientos_presupuesto', 'conteos_inventario'] as $tabla) {
            $this->assertFalse(Schema::hasColumn($tabla, 'area_id'), $tabla.'.area_id');
            $this->assertFalse(Schema::hasColumn($tabla, 'proceso_id'), $tabla.'.proceso_id');
        }
    }

    public function test_no_quedan_rutas_de_areas_procesos_ni_subareas(): void
    {
        foreach (['areas.index', 'procesos.index', 'procesos.subareas.show', 'procesos.accesos.index', 'tipos-activo.procesos.aplicar'] as $ruta) {
            $this->assertFalse(Route::has($ruta), $ruta);
        }
    }
}
