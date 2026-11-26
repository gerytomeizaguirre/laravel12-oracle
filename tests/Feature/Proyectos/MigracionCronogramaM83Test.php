<?php

namespace Tests\Feature\Proyectos;

use App\Models\Operacion;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/** M8.3: migración aditiva sobre SQLite :memory:; la reversión se niega si hay cronograma registrado. */
class MigracionCronogramaM83Test extends TestCase
{
    use RefreshDatabase;

    private function migracion(): object
    {
        return require database_path('migrations/2027_04_20_000001_crear_cronograma_proyectos_m83.php');
    }

    public function test_crea_tablas_con_claves_compuestas_y_unicidad(): void
    {
        foreach (['hitos_proyecto', 'entregables_proyecto', 'asignaciones_ejecutor', 'historial_cronograma_proyecto'] as $tabla) {
            $this->assertTrue(Schema::hasTable($tabla), $tabla);
        }
        $indices = collect(Schema::getIndexes('asignaciones_ejecutor'));
        $this->assertTrue($indices->contains(fn ($i) => $i['unique'] && $i['columns'] === ['clave_activa']));
        $foraneas = collect(Schema::getForeignKeys('asignaciones_ejecutor'))->map(fn ($f) => $f['foreign_table'].':'.implode(',', $f['columns']));
        $this->assertContains('contratos:contrato_id,proyecto_id', $foraneas);
        $this->assertContains('contrato_partes:contrato_id,proveedor_id', $foraneas);
        $this->assertContains('entregables_proyecto:entregable_id,proyecto_id', $foraneas);
        $this->assertContains('hitos_proyecto:hito_id,proyecto_id', collect(Schema::getForeignKeys('entregables_proyecto'))
            ->map(fn ($f) => $f['foreign_table'].':'.implode(',', $f['columns'])));
        $this->assertTrue(collect(Schema::getIndexes('historial_cronograma_proyecto'))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['entidad', 'entidad_id', 'version']));
    }

    public function test_revierte_sin_datos_y_se_niega_con_cronograma(): void
    {
        $operacion = Operacion::factory()->create();
        $migracion = $this->migracion();
        $migracion->down();
        $this->assertFalse(Schema::hasTable('hitos_proyecto'));
        $this->assertTrue(Schema::hasTable('contratos'));
        $this->assertTrue(Operacion::query()->whereKey($operacion->id)->exists());
        $migracion->up();

        $usuario = User::factory()->create();
        $proyectoId = DB::table('proyectos')->insertGetId(['token_envio' => (string) Str::uuid(), 'operacion_id' => $operacion->id, 'alcance' => 'Alcance',
            'modalidad' => 'interna', 'creado_por_id' => $usuario->id, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hitos_proyecto')->insert(['proyecto_id' => $proyectoId, 'token_envio' => (string) Str::uuid(), 'secuencia' => 1, 'codigo' => 'H01',
            'nombre' => 'Hito', 'resultado_esperado' => 'Resultado', 'fecha_inicio' => '2027-04-10', 'fecha_fin' => '2027-04-20', 'orden' => 1,
            'estado' => 'planificado', 'version' => 1, 'creado_por_id' => $usuario->id, 'created_at' => now(), 'updated_at' => now()]);
        try {
            $migracion->down();
            $this->fail('La reversión debía negarse con hitos registrados.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No se revierte M8.3', $e->getMessage());
        }
        $this->assertSame(1, DB::table('hitos_proyecto')->count());
    }

    /**
     * Base de datos, no formularios: filas incompatibles insertadas o actualizadas con SQL directo se rechazan.
     * SQLite: disparadores asignaciones_ejecutor_tipo_check_{insert,update}. MySQL/Percona: CHECK con el mismo nombre
     * (esta suite corre en SQLite :memory:; la rama MySQL queda para el entorno aislado de Percona).
     */
    public function test_la_base_impone_la_exclusion_entre_usuario_y_proveedor(): void
    {
        $f = $this->escenarioAsignacion();
        $fila = fn (array $cambios) => $cambios + ['proyecto_id' => $f['proyecto'], 'entregable_id' => $f['entregable'], 'token_envio' => (string) Str::uuid(),
            'responsabilidad' => 'Responsabilidad', 'activa' => true, 'creado_por_id' => $f['usuario'], 'created_at' => now(), 'updated_at' => now()];
        $mecanismo = DB::getDriverName() === 'sqlite'
            ? DB::table('sqlite_master')->where('type', 'trigger')->where('tbl_name', 'asignaciones_ejecutor')->orderBy('name')->pluck('name')->all()
            : DB::table('information_schema.check_constraints')->where('constraint_schema', DB::getDatabaseName())->where('constraint_name', 'asignaciones_ejecutor_tipo_check')->pluck('constraint_name')->all();
        $this->assertSame(DB::getDriverName() === 'sqlite'
            ? ['asignaciones_ejecutor_tipo_check_insert', 'asignaciones_ejecutor_tipo_check_update'] : ['asignaciones_ejecutor_tipo_check'], $mecanismo);

        $u = $f['usuario'];
        $p = $f['proveedor'];
        $c = $f['contrato'];
        $incompatibles = [
            'interna con usuario y proveedor' => ['tipo' => 'interna', 'usuario_id' => $u, 'proveedor_id' => $p, 'contrato_id' => $c],
            'interna sin usuario' => ['tipo' => 'interna'],
            'interna con contrato' => ['tipo' => 'interna', 'usuario_id' => $u, 'contrato_id' => $c],
            'externa con usuario' => ['tipo' => 'externa', 'usuario_id' => $u, 'proveedor_id' => $p, 'contrato_id' => $c],
            'externa sin contrato' => ['tipo' => 'externa', 'proveedor_id' => $p],
            'externa sin proveedor' => ['tipo' => 'externa', 'contrato_id' => $c],
            'externa sin ejecutor' => ['tipo' => 'externa'],
            'tipo desconocido' => ['tipo' => 'mixta', 'usuario_id' => $u],
        ];
        foreach ($incompatibles as $caso => $datos) {
            $this->assertRechazada(fn () => DB::table('asignaciones_ejecutor')->insert($fila($datos)), $caso);
        }
        $this->assertSame(0, DB::table('asignaciones_ejecutor')->count());

        // Las dos formas válidas se aceptan (las claves compuestas siguen vigentes) …
        $interna = DB::table('asignaciones_ejecutor')->insertGetId($fila(['tipo' => 'interna', 'usuario_id' => $u]));
        $externa = DB::table('asignaciones_ejecutor')->insertGetId($fila(['tipo' => 'externa', 'proveedor_id' => $p, 'contrato_id' => $c]));
        // … pero un UPDATE directo no puede volverlas incompatibles.
        $this->assertRechazada(fn () => DB::table('asignaciones_ejecutor')->where('id', $interna)->update(['proveedor_id' => $p, 'contrato_id' => $c]), 'update interna + proveedor');
        $this->assertRechazada(fn () => DB::table('asignaciones_ejecutor')->where('id', $interna)->update(['usuario_id' => null]), 'update interna sin usuario');
        $this->assertRechazada(fn () => DB::table('asignaciones_ejecutor')->where('id', $externa)->update(['usuario_id' => $u]), 'update externa + usuario');
        $this->assertRechazada(fn () => DB::table('asignaciones_ejecutor')->where('id', $externa)->update(['tipo' => 'interna']), 'update cambio de tipo');
        // Retirar (columnas ajenas a la regla) sigue funcionando.
        DB::table('asignaciones_ejecutor')->where('id', $externa)->update(['activa' => false, 'motivo_retiro' => 'Retiro']);
        $this->assertSame([[$u, null, null], [null, $p, $c]], DB::table('asignaciones_ejecutor')->orderBy('id')->get()
            ->map(fn ($a) => [$a->usuario_id === null ? null : (int) $a->usuario_id, $a->proveedor_id === null ? null : (int) $a->proveedor_id,
                $a->contrato_id === null ? null : (int) $a->contrato_id])->all());

        // Las claves compuestas se mantienen: contrato de otro proyecto o proveedor que no es parte se rechazan.
        $this->assertRechazada(fn () => DB::table('asignaciones_ejecutor')->insert($fila(['tipo' => 'externa', 'proveedor_id' => $f['ajeno'], 'contrato_id' => $c])), 'proveedor no parte', 'foreign key');
        $this->assertRechazada(fn () => DB::table('asignaciones_ejecutor')->insert($fila(['tipo' => 'externa', 'proveedor_id' => $p, 'contrato_id' => $f['contratoAjeno']])), 'contrato ajeno', 'foreign key');
    }

    private function assertRechazada(callable $sql, string $caso, string $causa = 'asignaciones_ejecutor_tipo_check'): void
    {
        try {
            $sql();
            $this->fail("La base debía rechazar: {$caso}.");
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase($causa, $e->getMessage(), $caso);
        }
    }

    /** @return array<string, int> */
    private function escenarioAsignacion(): array
    {
        $usuario = User::factory()->create()->id;
        $ahora = ['created_at' => now(), 'updated_at' => now()];
        $proyecto = fn () => DB::table('proyectos')->insertGetId(['token_envio' => (string) Str::uuid(), 'operacion_id' => Operacion::factory()->create()->id,
            'alcance' => 'Alcance', 'modalidad' => 'mixta', 'creado_por_id' => $usuario, 'version' => 1] + $ahora);
        $proveedor = fn (string $nombre) => DB::table('proveedores')->insertGetId(['token_envio' => (string) Str::uuid(), 'razon_social' => $nombre,
            'razon_clave' => mb_strtolower($nombre), 'contacto_comercial' => 'Contacto', 'correo' => 'c@e.test', 'telefono' => '1', 'creado_por_id' => $usuario] + $ahora);
        $contrato = fn (int $proyectoId, int $proveedorId) => tap(DB::table('contratos')->insertGetId(['token_envio' => (string) Str::uuid(), 'proyecto_id' => $proyectoId,
            'referencia' => 'R'.$proyectoId, 'referencia_clave' => 'r'.$proyectoId, 'objeto' => 'Objeto', 'alcance' => 'Alcance', 'valor' => 1, 'moneda' => 'HNL',
            'fecha_inicio' => '2027-01-01', 'fecha_vencimiento' => '2027-12-31', 'creado_por_id' => $usuario] + $ahora),
            fn (int $id) => DB::table('contrato_partes')->insert(['contrato_id' => $id, 'proveedor_id' => $proveedorId, 'created_at' => now()]));

        $proyectoId = $proyecto();
        $proveedorId = $proveedor('Proveedor parte');
        $hito = DB::table('hitos_proyecto')->insertGetId(['proyecto_id' => $proyectoId, 'token_envio' => (string) Str::uuid(), 'secuencia' => 1, 'codigo' => 'H01',
            'nombre' => 'Hito', 'resultado_esperado' => 'Resultado', 'fecha_inicio' => '2027-04-10', 'fecha_fin' => '2027-04-20', 'orden' => 1, 'creado_por_id' => $usuario] + $ahora);
        $entregable = DB::table('entregables_proyecto')->insertGetId(['proyecto_id' => $proyectoId, 'hito_id' => $hito, 'token_envio' => (string) Str::uuid(),
            'secuencia' => 1, 'codigo' => 'H01-E01', 'nombre' => 'Entregable', 'descripcion' => 'Descripción', 'criterio_aceptacion' => 'Criterio',
            'fecha_comprometida' => '2027-04-15', 'tipo_ejecucion' => 'externa', 'creado_por_id' => $usuario] + $ahora);

        return ['usuario' => $usuario, 'proyecto' => $proyectoId, 'entregable' => $entregable, 'proveedor' => $proveedorId,
            'contrato' => $contrato($proyectoId, $proveedorId), 'ajeno' => $proveedor('Proveedor ajeno'), 'contratoAjeno' => $contrato($proyecto(), $proveedorId)];
    }
}
