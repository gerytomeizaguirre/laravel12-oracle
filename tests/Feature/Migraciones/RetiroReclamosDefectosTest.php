<?php

namespace Tests\Feature\Migraciones;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Ajuste del asesor: sin reclamos a proveedores ni manejo de material defectuoso, en el esquema ni en las rutas. */
class RetiroReclamosDefectosTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_quedan_tablas_columnas_ni_rutas_de_reclamos_y_defectos(): void
    {
        $this->assertFalse(Schema::hasTable('reclamos_proveedor'));
        $this->assertFalse(Schema::hasTable('reportes_defecto_material'));
        $this->assertFalse(Schema::hasColumn('lineas_orden_compra', 'cantidad_defectuosa'));
        $this->assertFalse(Schema::hasColumn('lineas_orden_compra', 'cantidad_sustituida'));
        $this->assertFalse(Schema::hasColumn('lineas_recepcion_compra', 'cantidad_defectuosa'));
        foreach (['estado', 'bloqueado_at', 'bloqueado_por_id', 'motivo_bloqueo', 'decidido_at', 'decidido_por_id'] as $columna) {
            $this->assertFalse(Schema::hasColumn('lotes_material', $columna), 'lotes_material.'.$columna);
        }
        foreach (['reclamos.index', 'reclamos.show', 'reclamos.desde-defecto', 'defectos-material.store', 'defectos-material.decidir'] as $ruta) {
            $this->assertFalse(Route::has($ruta), $ruta);
        }
    }
}
