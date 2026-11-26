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

/**
 * M8.4: migración aditiva sobre SQLite :memory:. Claves compuestas, unicidad, reglas de forma en base (disparadores
 * en SQLite; CHECK con el mismo nombre en MySQL/Percona, pendiente de validar en un entorno aislado) y reversión que
 * se niega si hay historia de recepción o garantías.
 */
class MigracionM84Test extends TestCase
{
    use RefreshDatabase;

    private const TABLAS = ['presentaciones_entregable', 'evidencias_entregable', 'decisiones_entregable', 'garantias_contrato',
        'versiones_garantia', 'documentos_garantia'];

    private function migracion(): object
    {
        return require database_path('migrations/2027_05_01_000001_crear_recepciones_entregables_garantias_m84.php');
    }

    private function foraneas(string $tabla): array
    {
        return collect(Schema::getForeignKeys($tabla))->map(fn ($f) => $f['foreign_table'].':'.implode(',', $f['columns']).'->'.implode(',', $f['foreign_columns']))->all();
    }

    public function test_crea_tablas_claves_compuestas_unicidad_y_restricciones(): void
    {
        foreach (self::TABLAS as $tabla) {
            $this->assertTrue(Schema::hasTable($tabla), $tabla);
        }
        $presentaciones = $this->foraneas('presentaciones_entregable');
        foreach (['entregables_proyecto:entregable_id,proyecto_id->id,proyecto_id', 'asignaciones_ejecutor:asignacion_id,entregable_id->id,entregable_id',
            'contratos:contrato_id,proyecto_id->id,proyecto_id', 'contrato_partes:contrato_id,proveedor_id->contrato_id,proveedor_id', 'proveedores:proveedor_id->id',
            'users:ejecutor_usuario_id->id', 'users:registrada_por_id->id'] as $fk) {
            $this->assertContains($fk, $presentaciones);
        }
        $this->assertContains('presentaciones_entregable:presentacion_id,entregable_id->id,entregable_id', $this->foraneas('decisiones_entregable'));
        $this->assertContains('versiones_garantia:garantia_id,version_garantia->garantia_id,version', $this->foraneas('documentos_garantia'));
        $this->assertContains('contratos:contrato_id->id', $this->foraneas('garantias_contrato'));
        $unicos = fn (string $tabla) => collect(Schema::getIndexes($tabla))->where('unique', true)->pluck('columns')->all();
        $this->assertContains(['entregable_id', 'numero'], $unicos('presentaciones_entregable'));
        $this->assertContains(['token_envio'], $unicos('presentaciones_entregable'));
        $this->assertContains(['presentacion_id'], $unicos('decisiones_entregable'));
        $this->assertContains(['ruta'], $unicos('evidencias_entregable'));
        $this->assertContains(['garantia_id', 'version'], $unicos('versiones_garantia'));
        $this->assertContains(['token_envio'], $unicos('documentos_garantia'));
        $this->assertContains(['id', 'entregable_id'], $unicos('asignaciones_ejecutor'));
        $this->assertSame([
            'decisiones_entregable_contenido_check_insert', 'decisiones_entregable_contenido_check_update',
            'garantias_contrato_fechas_check_insert', 'garantias_contrato_fechas_check_update',
            'presentaciones_entregable_tipo_check_insert', 'presentaciones_entregable_tipo_check_update',
        ], DB::table('sqlite_master')->where('type', 'trigger')->where('name', 'like', '%_check_%')
            ->whereIn('tbl_name', self::TABLAS)->orderBy('name')->pluck('name')->all());
    }

    public function test_revierte_sin_datos_conserva_lo_previo_y_se_niega_con_historia(): void
    {
        $f = $this->escenario();
        $migracion = $this->migracion();
        $migracion->down();
        foreach (self::TABLAS as $tabla) {
            $this->assertFalse(Schema::hasTable($tabla), $tabla);
        }
        $this->assertNotContains(['id', 'entregable_id'], collect(Schema::getIndexes('asignaciones_ejecutor'))->where('unique', true)->pluck('columns')->all());
        // Datos previos de M5/M8.1–M8.3 intactos.
        $this->assertSame(1, DB::table('entregables_proyecto')->where('id', $f['entregable'])->count());
        $this->assertSame(1, DB::table('asignaciones_ejecutor')->where('id', $f['asignacionExterna'])->count());
        $this->assertSame(1, DB::table('contratos')->where('id', $f['contrato'])->count());
        $migracion->up();

        foreach (['presentacion' => fn () => $this->presentacionInterna($f), 'garantia' => fn () => $this->garantia($f)] as $caso => $crear) {
            $crear();
            try {
                $migracion->down();
                $this->fail("La reversión debía negarse con {$caso}.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('No se revierte M8.4', $e->getMessage());
            }
            $this->assertTrue(Schema::hasTable('presentaciones_entregable'));
            DB::table('decisiones_entregable')->delete();
            DB::table('presentaciones_entregable')->delete();
            DB::table('versiones_garantia')->delete();
            DB::table('garantias_contrato')->delete();
        }
    }

    public function test_la_base_impone_la_forma_de_presentaciones_y_claves_compuestas(): void
    {
        $f = $this->escenario();
        $u = $f['usuario'];
        $interna = ['tipo_ejecucion' => 'interna', 'ejecutor_usuario_id' => $u];
        $externa = ['tipo_ejecucion' => 'externa', 'asignacion_id' => $f['asignacionExterna'], 'proveedor_id' => $f['proveedor'], 'contrato_id' => $f['contrato'],
            'contrato_version' => 1, 'personal_declarado' => 'Cuadrilla del proveedor'];
        $incompatibles = [
            'interna sin ejecutor' => ['ejecutor_usuario_id' => null] + $interna,
            'interna con proveedor y contrato' => ['proveedor_id' => $f['proveedor'], 'contrato_id' => $f['contrato'], 'contrato_version' => 1] + $interna,
            'interna con personal declarado' => ['personal_declarado' => 'Alguien'] + $interna,
            'externa con usuario ejecutor' => ['ejecutor_usuario_id' => $u] + $externa,
            'externa sin asignacion' => ['asignacion_id' => null] + $externa,
            'externa sin personal declarado' => ['personal_declarado' => null] + $externa,
            'externa sin version de contrato' => ['contrato_version' => null] + $externa,
            'numero cero' => ['numero' => 0] + $interna,
            'tipo desconocido' => ['tipo_ejecucion' => 'mixta'] + $interna,
        ];
        foreach ($incompatibles as $caso => $datos) {
            $this->assertRechazada(fn () => DB::table('presentaciones_entregable')->insert($this->filaPresentacion($f, $datos)), $caso, 'presentaciones_entregable_tipo_check');
        }
        $this->assertSame(0, DB::table('presentaciones_entregable')->count());

        $idInterna = DB::table('presentaciones_entregable')->insertGetId($this->filaPresentacion($f, $interna));
        $idExterna = DB::table('presentaciones_entregable')->insertGetId($this->filaPresentacion($f, ['entregable_id' => $f['entregableExterno']] + $externa));
        $this->assertRechazada(fn () => DB::table('presentaciones_entregable')->where('id', $idInterna)->update(['ejecutor_usuario_id' => null]), 'update sin ejecutor', 'presentaciones_entregable_tipo_check');
        $this->assertRechazada(fn () => DB::table('presentaciones_entregable')->where('id', $idExterna)->update(['personal_declarado' => null]), 'update sin personal', 'presentaciones_entregable_tipo_check');

        // Claves compuestas: entregable de otro proyecto, asignación de otro entregable, contrato de otro proyecto, proveedor que no es parte.
        $this->assertRechazada(fn () => DB::table('presentaciones_entregable')->insert($this->filaPresentacion($f, ['proyecto_id' => $f['proyectoAjeno'], 'numero' => 2] + $interna)), 'proyecto ajeno', 'foreign key');
        $this->assertRechazada(fn () => DB::table('presentaciones_entregable')->insert($this->filaPresentacion($f, ['numero' => 2] + $externa)), 'asignacion de otro entregable', 'foreign key');
        $this->assertRechazada(fn () => DB::table('presentaciones_entregable')->insert($this->filaPresentacion($f, ['entregable_id' => $f['entregableExterno'], 'numero' => 2,
            'contrato_id' => $f['contratoAjeno']] + $externa)), 'contrato de otro proyecto', 'foreign key');
        $this->assertRechazada(fn () => DB::table('presentaciones_entregable')->insert($this->filaPresentacion($f, ['entregable_id' => $f['entregableExterno'], 'numero' => 2,
            'proveedor_id' => $f['proveedorAjeno']] + $externa)), 'proveedor que no es parte', 'foreign key');
        // Número repetido por entregable.
        $this->assertRechazada(fn () => DB::table('presentaciones_entregable')->insert($this->filaPresentacion($f, $interna)), 'numero repetido', 'unique');

        // Decisiones: contenido exigido, entregable coherente con la presentación y una sola por presentación.
        $decision = fn (array $cambios) => $cambios + ['presentacion_id' => $idInterna, 'entregable_id' => $f['entregable'], 'entregable_version' => 1,
            'criterio_hash' => str_repeat('a', 64), 'condiciones' => '{}', 'verificada_por_id' => $u, 'created_at' => now()];
        foreach ([
            'conforme sin resultado' => ['decision' => 'conforme'],
            'conforme con motivo' => ['decision' => 'conforme', 'resultado' => 'Verificado', 'motivo' => 'Sobra'],
            'devuelta sin correcciones' => ['decision' => 'devuelta', 'motivo' => 'Faltan cotas'],
            'devuelta con resultado' => ['decision' => 'devuelta', 'motivo' => 'M', 'correcciones' => 'C', 'resultado' => 'R'],
            'decision desconocida' => ['decision' => 'aprobada', 'resultado' => 'R'],
        ] as $caso => $datos) {
            $this->assertRechazada(fn () => DB::table('decisiones_entregable')->insert($decision($datos)), $caso, 'decisiones_entregable_contenido_check');
        }
        $this->assertRechazada(fn () => DB::table('decisiones_entregable')->insert($decision(['decision' => 'conforme', 'resultado' => 'R', 'entregable_id' => $f['entregableExterno']])),
            'decision de otro entregable', 'foreign key');
        $idDecision = DB::table('decisiones_entregable')->insertGetId($decision(['decision' => 'devuelta', 'motivo' => 'Faltan cotas', 'correcciones' => 'Añadir cotas']));
        $this->assertRechazada(fn () => DB::table('decisiones_entregable')->insert($decision(['decision' => 'conforme', 'resultado' => 'Contradictoria'])), 'segunda decision', 'unique');
        $this->assertRechazada(fn () => DB::table('decisiones_entregable')->where('id', $idDecision)->update(['correcciones' => null]), 'update sin correcciones', 'decisiones_entregable_contenido_check');
        // Las presentaciones con decisión no pueden borrarse en base (RESTRICT).
        $this->assertRechazada(fn () => DB::table('presentaciones_entregable')->where('id', $idInterna)->delete(), 'borrar presentacion decidida', 'foreign key');
    }

    public function test_garantias_fechas_y_documentos_ligados_a_version_existente(): void
    {
        $f = $this->escenario();
        $fila = fn (array $cambios) => $cambios + ['token_envio' => (string) Str::uuid(), 'contrato_id' => $f['contrato'], 'tipo' => 'Garantía de reparación',
            'cobertura' => 'Defectos documentados', 'fecha_inicio' => '2027-05-01', 'fecha_vencimiento' => '2027-12-31', 'version' => 1, 'creada_por_id' => $f['usuario'],
            'created_at' => now(), 'updated_at' => now()];
        $this->assertRechazada(fn () => DB::table('garantias_contrato')->insert($fila(['fecha_vencimiento' => '2027-04-30'])), 'vencimiento anterior', 'garantias_contrato_fechas_check');
        $this->assertRechazada(fn () => DB::table('garantias_contrato')->insert($fila(['contrato_id' => 999999])), 'contrato inexistente', 'foreign key');
        $id = DB::table('garantias_contrato')->insertGetId($fila(['fecha_vencimiento' => '2027-05-01']));
        $this->assertRechazada(fn () => DB::table('garantias_contrato')->where('id', $id)->update(['fecha_inicio' => '2027-06-01']), 'update inicio posterior', 'garantias_contrato_fechas_check');
        DB::table('versiones_garantia')->insert(['garantia_id' => $id, 'version' => 1, 'datos' => '{}', 'registrada_por_id' => $f['usuario'], 'created_at' => now()]);
        $this->assertRechazada(fn () => DB::table('versiones_garantia')->insert(['garantia_id' => $id, 'version' => 1, 'datos' => '{}', 'registrada_por_id' => $f['usuario'],
            'created_at' => now()]), 'version repetida', 'unique');
        $documento = fn (int $version) => ['garantia_id' => $id, 'version_garantia' => $version, 'token_envio' => (string) Str::uuid(), 'nombre_original' => 'poliza.pdf',
            'ruta' => 'garantias/'.$id.'/'.Str::uuid().'.pdf', 'mime' => 'application/pdf', 'tamano' => 10, 'registrado_por_id' => $f['usuario'], 'created_at' => now()];
        $this->assertRechazada(fn () => DB::table('documentos_garantia')->insert($documento(2)), 'version inexistente', 'foreign key');
        DB::table('documentos_garantia')->insert($documento(1));
        $this->assertSame(1, DB::table('documentos_garantia')->count());
    }

    // ---------------------------------------------------------------- Ayudantes

    private function assertRechazada(callable $sql, string $caso, string $causa): void
    {
        try {
            $sql();
            $this->fail("La base debía rechazar: {$caso}.");
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase($causa, $e->getMessage(), $caso);
        }
    }

    private function filaPresentacion(array $f, array $cambios): array
    {
        return $cambios + ['proyecto_id' => $f['proyecto'], 'entregable_id' => $f['entregable'], 'token_envio' => (string) Str::uuid(), 'numero' => 1,
            'entregable_version' => 1, 'criterio_hash' => str_repeat('a', 64), 'asignacion_id' => null, 'ejecutor_usuario_id' => null, 'proveedor_id' => null,
            'contrato_id' => null, 'contrato_version' => null, 'personal_declarado' => null, 'resultado' => 'Resultado presentado', 'condiciones' => '{}',
            'registrada_por_id' => $f['usuario'], 'created_at' => now()];
    }

    private function presentacionInterna(array $f): int
    {
        return DB::table('presentaciones_entregable')->insertGetId($this->filaPresentacion($f, ['tipo_ejecucion' => 'interna', 'ejecutor_usuario_id' => $f['usuario']]));
    }

    private function garantia(array $f): int
    {
        return DB::table('garantias_contrato')->insertGetId(['token_envio' => (string) Str::uuid(), 'contrato_id' => $f['contrato'], 'tipo' => 'Garantía',
            'cobertura' => 'Cobertura', 'fecha_inicio' => '2027-05-01', 'fecha_vencimiento' => '2027-12-31', 'version' => 1, 'creada_por_id' => $f['usuario'],
            'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string, int> */
    private function escenario(): array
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
        $entregable = fn (int $proyectoId, int $hito, int $secuencia, string $tipo) => DB::table('entregables_proyecto')->insertGetId(['proyecto_id' => $proyectoId,
            'hito_id' => $hito, 'token_envio' => (string) Str::uuid(), 'secuencia' => $secuencia, 'codigo' => 'H01-E0'.$secuencia, 'nombre' => 'Entregable '.$secuencia,
            'descripcion' => 'Descripción', 'criterio_aceptacion' => 'Criterio', 'fecha_comprometida' => '2027-04-15', 'tipo_ejecucion' => $tipo, 'creado_por_id' => $usuario] + $ahora);

        $proyectoId = $proyecto();
        $proveedorId = $proveedor('Proveedor parte');
        $contratoId = $contrato($proyectoId, $proveedorId);
        $hito = DB::table('hitos_proyecto')->insertGetId(['proyecto_id' => $proyectoId, 'token_envio' => (string) Str::uuid(), 'secuencia' => 1, 'codigo' => 'H01',
            'nombre' => 'Hito', 'resultado_esperado' => 'Resultado', 'fecha_inicio' => '2027-04-10', 'fecha_fin' => '2027-04-20', 'orden' => 1, 'creado_por_id' => $usuario] + $ahora);
        $interno = $entregable($proyectoId, $hito, 1, 'interna');
        $externo = $entregable($proyectoId, $hito, 2, 'externa');
        $asignacion = DB::table('asignaciones_ejecutor')->insertGetId(['proyecto_id' => $proyectoId, 'entregable_id' => $externo, 'token_envio' => (string) Str::uuid(),
            'tipo' => 'externa', 'proveedor_id' => $proveedorId, 'contrato_id' => $contratoId, 'responsabilidad' => 'Montaje', 'activa' => true, 'creado_por_id' => $usuario] + $ahora);
        $otroProyecto = $proyecto();

        return ['usuario' => $usuario, 'proyecto' => $proyectoId, 'entregable' => $interno, 'entregableExterno' => $externo, 'asignacionExterna' => $asignacion,
            'proveedor' => $proveedorId, 'contrato' => $contratoId, 'proyectoAjeno' => $otroProyecto, 'proveedorAjeno' => $proveedor('Proveedor ajeno'),
            'contratoAjeno' => $contrato($otroProyecto, $proveedorId)];
    }
}
