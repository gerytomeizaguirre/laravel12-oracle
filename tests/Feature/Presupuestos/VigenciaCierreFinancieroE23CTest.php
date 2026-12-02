<?php

namespace Tests\Feature\Presupuestos;

use App\Enums\EstadoActividad;
use App\Enums\EstadoCierreFinanciero;
use App\Enums\EstadoOperacion;
use App\Enums\ResultadoConciliacion;
use App\Models\CierreFinanciero;
use App\Models\ConciliacionFinanciera;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\User;
use App\Queries\Dashboard\PanelOperativo;
use App\Queries\Presupuestos\VigenciaCierreFinanciero;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\ResolverFiltrosReporte;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * E2.3C (P5): una solicitud de cierre financiero pendiente cuyos datos económicos cambiaron no se presenta como vigente
 * (panel, reporte económico y vista de conciliación), sin escribir en lecturas, sin aprobar nada y sin habilitar RF-086.
 * La desactualización persistente y auditada sigue ocurriendo solo al registrar una nueva evaluación (M10.5).
 */
class VigenciaCierreFinancieroE23CTest extends TestCase
{
    use ContextoConciliacion, RefreshDatabase;

    private const TOTAL_VIGENTES = 'Solicitudes de cierre pendientes de autorización (no son cierres confirmados)';

    private const TOTAL_DESACTUALIZADAS = 'Solicitudes de cierre pendientes desactualizadas (datos económicos cambiados; requieren nueva evaluación)';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        Storage::fake('public');
    }

    private function solicitudPendiente(): CierreFinanciero
    {
        $this->ordenConciliable();
        $this->solicitarHttp()->assertSessionHasNoErrors();

        return CierreFinanciero::query()->where('operacion_id', $this->operacion->id)->sole();
    }

    private function solicitudVigente(CierreFinanciero $cierre): bool
    {
        return app(VigenciaCierreFinanciero::class)->vigencias(collect([$cierre->fresh()]))[$cierre->id];
    }

    /** @return array{0: int, 1: int} pendientes vigentes y desactualizadas según el panel económico autorizado */
    private function panel(?User $actor = null): array
    {
        $f = app(PanelOperativo::class)->consultar($actor ?? $this->laura, null, null)['finanzas'];

        return [$f['solicitudes_pendientes'], $f['solicitudes_desactualizadas']];
    }

    /** @return array{fila: array<string, mixed>, totales: array<string, mixed>} */
    private function reporte(?User $actor = null): array
    {
        $actor ??= $this->laura;
        $reporte = app(CatalogoReportes::class)->obtener('economico');
        $filtros = app(ResolverFiltrosReporte::class)->resolver($reporte, $actor, ['fecha' => 'creacion', 'desde' => Operacion::hoy(), 'hasta' => Operacion::hoy()]);

        return ['fila' => collect($reporte->filas($actor, $filtros, 0, 10000))->firstWhere('orden', $this->operacion->codigo),
            'totales' => collect($reporte->totales($actor, $filtros))->keyBy('etiqueta')->all()];
    }

    private function auditoriaFinanciera(): int
    {
        return DB::table('eventos_auditoria')->whereIn('entidad_tipo', ['conciliacion', 'cierre_financiero'])->count();
    }

    private function assertDesactualizadaSinEscribir(CierreFinanciero $cierre, int $auditoria): void
    {
        $this->assertFalse($this->solicitudVigente($cierre));
        $this->assertSame([0, 1], $this->panel());
        $r = $this->reporte();
        $this->assertStringContainsString("Solicitud {$cierre->codigo} desactualizada", $r['fila']['cierre']);
        $this->assertStringNotContainsString('pendiente de autorización (no confirmado)', $r['fila']['cierre']);
        $this->assertSame([0, 1], [$r['totales'][self::TOTAL_VIGENTES]['valor'], $r['totales'][self::TOTAL_DESACTUALIZADAS]['valor']]);
        $this->actingAs($this->laura)->get(route('panel.indicadores'))->assertOk()
            ->assertSee('Solicitudes pendientes con datos económicos cambiados');
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('Los datos económicos cambiaron desde la solicitud');
        // Las lecturas no cambian estados ni auditan: la desactualización persistente es de la evaluación (M10.5).
        $this->assertSame([EstadoCierreFinanciero::PendienteAutorizacion, $this->operacion->id], [$cierre->fresh()->estado, $cierre->fresh()->abierta_operacion_id]);
        $this->assertSame($auditoria, $this->auditoriaFinanciera());
    }

    public function test_1_solicitud_sin_cambios_posteriores_sigue_vigente(): void
    {
        $cierre = $this->solicitudPendiente();

        $this->assertTrue($this->solicitudVigente($cierre));
        $this->assertSame([1, 0], $this->panel());
        $r = $this->reporte();
        $this->assertStringContainsString("Solicitud {$cierre->codigo} pendiente de autorización (no confirmado)", $r['fila']['cierre']);
        $this->assertStringNotContainsString('desactualizada', $r['fila']['conciliacion']);
        $this->assertSame(1, $r['totales'][self::TOTAL_VIGENTES]['valor']);
        $this->assertArrayNotHasKey(self::TOTAL_DESACTUALIZADAS, $r['totales']);
        $this->actingAs($this->laura)->get(route('panel.indicadores'))->assertOk()->assertDontSee('Solicitudes pendientes con datos económicos cambiados');
    }

    public function test_2_y_6_un_compromiso_posterior_la_vuelve_desactualizada(): void
    {
        $cierre = $this->solicitudPendiente();
        $auditoria = $this->auditoriaFinanciera();

        $this->compromisoPropuesto('300');

        $this->assertDesactualizadaSinEscribir($cierre, $auditoria);
    }

    public function test_3_una_modificacion_administrativa_no_afecta_su_vigencia(): void
    {
        $cierre = $this->solicitudPendiente();
        $o = $this->operacion->fresh();

        // Prioridad: fuera de la huella económica y del alcance autorizable (M5.3).
        $this->actingAs($this->laura)->put(route('operaciones.update', $o), [
            'nombre' => $o->nombre, 'objetivo' => $o->objetivo, 'descripcion' => $o->descripcion, 'supervisor_id' => $o->supervisor_id,
            'prioridad' => $o->prioridad->value === 'alta' ? 'baja' : 'alta',
            'fecha_inicio' => $o->fecha_inicio->format('Y-m-d'), 'fecha_limite' => $o->fecha_limite->format('Y-m-d'),
        ])->assertSessionHasNoErrors();
        $this->assertNotSame($o->prioridad, $this->operacion->fresh()->prioridad);

        $this->assertTrue($this->solicitudVigente($cierre));
        $this->assertSame([1, 0], $this->panel());
    }

    public function test_4_una_nueva_version_del_presupuesto_la_vuelve_desactualizada(): void
    {
        $cierre = $this->solicitudPendiente();
        $auditoria = $this->auditoriaFinanciera();

        // Las partidas solo cambian en una versión borrador nueva; la versión aprobada y sus partidas no se modifican.
        $this->nuevaVersion()->assertSessionHasNoErrors();

        $this->assertDesactualizadaSinEscribir($cierre, $auditoria);
        $this->assertSame('10000.00', $cierre->conciliacion->autorizado, 'La fotografía conserva el autorizado evaluado.');
    }

    public function test_5_un_pago_registrado_no_admite_ajustes_y_la_solicitud_sigue_vigente(): void
    {
        $cierre = $this->solicitudPendiente();
        $pago = Pago::query()->where('operacion_id', $this->operacion->id)->sole();
        $movimientos = DB::table('movimientos_pago')->count();
        $comprobantes = DB::table('comprobantes_pago')->count();

        // Con la orden conciliada todo gasto está pagado: un pago registrado es definitivo (sin devoluciones, D-05) y su
        // evidencia es histórica. Ningún flujo de pagos puede dejar obsoleta la solicitud; los intentos no escriben.
        $this->cancelarPago($pago)->assertSessionHasErrors('estado');
        $this->evidencia($pago)->assertSessionHasErrors('archivo');

        $this->assertSame([$movimientos, $comprobantes], [DB::table('movimientos_pago')->count(), DB::table('comprobantes_pago')->count()]);
        $this->assertTrue($this->solicitudVigente($cierre));
        $this->assertSame([1, 0], $this->panel());
    }

    public function test_6_un_compromiso_activado_cambia_los_importes_y_la_fotografia_lo_advierte(): void
    {
        $cierre = $this->solicitudPendiente();
        $auditoria = $this->auditoriaFinanciera();

        $this->compromisoActivo('300');

        $this->assertDesactualizadaSinEscribir($cierre, $auditoria);
        $this->assertStringContainsString('desactualizada: los importes cambiaron después de esta evaluación', $this->reporte()['fila']['conciliacion']);
        $this->assertSame('8000.00', $cierre->conciliacion->fresh()->comprometido, 'La fotografía no se reescribe.');
    }

    public function test_7_no_se_puede_solicitar_con_una_evaluacion_obsoleta(): void
    {
        $this->ordenConciliable();
        $vista = $this->conciliacion()['huella'];
        $this->compromisoPropuesto('300');

        $this->solicitarHttp(huella: $vista)->assertSessionHasErrors('huella');
        $this->assertSame(0, CierreFinanciero::query()->count());
    }

    public function test_8_y_9_nueva_evaluacion_desactualiza_una_sola_vez_aunque_se_repita(): void
    {
        $cierre = $this->solicitudPendiente();
        $foto = $cierre->conciliacion;
        $this->compromisoPropuesto('300');
        $token = (string) Str::uuid();

        $this->evaluarHttp(token: $token)->assertSessionHasNoErrors();
        $this->evaluarHttp(token: $token)->assertSessionHasNoErrors();

        $cierre->refresh();
        $nueva = ConciliacionFinanciera::query()->latest('id')->firstOrFail();
        $this->assertSame([EstadoCierreFinanciero::Desactualizado, null, $nueva->id], [$cierre->estado, $cierre->abierta_operacion_id, $cierre->conciliacion_posterior_id]);
        $this->assertSame(ResultadoConciliacion::Pendiente, $nueva->resultado, 'Nada se aprueba automáticamente.');
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'conciliacion.desactualizada')->count());
        $this->assertSame(2, ConciliacionFinanciera::query()->count(), 'Reenviar el mismo token no crea otra fotografía.');
        // Una evaluación nueva resuelve la advertencia; la solicitud queda en el historial como desactualizada.
        $this->assertSame([0, 0], $this->panel());
        $this->assertStringContainsString("Solicitud {$cierre->codigo}: Desactualizada", $this->reporte()['fila']['cierre']);
        // 11. Historial: la fotografía original es inmutable.
        $this->assertSame(['8000.00', ResultadoConciliacion::Conciliado], [$foto->fresh()->gastado, $foto->fresh()->resultado]);
        // Con datos no conciliados no se acepta una solicitud nueva.
        $this->solicitarHttp()->assertSessionHasErrors('cierre');
    }

    public function test_10_una_evaluacion_fallida_revierte_todo_y_no_pierde_la_solicitud(): void
    {
        $cierre = $this->solicitudPendiente();
        $this->compromisoPropuesto('300');
        $fotos = ConciliacionFinanciera::query()->count();
        $auditoria = $this->auditoriaFinanciera();
        DB::listen(function (QueryExecuted $q): void {
            if (str_starts_with(strtolower(ltrim($q->sql)), 'insert') && str_contains($q->sql, 'eventos_auditoria')
                && in_array('conciliacion.desactualizada', $q->bindings, true)) {
                throw new RuntimeException('Fallo simulado al auditar la desactualización.');
            }
        });

        try {
            $this->withoutExceptionHandling()->evaluarHttp();
            $this->fail('Debía propagarse el fallo simulado.');
        } catch (RuntimeException $e) {
            $this->assertSame('Fallo simulado al auditar la desactualización.', $e->getMessage());
        }

        $this->assertSame([$fotos, $auditoria], [ConciliacionFinanciera::query()->count(), $this->auditoriaFinanciera()]);
        $this->assertSame([EstadoCierreFinanciero::PendienteAutorizacion, $this->operacion->id], [$cierre->fresh()->estado, $cierre->fresh()->abierta_operacion_id]);
        $this->assertFalse($this->solicitudVigente($cierre), 'Sin evaluación confirmada, la solicitud sigue advertida como desactualizada.');
    }

    public function test_12_un_cambio_en_otra_orden_no_afecta_su_solicitud(): void
    {
        $otra = $this->solicitudPendiente();
        $primera = $this->operacion;

        $this->operacion = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)
            ->create(['proceso_id' => $this->procesoOrden->id, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $this->tarea = $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);
        $propia = $this->solicitudPendiente();
        $this->compromisoPropuesto('300');

        $this->assertFalse($this->solicitudVigente($propia));
        $this->assertTrue($this->solicitudVigente($otra));
        $this->assertSame([1, 1], $this->panel());
        $this->operacion = $primera;
        $this->assertStringContainsString('pendiente de autorización (no confirmado)', $this->reporte()['fila']['cierre']);
    }

    public function test_13_y_14_sin_permiso_financiero_no_se_ve_ni_se_evalua_y_rf086_sigue_bloqueado(): void
    {
        $cierre = $this->solicitudPendiente();
        $this->compromisoPropuesto('300');
        $auditoria = $this->auditoriaFinanciera();

        $this->assertNull(app(PanelOperativo::class)->consultar($this->pedro, null, null)['finanzas'], 'Operador: sin situación financiera.');
        $this->actingAs($this->pedro)->get(route('operaciones.conciliacion.show', $this->operacion))->assertForbidden();
        $this->actingAs($this->pedro)->post(route('operaciones.conciliacion.evaluar', $this->operacion), ['token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->auditor)->post(route('operaciones.conciliacion.evaluar', $this->operacion), ['token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->assertSame([0, 1], $this->panel($this->auditor), 'Auditor consulta y también ve la advertencia.');
        $this->assertSame([EstadoCierreFinanciero::PendienteAutorizacion, $auditoria], [$cierre->fresh()->estado, $this->auditoriaFinanciera()]);

        // B-08: la confirmación corresponde solo a la conciliadora designada; sin ella la orden no finaliza.
        foreach ([$this->admin, $this->laura, $this->auditor, $this->otroSupervisor, $this->pedro] as $actor) {
            $this->assertFalse(Gate::forUser($actor)->allows('decidirCierreFinanciero', $this->operacion->fresh()));
        }
        $this->pasarA('finalizada')->assertSessionHasErrors('estado');
        $this->assertSame(EstadoOperacion::EnRevision, $this->operacion->fresh()->estado);
    }

    public function test_15_auditoria_coherente_en_el_ciclo_completo(): void
    {
        $this->solicitudPendiente();
        $this->compromisoActivo('300');
        $this->panel();
        $this->reporte();
        $this->evaluarHttp()->assertSessionHasNoErrors();

        $acciones = DB::table('eventos_auditoria')->whereIn('entidad_tipo', ['conciliacion', 'cierre_financiero'])->orderBy('id')->pluck('accion')->all();
        $this->assertSame(['conciliacion.evaluada', 'cierre_financiero.solicitado', 'conciliacion.evaluada', 'conciliacion.desactualizada'], $acciones);
    }
}
