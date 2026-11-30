<?php

namespace Tests\Feature\Presupuestos;

use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoVersionPresupuesto;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\CompromisoPresupuestario;
use App\Models\Gasto;
use App\Models\MovimientoCompromiso;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Queries\Presupuestos\ControlFinancieroCierre;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** M10.2 (RF-081): compromisos, disponibilidad desde la versión aprobada, ajustes, cierres e idempotencia. */
class CompromisosM102Test extends TestCase
{
    use ContextoCompromisos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
    }

    public function test_ejemplo_obligatorio_estimado_12000_autorizado_10000_y_compromisos_3000_mas_2000(): void
    {
        $this->autorizado('10000');
        $this->versionCon('12000', false);
        $this->compromisoActivo('3000');
        $this->compromisoActivo('2000');

        $resumen = $this->resumenEconomico();
        $this->assertSame('12000.00', $resumen['estimado']);
        $this->assertSame('10000.00', $resumen['autorizado']);
        $this->assertMontos('5000', '5000');
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSeeInOrder(['Comprometido activo', 'XTS 5,000.00', 'Disponible para nuevos compromisos', 'XTS 5,000.00'])
            ->assertSee('Comprometido no significa gastado ni pagado', false)
            ->assertSeeInOrder(['Gasto real confirmado', 'XTS 0.00', 'Pagado', 'XTS 0.00']);
    }

    public function test_compromiso_valido_sin_contrato_queda_propuesto_con_codigo_y_movimiento_de_creacion(): void
    {
        $this->autorizado('10000');
        $this->registrarCompromiso('3000.5', ['referencia' => 'OC-77'])->assertSessionHasNoErrors()
            ->assertRedirect(route('operaciones.presupuesto.show', $this->operacion).'#compromisos');
        $c = $this->ultimoCompromiso();

        $this->assertMatchesRegularExpression('/^COM-\d{4}-\d{5}$/', $c->codigo);
        $this->assertSame(EstadoCompromiso::Propuesto, $c->estado);
        $this->assertSame('3000.50', $c->importe_original);
        $this->assertSame('3000.50', $c->importe_vigente);
        $this->assertNull($c->contrato_id);
        $this->assertSame($this->operacion->id, (int) $c->operacion_id);
        $this->assertSame($this->moneda->id, (int) $c->moneda_id);
        $this->assertSame($this->laura->id, (int) $c->responsable_id);
        $this->assertSame([TipoMovimientoCompromiso::Creacion], $c->movimientos->pluck('tipo')->all());
        $this->assertMontos('0', '10000');
    }

    public function test_propuesto_y_cancelado_no_consumen_disponibilidad(): void
    {
        $this->autorizado('10000');
        $this->compromisoActivo('4000');
        $this->compromisoActivo('2000');
        $c3 = $this->compromisoActivo('1000');
        $this->cerrarCompromiso($c3)->assertSessionHasNoErrors();
        $this->compromisoPropuesto('500');

        $this->assertMontos('6000', '4000');
        $this->assertSame('1000.00', $c3->fresh()->importe_original);
    }

    public function test_sin_version_aprobada_se_propone_pero_no_se_activa_ni_se_inventa_un_limite(): void
    {
        $this->presentado(['8000']);
        $c = $this->compromisoPropuesto('1000');
        $this->activarCompromiso($c)->assertSessionHasErrorsIn('compromiso', 'importe');

        $this->assertSame(EstadoCompromiso::Propuesto, $c->fresh()->estado);
        $this->assertMontos('0', null);
        $this->assertSame(0, $this->presupuesto()->versiones()->where('estado', EstadoVersionPresupuesto::Aprobada->value)->count());
    }

    public function test_orden_sin_presupuesto_no_admite_compromisos(): void
    {
        $this->registrarCompromiso('100')->assertSessionHasErrorsIn('compromiso', 'presupuesto');
        $this->assertSame(0, CompromisoPresupuestario::query()->count());
        $this->assertSame(0, Presupuesto::query()->count());
    }

    public function test_escenario_critico_v2_pendiente_no_amplia_el_limite_y_aprobada_si(): void
    {
        $this->autorizado('10000');
        $this->compromisoActivo('8000');
        $this->versionCon('12000', false);
        $c = $this->compromisoPropuesto('3000');

        $this->activarCompromiso($c)->assertSessionHasErrorsIn('compromiso', 'importe');
        $this->assertStringContainsString('el disponible es XTS 2,000.00', session('errors')->getBag('compromiso')->first('importe'));
        $this->assertSame(EstadoCompromiso::Propuesto, $c->fresh()->estado);
        $this->assertMontos('8000', '2000');

        $this->flushSession();
        $this->decidir($this->sofia, 'aprobada')->assertSessionHasNoErrors();
        $this->activarCompromiso($c)->assertSessionHasNoErrors();
        $this->assertMontos('11000', '1000');
        $this->assertSame($this->vigente()->id, (int) $c->fresh()->version_autorizada_id);
    }

    public function test_compromiso_exactamente_igual_al_disponible_y_luego_un_centimo_mas_se_rechaza(): void
    {
        $this->autorizado('10000');
        $this->compromisoActivo('9999.99');
        $this->compromisoActivo('0.01');
        $this->assertMontos('10000', '0');

        $c = $this->compromisoPropuesto('0.01');
        $this->activarCompromiso($c)->assertSessionHasErrorsIn('compromiso', 'importe');
        $this->assertMontos('10000', '0');
    }

    public function test_dos_compromisos_que_juntos_exceden_el_limite_carrera_a_secuencial(): void
    {
        $this->autorizado('10000');
        $a = $this->compromisoPropuesto('7000');
        $b = $this->compromisoPropuesto('7000');
        $this->activarCompromiso($a)->assertSessionHasNoErrors();
        $this->activarCompromiso($b)->assertSessionHasErrorsIn('compromiso', 'importe');

        $this->assertMontos('7000', '3000');
        $this->assertSame(EstadoCompromiso::Propuesto, $b->fresh()->estado);
        $this->assertSame(1, MovimientoCompromiso::query()->where('tipo', 'activacion')->count());
    }

    public function test_incremento_y_reduccion_conservan_el_original_y_liberan_capacidad(): void
    {
        $this->autorizado('10000');
        $c = $this->compromisoActivo('3000');
        $this->ajustarCompromiso($c, 'incremento', '1000')->assertSessionHasNoErrors();
        $this->assertSame('4000.00', $c->fresh()->importe_vigente);
        $this->assertMontos('4000', '6000');

        $this->ajustarCompromiso($c, 'reduccion', '1500')->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame('2500.00', $c->importe_vigente);
        $this->assertSame('3000.00', $c->importe_original);
        $this->assertMontos('2500', '7500');

        $movimientos = $c->movimientos()->get();
        $this->assertSame(['creacion', 'activacion', 'incremento', 'reduccion'], $movimientos->pluck('tipo')->map->value->all());
        $this->assertSame(['3000.00', '3000.00', '4000.00', '2500.00'], $movimientos->pluck('importe_resultante')->all());
        $this->assertSame('Ajuste del alcance contratado', $movimientos->last()->motivo);
    }

    public function test_incremento_superior_al_disponible_se_rechaza_sin_cambios(): void
    {
        $this->autorizado('10000');
        $c = $this->compromisoActivo('6000');
        $this->compromisoActivo('3000');
        $this->ajustarCompromiso($c, 'incremento', '1000.01')->assertSessionHasErrorsIn('compromiso', 'importe');

        $this->assertSame('6000.00', $c->fresh()->importe_vigente);
        $this->assertSame(0, MovimientoCompromiso::query()->where('tipo', 'incremento')->count());
        $this->assertMontos('9000', '1000');
    }

    public function test_reduccion_excesiva_o_total_se_rechaza_y_se_indica_liberar(): void
    {
        $this->autorizado('10000');
        $c = $this->compromisoActivo('2000');
        $this->ajustarCompromiso($c, 'reduccion', '2000')->assertSessionHasErrorsIn('compromiso', 'importe');
        $this->ajustarCompromiso($c, 'reduccion', '2500')->assertSessionHasErrorsIn('compromiso', 'importe');
        $this->assertSame('2000.00', $c->fresh()->importe_vigente);
        $this->assertSame(0, MovimientoCompromiso::query()->where('tipo', 'reduccion')->count());
    }

    public function test_ajuste_de_un_propuesto_se_rechaza(): void
    {
        $this->autorizado('10000');
        $c = $this->compromisoPropuesto('2000');
        $this->ajustarCompromiso($c, 'incremento', '100')->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->ajustarCompromiso($c, 'reduccion', '100')->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->assertSame('2000.00', $c->fresh()->importe_vigente);
    }

    public function test_liberacion_y_cancelacion_trazables_conservan_identidad_original_y_motivo(): void
    {
        $this->autorizado('10000');
        $liberar = $this->compromisoActivo('4000');
        $cancelar = $this->compromisoActivo('2000');
        $propuesto = $this->compromisoPropuesto('500');

        $this->cerrarCompromiso($liberar, 'liberacion', motivo: 'Servicio concluido y recibido')->assertSessionHasNoErrors();
        $this->cerrarCompromiso($cancelar)->assertSessionHasNoErrors();
        $this->cerrarCompromiso($propuesto, 'liberacion')->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->cerrarCompromiso($propuesto)->assertSessionHasNoErrors();

        $liberar->refresh();
        $this->assertSame(EstadoCompromiso::Liberado, $liberar->estado);
        $this->assertSame('4000.00', $liberar->importe_original);
        $this->assertSame('0.00', $liberar->importe_vigente);
        // D-14: el cierre lo registra quien lo autoriza (Sofía, aprobadora), con el motivo de la solicitud de Laura.
        $this->assertSame($this->sofia->id, (int) $liberar->cerrado_por_id);
        $this->assertNotNull($liberar->cerrado_at);
        $this->assertSame('Servicio concluido y recibido', $liberar->motivo_cierre);
        $this->assertSame('4000.00', $liberar->movimientos->last()->importe);
        $this->assertSame(EstadoCompromiso::Cancelado, $cancelar->fresh()->estado);
        $this->assertMontos('0', '10000');

        // Definitivos: ni reactivar, ni ajustar, ni volver a cerrar.
        $this->activarCompromiso($cancelar)->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->ajustarCompromiso($liberar, 'incremento', '1')->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->cerrarCompromiso($liberar)->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->assertSame(3, CompromisoPresupuestario::query()->count());
    }

    public function test_cancelacion_tras_ajuste_carrera_d_secuencial_deja_estado_coherente(): void
    {
        $this->autorizado('10000');
        $c = $this->compromisoActivo('3000');
        $this->cerrarCompromiso($c)->assertSessionHasNoErrors();
        $this->ajustarCompromiso($c, 'incremento', '500')->assertSessionHasErrorsIn('compromiso', 'estado');

        $c->refresh();
        $this->assertSame(EstadoCompromiso::Cancelado, $c->estado);
        $this->assertSame('0.00', $c->importe_vigente);
        $this->assertSame('0.00', $c->movimientos->last()->importe_resultante);
    }

    public function test_idempotencia_de_creacion_y_token_con_otro_contenido(): void
    {
        $this->autorizado('10000');
        $token = (string) Str::uuid();
        $this->registrarCompromiso('1500', ['token_envio' => $token])->assertSessionHasNoErrors();
        $this->registrarCompromiso('1500', ['token_envio' => $token])->assertSessionHasNoErrors();
        $this->assertSame(1, CompromisoPresupuestario::query()->count());
        $this->assertSame(1, MovimientoCompromiso::query()->count());

        $this->registrarCompromiso('1600', ['token_envio' => $token])->assertSessionHasErrorsIn('compromiso', 'token_envio');
        $this->registrarCompromiso('1500', ['token_envio' => $token], $this->sofia)->assertSessionHasErrorsIn('compromiso', 'token_envio');
        $this->assertSame('1500.00', CompromisoPresupuestario::query()->sole()->importe_original);
    }

    public function test_idempotencia_de_activacion_carrera_c_no_duplica_el_importe(): void
    {
        $this->autorizado('10000');
        $c = $this->compromisoPropuesto('4000');
        $token = (string) Str::uuid();
        $this->activarCompromiso($c, token: $token)->assertSessionHasNoErrors();
        $activadoAt = $c->fresh()->activado_at;
        $this->travel(5)->minutes();
        $this->activarCompromiso($c, token: $token)->assertSessionHasNoErrors();
        $this->activarCompromiso($c)->assertSessionHasErrorsIn('compromiso', 'estado');

        $this->assertSame(1, MovimientoCompromiso::query()->where('tipo', 'activacion')->count());
        $this->assertEquals($activadoAt, $c->fresh()->activado_at);
        $this->assertMontos('4000', '6000');
    }

    public function test_idempotencia_de_ajuste_y_contenido_distinto_con_el_mismo_token(): void
    {
        $this->autorizado('10000');
        $c = $this->compromisoActivo('3000');
        $token = (string) Str::uuid();
        $this->ajustarCompromiso($c, 'incremento', '1000', token: $token)->assertSessionHasNoErrors();
        $this->ajustarCompromiso($c, 'incremento', '1000', token: $token)->assertSessionHasNoErrors();
        $this->assertSame('4000.00', $c->fresh()->importe_vigente);

        $this->ajustarCompromiso($c, 'incremento', '2000', token: $token)->assertSessionHasErrorsIn('compromiso', 'token_envio');
        $this->ajustarCompromiso($c, 'incremento', '1000', token: $token, motivo: 'Otro motivo distinto')->assertSessionHasErrorsIn('compromiso', 'token_envio');
        $this->assertSame('4000.00', $c->fresh()->importe_vigente);
        $this->assertSame(1, MovimientoCompromiso::query()->where('tipo', 'incremento')->count());
    }

    public function test_idempotencia_de_cancelacion_no_cambia_fecha_ni_motivo(): void
    {
        $this->autorizado('10000');
        $c = $this->compromisoActivo('3000');
        $token = (string) Str::uuid();
        $this->cerrarCompromiso($c, token: $token)->assertSessionHasNoErrors();
        $antes = $c->fresh();
        $this->travel(10)->minutes();
        $this->cerrarCompromiso($c, token: $token)->assertSessionHasNoErrors();
        $this->cerrarCompromiso($c, token: $token, motivo: 'Motivo reescrito por reenvío')->assertSessionHasErrorsIn('compromiso', 'token_envio');

        $despues = $c->fresh();
        $this->assertEquals($antes->cerrado_at, $despues->cerrado_at);
        $this->assertSame($antes->motivo_cierre, $despues->motivo_cierre);
        $this->assertSame(1, MovimientoCompromiso::query()->where('tipo', 'cancelacion')->count());
    }

    public function test_token_de_una_orden_no_sirve_para_modificar_otra(): void
    {
        $this->autorizado('10000');
        $propio = $this->compromisoActivo('1000');
        $token = (string) Str::uuid();
        $this->ajustarCompromiso($propio, 'incremento', '100', token: $token)->assertSessionHasNoErrors();

        $original = $this->operacion;
        $this->operacion = Operacion::factory()->create(['area_id' => $this->area->id, 'supervisor_id' => $this->laura->id, 'proceso_id' => $this->procesoOrden->id,
            'estado' => 'planificada', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $this->autorizado('5000');
        $ajeno = $this->compromisoActivo('1000');
        $this->ajustarCompromiso($ajeno, 'incremento', '100', token: $token)->assertSessionHasErrorsIn('compromiso', 'token_envio');
        $this->assertSame('1000.00', $ajeno->fresh()->importe_vigente);

        // Un compromiso de la otra orden no se alcanza desde esta ruta.
        $this->operacion = $original;
        $this->activarCompromiso($ajeno)->assertNotFound();
        $this->cerrarCompromiso($ajeno)->assertNotFound();
        $this->ajustarCompromiso($ajeno, 'reduccion', '1')->assertNotFound();
    }

    public function test_importes_invalidos_y_precision_monetaria(): void
    {
        $this->autorizado('10000');
        foreach (['0', '0.00', '-5', '1e3', '1,000.00', '10.001', 'abc', '', '99999999999999', '12.5.1', ' 1 0'] as $valor) {
            $this->registrarCompromiso($valor)->assertSessionHasErrorsIn('compromiso', 'importe');
        }
        $this->assertSame(0, CompromisoPresupuestario::query()->count());

        // Precisión exacta: tres compromisos de 0.10 + 0.20 + 3333.33 suman sin error de coma flotante.
        foreach (['0.10', '0.20', '3333.33'] as $importe) {
            $this->compromisoActivo($importe);
        }
        $this->assertSame('3333.63', $this->resumenEconomico()['comprometido']);
        $this->assertSame('6666.37', $this->resumenEconomico()['disponible']);
    }

    public function test_campos_calculados_por_el_servidor_se_rechazan(): void
    {
        $this->autorizado('10000');
        foreach (['estado' => 'activo', 'importe_vigente' => '1', 'responsable_id' => $this->sofia->id, 'moneda_id' => 99, 'operacion_id' => 1, 'version_autorizada_id' => 1] as $campo => $valor) {
            $this->registrarCompromiso('100', [$campo => $valor])->assertSessionHasErrorsIn('compromiso', $campo);
        }
        $this->assertSame(0, CompromisoPresupuestario::query()->count());
    }

    public function test_partida_de_version_aprobada_y_rechazo_de_partida_ajena_o_no_aprobada(): void
    {
        $v1 = $this->autorizado('10000');
        $partida = $v1->partidas()->firstOrFail();
        $c = $this->compromisoActivo('1000', ['partida_presupuesto_id' => $partida->id]);
        $this->assertSame($partida->id, (int) $c->partida_presupuesto_id);

        // Partida de un borrador (no aprobado) del mismo presupuesto.
        $this->nuevaVersion()->assertSessionHasNoErrors();
        $borrador = $this->vigente()->partidas()->firstOrFail();
        $this->registrarCompromiso('100', ['partida_presupuesto_id' => $borrador->id])->assertSessionHasErrorsIn('compromiso', 'partida_presupuesto_id');

        // La nueva versión no cambia la asignación histórica del compromiso.
        $this->assertSame($partida->id, (int) $c->fresh()->partida_presupuesto_id);

        // Partida de otra orden.
        $original = $this->operacion;
        $this->operacion = Operacion::factory()->create(['area_id' => $this->area->id, 'supervisor_id' => $this->laura->id, 'proceso_id' => $this->procesoOrden->id,
            'estado' => 'planificada', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $otra = $this->autorizado('5000')->partidas()->firstOrFail();
        $this->operacion = $original;
        $this->registrarCompromiso('100', ['partida_presupuesto_id' => $otra->id])->assertSessionHasErrorsIn('compromiso', 'partida_presupuesto_id');
        $this->assertSame(1, CompromisoPresupuestario::query()->where('operacion_id', $original->id)->count());
    }

    public function test_las_partidas_no_tienen_limite_propio_el_limite_es_el_total(): void
    {
        $this->aprobado(['1000', '9000']);
        $pequena = $this->vigente()->partidas()->where('importe', 1000)->firstOrFail();
        $this->compromisoActivo('5000', ['partida_presupuesto_id' => $pequena->id]);
        $this->assertMontos('5000', '5000');
    }

    public function test_reduccion_de_presupuesto_bajo_los_compromisos_bloquea_la_aprobacion_no_la_presentacion(): void
    {
        $v1 = $this->autorizado('10000');
        $this->compromisoActivo('8000');
        $v2 = $this->versionCon('6000', false);
        $this->assertSame(EstadoVersionPresupuesto::Presentada, $v2->estado);

        $this->decidir($this->sofia, 'aprobada')->assertSessionHasErrors('decision');
        $this->assertStringContainsString('menor que los compromisos activos', session('errors')->first('decision'));
        $v2->refresh();
        $this->assertSame(EstadoVersionPresupuesto::Presentada, $v2->estado);
        $this->assertSame('pendiente', $v2->solicitud->estado->value);
        $this->assertSame($v1->id, $this->presupuesto()->versionAutorizada->id);
        $this->assertMontos('8000', '2000');
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'presupuesto.version_autorizada_cambiada')->where('created_at', '>', $v2->presentada_at)->count());

        // Devolverla sí es posible; y una versión igual a lo comprometido se aprueba (disponible 0).
        $this->flushSession();
        $this->decidir($this->sofia, 'devuelta', 'Ajustar al monto comprometido')->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->put(route('operaciones.presupuesto.partidas.update', [$this->operacion, $v2->id, $v2->partidas()->firstOrFail()->id]), [
            'categoria_presupuestaria_id' => $this->materiales->id, 'concepto' => 'Partida 1', 'cantidad' => '1', 'precio_unitario' => '8000',
        ]);
        $this->assertSame(EstadoVersionPresupuesto::Devuelta, $v2->fresh()->estado);
        $this->versionCon('8000')->assertSessionHasNoErrors();
        $this->assertMontos('8000', '0');
    }

    public function test_reduccion_tras_incremento_carrera_b_secuencial_no_deja_saldo_negativo(): void
    {
        $this->autorizado('10000');
        $c = $this->compromisoActivo('5000');
        $this->versionCon('6000', false);
        $this->ajustarCompromiso($c, 'incremento', '2000')->assertSessionHasNoErrors();
        $this->flushSession();
        $this->decidir($this->sofia, 'aprobada')->assertSessionHasErrors('decision');
        $this->assertMontos('7000', '3000');
    }

    public function test_reduccion_permitida_cuando_cubre_los_compromisos(): void
    {
        $this->autorizado('10000');
        $this->compromisoActivo('4000');
        $this->versionCon('6000')->assertSessionHasNoErrors();
        $this->assertMontos('4000', '2000');
        $this->assertSame('6000.00', $this->resumenEconomico()['autorizado']);
    }

    public function test_historial_y_auditoria_con_eventos_distintos_sin_motivos(): void
    {
        $this->autorizado('10000');
        $c = $this->compromisoActivo('3000');
        $this->ajustarCompromiso($c, 'incremento', '500', motivo: 'Motivo confidencial del ajuste')->assertSessionHasNoErrors();
        $this->ajustarCompromiso($c, 'reduccion', '200')->assertSessionHasNoErrors();
        $this->cerrarCompromiso($c, 'liberacion', motivo: 'Cierre con motivo confidencial')->assertSessionHasNoErrors();

        $eventos = DB::table('eventos_auditoria')->where('entidad_tipo', 'compromiso')->where('entidad_id', $c->id)->orderBy('id')->get();
        $this->assertSame(['compromiso.creado', 'compromiso.activado', 'compromiso.incrementado', 'compromiso.cierre_solicitado', 'compromiso.reducido',
            'compromiso.cierre_autorizado', 'compromiso.cierre_solicitado', 'compromiso.liberado', 'compromiso.cierre_autorizado'], $eventos->pluck('accion')->all());
        // D-14: la reducción, la liberación y sus autorizaciones son de Sofía; lo demás, de Laura.
        $this->assertTrue($eventos->every(fn ($e) => (int) $e->actor_id === (in_array($e->accion, ['compromiso.reducido', 'compromiso.liberado', 'compromiso.cierre_autorizado'], true)
            ? $this->sofia->id : $this->laura->id)));
        $todo = $eventos->pluck('valores')->implode(' ').$eventos->pluck('campos')->implode(' ');
        $this->assertStringNotContainsString('confidencial', $todo);
        $this->assertStringNotContainsString('Adquisición', $todo);
        $incremento = json_decode($eventos[2]->valores, true);
        $this->assertSame(['500.00', '3000.00', '3500.00'], [$incremento['importe'], $incremento['importe_anterior'], $incremento['importe_vigente']]);
        $liberado = json_decode($eventos[7]->valores, true);
        $this->assertSame(['antes' => 'activo', 'despues' => 'liberado'], $liberado['estado']);
        $this->assertSame('3300.00', $liberado['importe_liberado']);

        $this->actingAs($this->auditor)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee($c->codigo)->assertSeeInOrder(['Registro (propuesto)', 'Activación', 'Incremento', 'Reducción', 'Liberación'])
            ->assertSee('Motivo confidencial del ajuste');
    }

    public function test_cancelar_orden_con_compromisos_activos_se_bloquea_sin_cambios(): void
    {
        $this->autorizado('10000');
        $activo = $this->compromisoActivo('3000');
        $propuesto = $this->compromisoPropuesto('1000');

        $this->cancelarOrden()->assertSessionHasErrors('estado');
        $this->assertStringContainsString($activo->codigo, session('errors')->first('estado'));
        $this->assertSame('planificada', $this->operacion->fresh()->estado->value);
        $this->assertSame(EstadoCompromiso::Activo, $activo->fresh()->estado);
        $this->assertSame(EstadoCompromiso::Propuesto, $propuesto->fresh()->estado);
        $this->assertMontos('3000', '7000');

        // Resuelta expresamente la obligación, la orden se cancela y el propuesto se cancela con ella (motivo fijo).
        $this->flushSession();
        $this->cerrarCompromiso($activo)->assertSessionHasNoErrors();
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->assertSame('cancelada', $this->operacion->fresh()->estado->value);
        $propuesto->refresh();
        $this->assertSame(EstadoCompromiso::Cancelado, $propuesto->estado);
        $this->assertStringContainsString('Cancelado junto con la operación', $propuesto->motivo_cierre);
    }

    public function test_cancelar_orden_sin_compromisos_conserva_el_flujo_actual(): void
    {
        $this->autorizado('10000');
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->assertSame('cancelada', $this->operacion->fresh()->estado->value);
    }

    public function test_orden_cancelada_no_admite_activar_una_obligacion_carrera_e_secuencial(): void
    {
        $this->autorizado('10000');
        $c = $this->compromisoPropuesto('1000');
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->activarCompromiso($c)->assertForbidden();
        $this->registrarCompromiso('500')->assertForbidden();
        $this->assertSame(EstadoCompromiso::Cancelado, $c->fresh()->estado);
        $this->assertSame(0, CompromisoPresupuestario::query()->where('estado', 'activo')->count());
    }

    public function test_vinculo_con_mantenimiento_correctivo_m6_usa_el_presupuesto_de_su_orden(): void
    {
        $this->actingAs($this->laura)->post(route('correctivos.store'), [
            'titulo' => 'UPS sin respaldo', 'falla_reportada' => 'La UPS no conmuta a baterías durante los cortes.',
            'fecha_reporte' => now(Operacion::ZONA)->subHours(2)->format('Y-m-d\TH:i'), 'proceso_id' => $this->procesoOrden->id, 'subarea_id' => '', 'activo_id' => '',
            'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta',
            'fecha_inicio' => now(Operacion::ZONA)->toDateString(), 'fecha_limite' => now(Operacion::ZONA)->addDay()->toDateString(), 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $this->operacion = Operacion::query()->whereHas('ordenCorrectiva')->latest('id')->firstOrFail();
        $this->flushSession();

        $this->autorizado('2000');
        $c = $this->compromisoActivo('1500');
        $this->assertSame($this->operacion->id, (int) $c->operacion_id);
        $this->assertSame($this->presupuesto()->id, (int) $c->presupuesto_id);
        $this->assertMontos('1500', '500');
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()->assertSee('Mantenimiento correctivo')->assertSee($c->codigo);
    }

    public function test_compromisos_no_crean_gastos_ni_pagos_ni_desbloquean_el_cierre_financiero(): void
    {
        $this->autorizado('10000');
        $this->compromisoActivo('3000');
        $tablas = collect(DB::select("SELECT name FROM sqlite_master WHERE type = 'table'"))->pluck('name');
        $this->assertSame(0, Gasto::query()->count());
        // M10.4: la tabla de pagos existe, pero un compromiso nunca genera pagos.
        $this->assertContains('pagos', $tablas->all());
        $this->assertSame(0, DB::table('pagos')->count());
        $this->assertInstanceOf(ControlFinancieroCierre::class, app(ControlFinancieroOrden::class));
        $this->assertSame(EstadoRequisito::Pendiente, app(ControlFinancieroOrden::class)->requisito($this->operacion->fresh())->estado);
    }
}
