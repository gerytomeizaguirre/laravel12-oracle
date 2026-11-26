<?php

namespace Tests\Feature\Proyectos;

use App\Models\Operacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigracionContratosM82Test extends TestCase
{
    use RefreshDatabase;

    public function test_tablas_indices_y_reversion_vacia_conservan_ordenes(): void
    {
        $this->assertTrue(Schema::hasColumns('proveedores', ['codigo', 'razon_social', 'razon_clave', 'identificador_registral', 'activo', 'version']));
        $this->assertTrue(Schema::hasColumns('contratos', ['codigo', 'proyecto_id', 'referencia_clave', 'valor', 'moneda', 'estado', 'version']));
        $this->assertTrue(Schema::hasColumns('documentos_contrato', ['contrato_id', 'version_contrato', 'ruta', 'token_envio']));
        $this->assertTrue(collect(Schema::getIndexes('proveedores'))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['razon_clave']));
        $this->assertTrue(collect(Schema::getIndexes('contratos'))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['proyecto_id', 'referencia_clave']));
        $this->assertTrue(collect(Schema::getIndexes('contrato_partes'))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['contrato_id', 'proveedor_id']));
        $orden = Operacion::factory()->create();
        $migracion = require database_path('migrations/2027_04_10_000001_crear_proveedores_contratos_m82.php');
        $migracion->down();
        $this->assertFalse(Schema::hasTable('contratos'));
        $this->assertTrue(Operacion::query()->whereKey($orden->id)->exists());
        $migracion->up();
        $this->assertTrue(Schema::hasTable('contratos'));
    }
}
