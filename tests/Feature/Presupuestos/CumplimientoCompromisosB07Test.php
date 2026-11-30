<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\AjustarCompromiso;
use App\Actions\Presupuestos\CerrarCompromiso;
use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoGasto;
use App\Enums\FacultadEconomica;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\CompromisoPresupuestario;
use App\Models\EvidenciaCorreccionEconomica;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\SolicitudCierreCompromiso;
use App\Models\User;
use App\Queries\Presupuestos\ConciliacionEconomica;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

/**
 * B-07 (D-09, D-13, D-16), solo compromisos sin contrato: declaración de cumplimiento, liberación parcial con gastos,
 * corrector y liberación complementaria o total de un cumplido. Laura (gestora) solicita; Sofía (aprobadora) autoriza,
 * salvo cuando ella misma solicita, y entonces autoriza Marta. Evidencia según D-11 (provisional).
 */
class CumplimientoCompromisosB07Test extends TestCase
{
    use ContextoConciliacion, RefreshDatabase;

    private User $marta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        Storage::fake('public');
        $this->marta = User::factory()->rol('supervisor')->create(['name' => 'Marta Rivas']);
        $this->area->supervisores()->attach($this->marta->id);
        $this->procesoOrden->usuarios()->attach($this->marta, ['activo' => true]);
        app(GestionarDesignacionEconomica::class)->designar($this->admin, [
            'user_id' => $this->marta->id, 'facultad' => FacultadEconomica::Aprobador->value, 'area_id' => $this->area->id,
            'proceso_id' => $this->procesoOrden->id, 'excepcional' => false,
            'vigente_desde' => now()->format('Y-m-d H:i:s'), 'motivo' => 'Aprobadora independiente de la prueba B-07.',
        ]);
        $this->flushSession();
    }

    private function archivo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('acta.pdf', '%PDF-1.4 acta '.Str::uuid());
    }

    /** Solicitud de cierre (liberación, cancelación o cumplimiento) con evidencia opcional. */
    private function solicitar(CompromisoPresupuestario $c, string $tipo, bool $evidencia = true, ?User $actor = null, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.compromisos.cerrar', [$this->operacion, $c->id]), array_filter([
                'tipo' => $tipo, 'motivo' => 'Obligación ejecutada y recibida conforme', 'token_envio' => $token ?? (string) Str::uuid(),
                'archivo' => $evidencia ? $this->archivo() : null,
            ]));
    }

    /** Reducción (liberación parcial o complementaria) con evidencia opcional. */
    private function reducir(CompromisoPresupuestario $c, string $importe, bool $evidencia = true, ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.compromisos.ajustar', [$this->operacion, $c->id]), array_filter([
                'tipo' => 'reduccion', 'importe' => $importe, 'motivo' => 'Saldo que no se ejecutará', 'token_envio' => (string) Str::uuid(),
                'archivo' => $evidencia ? $this->archivo() : null,
            ]));
    }

    private function abierta(CompromisoPresupuestario $c): SolicitudCierreCompromiso
    {
        return SolicitudCierreCompromiso::query()->where('abierta_compromiso_presupuestario_id', $c->id)->sole();
    }

    private function autorizar(CompromisoPresupuestario $c, ?User $actor = null, ?string $token = null): TestResponse
    {
        $solicitud = $this->abierta($c);
        $this->flushSession();

        return $this->autorizarCierreCompromiso($c, $solicitud, $actor, $token);
    }

    private function cumplido(string $compromiso = '1000', string $gasto = '700'): array
    {
        $this->autorizado('10000');
        $c = $this->compromisoActivo($compromiso);
        $g = $this->gastoConfirmado($gasto, $c->id);
        $this->solicitar($c, 'cumplimiento')->assertSessionHasNoErrors();
        $this->autorizar($c)->assertSessionHasNoErrors();
        $this->flushSession();

        return [$c->fresh(), $g->fresh()];
    }

    private function borradorGasto(CompromisoPresupuestario $c, string $importe, array $datos = []): TestResponse
    {
        return $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), $datos + [
            'concepto' => 'Ajuste de montaje', 'fecha_incurrido' => Operacion::hoy(), 'importe' => $importe,
            'compromiso_presupuestario_id' => $c->id, 'token_envio' => (string) Str::uuid(),
        ]);
    }

    private function confirmar(Gasto $gasto): TestResponse
    {
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'factura',
            'archivo' => UploadedFile::fake()->createWithContent('factura.pdf', '%PDF-1.4 factura '.Str::uuid()),
        ])->assertSessionHasNoErrors();

        return $this->actingAs($this->sofia)->post(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'version' => $gasto->fresh()->version,
        ]);
    }

    // ------------------------------------------------------------ D-09

    public function test_cumplimiento_libera_lo_no_ejecutado_en_el_mismo_acto(): void
    {
        $this->autorizado('10000');
        $c = $this->compromisoActivo('1000');
        $this->gastoConfirmado('700', $c->id);
        // Libera 300: exige evidencia (D-11 provisional).
        $this->solicitar($c, 'cumplimiento', false)->assertSessionHasErrorsIn('compromiso', 'archivo');
        $this->assertSame(0, SolicitudCierreCompromiso::query()->count());
        $token = (string) Str::uuid();
        $this->solicitar($c, 'cumplimiento', token: $token)->assertSessionHasNoErrors();
        $solicitud = $this->abierta($c);
        $this->assertSame(['cumplimiento', '300.00'], [$solicitud->tipo, (string) Dinero::normalizar($solicitud->importe)]);
        $this->assertSame(EstadoCompromiso::Activo, $c->fresh()->estado);
        $this->assertMontos('1000', '9000');
        $this->actingAs($this->sofia)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee('Declaración de cumplimiento')->assertSee('data-autorizar-cierre-compromiso', false)
            ->assertSee(route('operaciones.presupuesto.evidencias-correccion.download', [$this->operacion, $solicitud->evidencia->id]), false);

        foreach ([$this->admin, $this->laura, $this->auditor, $this->pedro, $this->otroSupervisor] as $actor) {
            $this->autorizar($c, $actor)->assertForbidden();
        }
        $decision = (string) Str::uuid();
        $this->autorizar($c, token: $decision)->assertSessionHasNoErrors();
        $this->autorizarCierreCompromiso($c, $solicitud, token: $decision)->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame([EstadoCompromiso::Cumplido, '1000.00', '700.00', $this->sofia->id],
            [$c->estado, (string) $c->importe_original, (string) $c->importe_vigente, (int) $c->cerrado_por_id]);
        $this->assertMontos('700', '9300');
        $this->assertSame([['reduccion', '300.00', '700.00'], ['cumplimiento', '700.00', '700.00']],
            $c->movimientos()->orderBy('id')->get()->slice(-2)->map(fn ($m) => [$m->tipo->value, (string) Dinero::normalizar($m->importe), (string) Dinero::normalizar($m->importe_resultante)])->values()->all());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'compromiso.cumplido')->count());
        $this->assertStringNotContainsString('recibida conforme', (string) DB::table('eventos_auditoria')->where('accion', 'compromiso.cierre_solicitado')->value('valores'));
        $this->assertSame('0.00', app(ConciliacionEconomica::class)->evaluar($this->operacion->fresh())['importes']['remanente_compromisos']);
        // Reintento de la solicitud con el mismo token: devuelve la misma (ya autorizada), sin duplicar.
        $this->solicitar($c, 'cumplimiento', token: $token)->assertSessionHasErrorsIn('compromiso', 'token_envio');
        $this->assertSame(1, SolicitudCierreCompromiso::query()->count());
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee('data-ejecucion="ejecutado"', false)->assertSee('data-historial-cierres', false)->assertSee('Cumplimiento');
    }

    public function test_cumplimiento_reglas_independencia_y_cambios_posteriores(): void
    {
        $this->autorizado('20000');
        // Sin gastos: nada que acreditar.
        $vacio = $this->compromisoActivo('500');
        $this->solicitar($vacio, 'cumplimiento')->assertSessionHasErrorsIn('compromiso', 'estado');
        // Con un gasto en borrador.
        $conBorrador = $this->compromisoActivo('500');
        $this->gastoConfirmado('200', $conBorrador->id);
        $this->borradorGasto($conBorrador, '50')->assertSessionHasNoErrors();
        $this->solicitar($conBorrador, 'cumplimiento')->assertSessionHasErrorsIn('compromiso', 'estado');
        // Con una anulación de gasto pendiente.
        $conAnulacion = $this->compromisoActivo('500');
        $gasto = $this->gastoConfirmado('200', $conAnulacion->id);
        $this->solicitarAnulacionGasto($gasto)->assertSessionHasNoErrors();
        $this->solicitar($conAnulacion, 'cumplimiento')->assertSessionHasErrorsIn('compromiso', 'estado');
        // Contractual: no habilitado (regla de la Action).
        $contractual = $vacio->replicate();
        $contractual->id = $vacio->id;
        $contractual->contrato_id = 999;
        try {
            app(CerrarCompromiso::class)->exigirCumplible($contractual);
            $this->fail('El cumplimiento contractual no está habilitado.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('contractual', $e->errors()['estado'][0]);
        }

        // Ejecutado igual al vigente: sin liberación ni evidencia obligatoria. Solicita Sofía: no puede autorizar ella.
        $exacto = $this->compromisoActivo('1000');
        $this->gastoConfirmado('1000', $exacto->id);
        $this->solicitar($exacto, 'cumplimiento', false, $this->sofia)->assertSessionHasNoErrors();
        $this->assertSame('0.00', (string) Dinero::normalizar($this->abierta($exacto)->importe));
        $this->autorizar($exacto, $this->sofia)->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->autorizar($exacto, $this->marta)->assertSessionHasNoErrors();
        $this->assertSame([EstadoCompromiso::Cumplido, '1000.00'], [$exacto->fresh()->estado, (string) $exacto->fresh()->importe_vigente]);
        $this->assertSame(0, $exacto->movimientos()->where('tipo', 'reduccion')->count());

        // Un gasto confirmado después de solicitar cambia el importe a liberar: la autorización se rechaza.
        $cambia = $this->compromisoActivo('1000');
        $this->gastoConfirmado('600', $cambia->id);
        $this->solicitar($cambia, 'cumplimiento')->assertSessionHasNoErrors();
        $this->gastoConfirmado('100', $cambia->id);
        $this->autorizar($cambia)->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->assertSame([EstadoCompromiso::Activo, '1000.00'], [$cambia->fresh()->estado, (string) $cambia->fresh()->importe_vigente]);
    }

    // ------------------------------------------------------------ D-13

    public function test_liberacion_parcial_con_gastos_solo_del_saldo_libre_y_con_evidencia(): void
    {
        $this->autorizado('10000');
        $c = $this->compromisoActivo('1000');
        $this->gastoConfirmado('600', $c->id);
        $this->borradorGasto($c, '100')->assertSessionHasNoErrors();
        $this->reducir($c, '300.01')->assertSessionHasErrorsIn('compromiso', 'importe');
        $this->reducir($c, '200', false)->assertSessionHasErrorsIn('compromiso', 'archivo');
        // La entrada directa sigue cerrada.
        try {
            app(AjustarCompromiso::class)->ejecutar($this->laura, $this->operacion, $c->id, TipoMovimientoCompromiso::Reduccion, '200', 'Directa', (string) Str::uuid());
            $this->fail('La reducción directa debía rechazarse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('tipo', $e->errors());
        }
        $this->reducir($c, '300')->assertSessionHasNoErrors();
        $this->autorizar($c)->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame([EstadoCompromiso::Activo, '700.00'], [$c->estado, (string) $c->importe_vigente]);
        $this->assertMontos('700', '9300');
        $this->assertSame(1, EvidenciaCorreccionEconomica::query()->whereNotNull('solicitud_cierre_compromiso_id')->count());
        // El borrador sigue teniendo respaldo y puede confirmarse; ya no queda saldo libre.
        $this->confirmar(Gasto::query()->where('estado', EstadoGasto::Borrador->value)->sole())->assertSessionHasNoErrors();
        $this->reducir($c->fresh(), '0.01')->assertSessionHasErrorsIn('compromiso', 'importe');
    }

    // ------------------------------------------------------------ D-16

    public function test_cumplido_con_gasto_anulado_corrector_y_liberacion_complementaria(): void
    {
        [$c, $gasto] = $this->cumplido();
        $cerrado = $c->cerrado_at->toIso8601String();
        // Un cumplido no respalda gastos nuevos.
        $this->borradorGasto($c, '10')->assertSessionHasErrors('compromiso_presupuestario_id');

        $this->anularGasto($gasto)->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame([EstadoCompromiso::Cumplido, '700.00'], [$c->estado, (string) $c->importe_vigente]);
        $this->assertSame('Pendiente', $this->comprobacion('compromisos')->name);
        $this->assertStringContainsString('cumplido con remanente', $this->detalle('compromisos'));
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee('data-remanente-cumplido', false)->assertSee('data-form-liberacion-cumplido', false);

        // El formulario del corrector ofrece el compromiso cumplido del gasto anulado.
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.index', [$this->operacion, 'corrige' => $gasto->id]))->assertOk()
            ->assertSee('<option value="'.$c->id.'"', false);
        // Corrector: mismo compromiso, sin superar el gasto anulado.
        $this->borradorGasto($c, '700.01', ['corrige_gasto_id' => $gasto->id])->assertSessionHasErrors('importe');
        $this->borradorGasto($c, '500', ['corrige_gasto_id' => $gasto->id])->assertSessionHasNoErrors();
        $corrector = Gasto::query()->where('corrige_gasto_id', $gasto->id)->sole();
        $this->confirmar($corrector)->assertSessionHasNoErrors();
        $this->assertSame(EstadoGasto::Confirmado, $corrector->fresh()->estado);

        // Remanente 200: liberación complementaria con evidencia; el compromiso sigue cumplido.
        $this->reducir($c, '200', false)->assertSessionHasErrorsIn('compromiso', 'archivo');
        $this->reducir($c, '200.01')->assertSessionHasErrorsIn('compromiso', 'importe');
        $this->reducir($c, '200')->assertSessionHasNoErrors();
        $this->autorizar($c)->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame([EstadoCompromiso::Cumplido, '500.00', $cerrado], [$c->estado, (string) $c->importe_vigente, $c->cerrado_at->toIso8601String()]);
        $this->assertSame(TipoMovimientoCompromiso::LiberacionComplementaria, $c->movimientos()->reorder()->orderByDesc('id')->first()->tipo);
        $this->assertMontos('500', '9500');
        $this->assertSame('0.00', app(ConciliacionEconomica::class)->evaluar($this->operacion->fresh())['importes']['remanente_compromisos']);
    }

    public function test_cumplido_sin_ejecucion_se_libera_por_completo_y_conserva_la_declaracion(): void
    {
        [$c, $gasto] = $this->cumplido();
        $antes = [$c->cerrado_at->toIso8601String(), (int) $c->cerrado_por_id, $c->motivo_cierre];
        $this->anularGasto($gasto)->assertSessionHasNoErrors();
        $this->reducir($c, '100')->assertSessionHasErrorsIn('compromiso', 'importe');
        $this->solicitar($c, 'cancelacion')->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->solicitar($c, 'liberacion', false)->assertSessionHasErrorsIn('compromiso', 'archivo');
        $this->solicitar($c, 'liberacion')->assertSessionHasNoErrors();
        $this->autorizar($c)->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame([EstadoCompromiso::Liberado, '0.00', ...$antes],
            [$c->estado, (string) $c->importe_vigente, $c->cerrado_at->toIso8601String(), (int) $c->cerrado_por_id, $c->motivo_cierre]);
        $this->assertMontos('0', '10000');
        $ultimo = $c->movimientos()->reorder()->orderByDesc('id')->first();
        $this->assertSame([TipoMovimientoCompromiso::Liberacion, '700.00'], [$ultimo->tipo, (string) Dinero::normalizar($ultimo->importe)]);
    }

    // ------------------------------------------------------------ evidencia, IDs y base de datos

    public function test_evidencia_privada_ids_ajenos_y_base_de_datos(): void
    {
        [$c] = $this->cumplido();
        $evidencia = EvidenciaCorreccionEconomica::query()->sole();
        $ruta = route('operaciones.presupuesto.evidencias-correccion.download', [$this->operacion, $evidencia->id]);
        foreach ([$this->laura, $this->sofia, $this->auditor] as $actor) {
            $this->actingAs($actor)->get($ruta)->assertOk();
        }
        $this->actingAs($this->pedro)->get($ruta)->assertForbidden();

        // Otra orden: su ruta no resuelve la evidencia ni los compromisos de esta.
        $original = $this->operacion;
        $this->operacion = Operacion::factory()->create(['area_id' => $this->area->id, 'supervisor_id' => $this->laura->id, 'proceso_id' => $this->procesoOrden->id,
            'estado' => 'planificada', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $otra = $this->operacion;
        $this->autorizado('5000');
        $this->operacion = $original;
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.evidencias-correccion.download', [$otra, $evidencia->id]))->assertNotFound();
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.compromisos.cerrar', [$otra, $c->id]), [
            'tipo' => 'liberacion', 'motivo' => 'Intento con un ID ajeno', 'token_envio' => (string) Str::uuid(),
        ])->assertNotFound();

        foreach ([
            fn () => DB::table('compromisos_presupuestarios')->where('id', $c->id)->update(['cerrado_at' => now()->addDay()]),
            fn () => DB::table('compromisos_presupuestarios')->where('id', $c->id)->update(['estado' => 'activo']),
            fn () => DB::table('compromisos_presupuestarios')->where('id', $c->id)->update(['importe_vigente' => '800.00']),
            fn () => DB::table('solicitudes_cierre_compromiso')->delete(),
            fn () => DB::table('evidencias_correccion_economica')->where('id', $evidencia->id)->update(['sha256' => str_repeat('0', 64)]),
        ] as $i => $intento) {
            try {
                DB::transaction($intento);
                $this->fail("La base de datos debía rechazar el intento {$i}.");
            } catch (QueryException) {
            }
        }
        $this->assertSame(EstadoCompromiso::Cumplido, $c->fresh()->estado);
    }

    public function test_reversion_de_la_migracion_se_niega_con_cumplimientos_y_procede_vacia(): void
    {
        $migracion = require database_path('migrations/2028_03_01_000002_habilitar_cumplimiento_compromisos_b07.php');
        $migracion->down();
        $migracion->up();
        $this->cumplido();
        $this->expectException(RuntimeException::class);
        $migracion->down();
    }
}
