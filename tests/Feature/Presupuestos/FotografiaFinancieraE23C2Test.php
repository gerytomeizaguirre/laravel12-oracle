<?php

namespace Tests\Feature\Presupuestos;

use App\Enums\EstadoCierreFinanciero;
use App\Enums\EstadoOperacion;
use App\Models\Actividad;
use App\Models\CierreFinanciero;
use App\Models\Moneda;
use App\Models\Operacion;
use App\Queries\Presupuestos\ConciliacionEconomica;
use App\Queries\Presupuestos\VigenciaCierreFinanciero;
use App\Support\Concurrencia\LecturaConsistente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * E2.3C.2: la evaluación por lotes (evaluarVarias) produce exactamente la misma evaluación y la misma huella que la
 * evaluación individual, con consultas financieras constantes; y la lectura consistente no escribe ni anida.
 * La consistencia frente a escrituras concurrentes se prueba en Percona real (laboratorio E2.3C.2), no en SQLite.
 */
class FotografiaFinancieraE23C2Test extends TestCase
{
    use ContextoConciliacion, RefreshDatabase;

    // «proyectos» se excluye: el requisito técnico también lo consulta por orden.
    private const TABLAS_FINANCIERAS = ['presupuestos', 'contratos', 'compromisos_presupuestarios', 'gastos', 'pagos',
        'comprobantes_gasto', 'comprobantes_pago', 'versiones_presupuesto'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        Storage::fake('public');
        $this->incidenciasResueltas();
    }

    private function nuevaOrden(string $prefijo, EstadoOperacion $estado = EstadoOperacion::Planificada): Operacion
    {
        $this->operacion = Operacion::factory()->en($this->area, $this->laura)->estado($estado)->create([
            'codigo' => $prefijo.'-'.strtoupper(Str::random(6)), 'nombre' => "Orden {$prefijo}",
            'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31', 'proceso_id' => $this->procesoOrden->id,
        ]);
        $this->tarea = Actividad::factory()->en($this->operacion, $this->pedro)->create([
            'codigo' => $prefijo.'-A-'.strtoupper(Str::random(5)), 'fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10',
        ]);

        return $this->operacion;
    }

    private function solicitar(): CierreFinanciero
    {
        $this->solicitarHttp()->assertSessionHasNoErrors();

        return CierreFinanciero::query()->where('abierta_operacion_id', $this->operacion->id)->sole();
    }

    /** @return array<string, Operacion> escenario → orden (cada escenario usa el flujo HTTP real) */
    private function escenarios(): array
    {
        $o = ['inicial_sin_presupuesto' => $this->operacion];
        $o['sin_presupuesto'] = $this->nuevaOrden('SINP');

        $o['borrador'] = $this->nuevaOrden('BORR');
        $this->crear()->assertSessionHasNoErrors();
        $this->partida()->assertSessionHasNoErrors();

        $o['aprobado_tecnico_pendiente'] = $this->nuevaOrden('APRO');
        $this->autorizado('10000');

        $o['varias_versiones'] = $this->nuevaOrden('VERS');
        $this->autorizado('10000');
        $this->versionCon('12000');
        $this->versionCon('9000', false);

        $o['compromisos_y_ajustes'] = $this->nuevaOrden('COMP');
        $this->autorizado('10000');
        $c = $this->compromisoActivo('3000');
        $this->ajustarCompromiso($c, 'incremento', '500')->assertSessionHasNoErrors();
        $this->ajustarCompromiso($c, 'reduccion', '200')->assertSessionHasNoErrors();
        $this->compromisoPropuesto('700');

        $o['gastos_pagos_comprobantes'] = $this->nuevaOrden('GAST');
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('4000', $this->compromisoActivo('5000')->id);
        $this->pagoRegistrado($gasto, '1500');
        $this->pagoRegistrado($gasto, '1000');
        $this->borradorPago($gasto, '500');

        // Otra moneda y contratos: orden central de un proyecto externo (contrato por proyecto), presupuesto en XTT y
        // contrato del proyecto en XTS (la aplicación rechaza vincularlo; aun así la moneda es incoherente).
        $this->catalogo('moneda', 'XTT', 'Segunda moneda de prueba');
        $contrato = $this->nuevoContrato($this->proyectoExterno(), '15000.00', 'XTS');
        $o['otra_moneda_y_contrato'] = $this->operacion;
        $xts = $this->moneda;
        $this->moneda = Moneda::query()->where('codigo', 'XTT')->sole();
        $this->autorizado('20000');
        $this->compromisoActivo('15000');
        $this->assertSame('XTS', $contrato->moneda);
        $this->moneda = $xts;

        $o['solicitud_vigente'] = $this->nuevaOrden('VIGE');
        $this->ordenConciliable();
        $this->solicitar();

        $o['solicitud_desactualizada'] = $this->nuevaOrden('DESA');
        $this->ordenConciliable();
        $this->solicitar();
        $this->compromisoPropuesto('300');

        $o['cancelada'] = $this->nuevaOrden('CANC');
        $this->autorizado('1000');
        $this->cancelarOrden()->assertSessionHasNoErrors();

        return array_map(fn (Operacion $op) => $op->fresh(), $o);
    }

    /** Partes comparables de una evaluación (los modelos de versión se comparan por id, número y total). */
    private static function normalizar(array $e): array
    {
        $version = fn ($v) => $v === null ? null : [$v->id, $v->numero, (string) $v->total_estimado];

        return ['version_autorizada' => $version($e['version_autorizada']), 'version_vigente' => $version($e['version_vigente'])]
            + array_diff_key($e, ['version_autorizada' => true, 'version_vigente' => true]);
    }

    public function test_evaluacion_por_lotes_identica_a_la_individual_en_todos_los_escenarios(): void
    {
        $ordenes = $this->escenarios();
        $conciliacion = app(ConciliacionEconomica::class);
        $individuales = array_map(fn (Operacion $op) => $conciliacion->evaluar($op), $ordenes);
        // Orden inverso y una orden repetida: el reparto por orden no depende de la posición en el lote.
        $lote = collect(array_reverse($ordenes))->push($ordenes['borrador'])->values();
        $porLotes = $conciliacion->evaluarVarias($lote);

        $this->assertCount(count($ordenes), $porLotes);
        foreach ($ordenes as $escenario => $op) {
            $this->assertSame(self::normalizar($individuales[$escenario]), self::normalizar($porLotes[$op->id]), "Escenario {$escenario}");
        }
        // Cobertura real de los escenarios (no son evaluaciones triviales).
        $resultados = array_map(fn ($e) => $e['resultado']->value, $individuales);
        $this->assertSame('no_aplica', $resultados['sin_presupuesto']);
        $this->assertSame('conciliado', $resultados['solicitud_vigente']);
        $this->assertSame('pendiente_conciliacion', $resultados['solicitud_desactualizada']);
        $this->assertSame('bloqueado', $resultados['otra_moneda_y_contrato']);
        $this->assertSame('XTT', $individuales['otra_moneda_y_contrato']['moneda']);
        $this->assertSame('3300.00', $individuales['compromisos_y_ajustes']['importes']['comprometido']);
        $this->assertSame(['4000.00', '2500.00'], [$individuales['gastos_pagos_comprobantes']['importes']['gastado'], $individuales['gastos_pagos_comprobantes']['importes']['pagado']]);
        $this->assertSame(3, $individuales['varias_versiones']['version_vigente']->numero);
        $this->assertSame(2, $individuales['varias_versiones']['version_autorizada']->numero);
        $this->assertCount(count($ordenes), array_unique(array_column($individuales, 'huella')));

        // Compatibilidad con huellas ya guardadas: la solicitud vigente coincide y la desactualizada no.
        $vigente = CierreFinanciero::query()->where('operacion_id', $ordenes['solicitud_vigente']->id)->sole();
        $desactualizada = CierreFinanciero::query()->where('operacion_id', $ordenes['solicitud_desactualizada']->id)->sole();
        $this->assertSame($vigente->huella, $porLotes[$ordenes['solicitud_vigente']->id]['huella']);
        $this->assertNotSame($desactualizada->huella, $porLotes[$ordenes['solicitud_desactualizada']->id]['huella']);
        $this->assertSame([$vigente->id => true, $desactualizada->id => false],
            app(VigenciaCierreFinanciero::class)->vigencias(collect([$vigente, $desactualizada])));
    }

    public function test_modelos_de_orden_obsoletos_no_se_combinan_con_finanzas_nuevas(): void
    {
        $obsoleta = $this->operacion->fresh();
        $this->autorizado('10000');
        DB::table('operaciones')->where('id', $obsoleta->id)->update(['estado' => EstadoOperacion::EnRevision->value]);

        $consulta = app(ConciliacionEconomica::class);
        $esperada = $consulta->evaluar($obsoleta->fresh())['huella'];
        $this->assertNotSame(EstadoOperacion::EnRevision, $obsoleta->estado);
        $this->assertSame($esperada, $consulta->evaluar($obsoleta)['huella']);
        $this->assertSame($esperada, $consulta->evaluarVarias(collect([$obsoleta]))[$obsoleta->id]['huella']);
    }

    public function test_las_consultas_financieras_de_vigencias_no_crecen_con_las_solicitudes(): void
    {
        $contar = function (): array {
            $pendientes = CierreFinanciero::query()->where('estado', EstadoCierreFinanciero::PendienteAutorizacion->value)->get();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $vigencias = app(VigenciaCierreFinanciero::class)->vigencias($pendientes);
            $consultas = DB::getQueryLog();
            DB::disableQueryLog();
            $financieras = array_filter($consultas, fn ($q) => (bool) preg_match('/\bfrom "('.implode('|', self::TABLAS_FINANCIERAS).')"/', $q['query']));
            $escrituras = array_filter($consultas, fn ($q) => (bool) preg_match('/^\s*(insert|update|delete|replace)\b/i', $q['query']));

            return [count($vigencias), count($financieras), count($consultas), count($escrituras)];
        };

        $this->nuevaOrden('UNA');
        $this->ordenConciliable();
        $this->solicitar();
        [$n1, $financieras1, $total1, $escrituras1] = $contar();
        foreach (['DOS', 'TRES', 'CUATRO'] as $prefijo) {
            $this->nuevaOrden($prefijo);
            $this->ordenConciliable();
            $this->solicitar();
        }
        [$n4, $financieras4, $total4, $escrituras4] = $contar();

        $this->assertSame([1, 4], [$n1, $n4]);
        // Una consulta por tabla financiera para todo el lote (antes: unas 13 por solicitud).
        $this->assertSame($financieras1, $financieras4);
        $this->assertLessThanOrEqual(12, $financieras4);
        // El crecimiento restante es el requisito técnico, que sigue consultándose por orden (RequisitosOrden).
        $this->assertLessThan(($total1 - 1) * 4, $total4);
        $this->assertSame([0, 0], [$escrituras1, $escrituras4]);
    }

    public function test_lectura_consistente_dentro_de_una_transaccion_exterior_no_anida_ni_crea_otra(): void
    {
        $nivel = DB::transactionLevel();
        $this->assertGreaterThan(0, $nivel); // RefreshDatabase: propietario exterior.

        $this->assertSame($nivel, LecturaConsistente::ejecutar(fn () => DB::transactionLevel()));
        $this->assertSame($nivel, DB::transactionLevel());
    }

    public function test_lectura_consistente_sin_transaccion_abre_una_breve_y_revierte_si_falla(): void
    {
        config(['database.connections.lectura_e23c2' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        $db = DB::connection('lectura_e23c2');
        Schema::connection('lectura_e23c2')->create('marcas', fn ($t) => $t->id());

        $this->assertSame(0, $db->transactionLevel());
        $this->assertSame(1, LecturaConsistente::ejecutar(fn () => $db->transactionLevel(), 'lectura_e23c2'));
        $this->assertSame(0, $db->transactionLevel());

        try {
            LecturaConsistente::ejecutar(function () use ($db) {
                $db->table('marcas')->insert(['id' => 1]);
                throw new RuntimeException('fallo de lectura');
            }, 'lectura_e23c2');
            $this->fail('Debía propagar la excepción.');
        } catch (RuntimeException $e) {
            $this->assertSame('fallo de lectura', $e->getMessage());
        }
        $this->assertSame([0, 0], [$db->transactionLevel(), $db->table('marcas')->count()]);
        DB::purge('lectura_e23c2');
    }

    public function test_la_memoria_de_huellas_solo_vive_dentro_de_una_fotografia_propia(): void
    {
        $calculos = [];
        $calcular = function (array $ids) use (&$calculos) {
            $calculos[] = $ids;

            return array_combine($ids, array_map(fn ($id) => "h{$id}", $ids));
        };

        // Dentro de una transacción ajena (RefreshDatabase) no se recuerda nada: el propietario podría escribir.
        LecturaConsistente::recordarVarios('prueba', [1, 2], $calcular);
        LecturaConsistente::recordarVarios('prueba', [1, 2], $calcular);
        $this->assertSame([[1, 2], [1, 2]], $calculos);

        // En una fotografía propia (otra conexión sin transacción) cada clave se calcula una vez; al salir se olvida.
        config(['database.connections.lectura_e23c2' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $calculos = [];
        $valores = LecturaConsistente::ejecutar(fn () => [
            LecturaConsistente::recordarVarios('prueba', [1, 2], $calcular),
            LecturaConsistente::recordarVarios('prueba', [2, 3], $calcular),
        ], 'lectura_e23c2');
        $this->assertSame([[1 => 'h1', 2 => 'h2'], [2 => 'h2', 3 => 'h3']], $valores);
        $this->assertSame([[1, 2], [3]], $calculos);
        LecturaConsistente::recordarVarios('prueba', [1], $calcular);
        $this->assertSame([[1, 2], [3], [1]], $calculos);
        DB::purge('lectura_e23c2');
    }

    public function test_reporte_y_panel_conservan_la_interpretacion_con_lectura_consistente(): void
    {
        $this->nuevaOrden('VIG');
        $this->ordenConciliable();
        $vigente = $this->solicitar();
        $this->nuevaOrden('DES');
        $this->ordenConciliable();
        $desactualizada = $this->solicitar();
        $this->compromisoPropuesto('100');
        $auditoria = DB::table('eventos_auditoria')->count();

        $this->actingAs($this->laura)->get(route('reportes.index', ['reporte' => 'economico', 'fecha' => 'creacion',
            'desde' => Operacion::hoy(), 'hasta' => Operacion::hoy()]))->assertOk()
            ->assertSee("Solicitud {$vigente->codigo} pendiente de autorización (no confirmado)")
            ->assertSee("Solicitud {$desactualizada->codigo} desactualizada")
            ->assertSee('Solicitudes de cierre pendientes desactualizadas');
        $this->actingAs($this->laura)->get(route('panel.indicadores'))->assertOk()->assertSee('Solicitudes pendientes con datos económicos cambiados');
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('Los datos económicos cambiaron desde la solicitud');

        // Las lecturas no escriben ni auditan (la exportación sí registra su propia auditoría de exportación).
        $this->assertSame($auditoria, DB::table('eventos_auditoria')->count());
        $this->assertSame([EstadoCierreFinanciero::PendienteAutorizacion, EstadoCierreFinanciero::PendienteAutorizacion],
            [$vigente->fresh()->estado, $desactualizada->fresh()->estado]);
    }
}
