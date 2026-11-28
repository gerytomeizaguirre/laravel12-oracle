<?php

namespace Tests\Feature\Presupuestos;

use App\Models\ComprobantePago;
use App\Models\Gasto;
use App\Models\MovimientoPago;
use App\Models\Operacion;
use App\Models\Pago;
use App\Queries\Presupuestos\PagosRealizados;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * M10.4 / E2.3D (P6): estado, método, tipo de movimiento y token de pagos se comparan de forma exacta, y los UUID de
 * idempotencia se guardan y buscan en minúsculas (patrón de M10.2/M10.3).
 *
 * En SQLite (BINARY) las comparaciones de la base ya eran exactas; la migración de M10.4 compara ahora como bytes
 * (CAST … AS BINARY) en MySQL/Percona, donde utf8mb4_unicode_ci admitía «BORRADOR», «Registrado», «cheque » o un token
 * cambiado a mayúsculas (reproducido en una base desechable del laboratorio). Sin normalizar, el mismo UUID en otra
 * grafía era un envío nuevo en SQLite y el mismo envío en Percona.
 */
class ComparacionExactaPagosM104Test extends TestCase
{
    use ContextoPagos, RefreshDatabase;

    private Gasto $gasto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        $this->autorizado('10000');
        $this->gasto = $this->gastoConfirmado('1000', $this->compromisoActivo('2000')->id);
    }

    private function uuid(): string
    {
        return 'abcdef12-'.substr((string) Str::uuid(), 9);
    }

    private function fila(int $id): array
    {
        return (array) DB::table('pagos')->where('id', $id)->first();
    }

    private function assertRechazado(int $id, array $cambio): void
    {
        $antes = $this->fila($id);
        try {
            DB::table('pagos')->where('id', $id)->update($cambio);
            $this->fail('La base admitió el cambio: '.json_encode($cambio, JSON_UNESCAPED_UNICODE));
        } catch (QueryException) {
            $this->assertSame($antes, $this->fila($id));
        }
    }

    // --- Base de datos: estados, métodos, tipos y token exactos ---

    public static function estadosNoCanonicos(): array
    {
        return [['BORRADOR'], ['Borrador'], ['borrador '], ['borradór'], ['REGISTRADO'], ['Registrado'], ['registrado '], ['CANCELADO'], ['']];
    }

    #[DataProvider('estadosNoCanonicos')]
    public function test_alta_y_transicion_con_estado_no_canonico_se_rechazan(string $estado): void
    {
        $pago = $this->borradorPago($this->gasto, '100');
        $base = $this->fila($pago->id);
        unset($base['id']);
        try {
            DB::table('pagos')->insert(['estado' => $estado, 'codigo' => null, 'token_envio' => (string) Str::uuid()] + $base);
            $this->fail("Se admitió el alta con estado «{$estado}»");
        } catch (QueryException) {
            $this->assertSame(1, Pago::query()->count());
        }
        $this->assertRechazado($pago->id, ['estado' => $estado, 'registrado_por_id' => $this->laura->id, 'registrado_at' => now()]);
        $this->assertSame('0.00', app(PagosRealizados::class)->pagadoGasto($this->gasto->id));
    }

    public static function metodosNoCanonicos(): array
    {
        return [['EFECTIVO'], ['Transferencia'], ['cheque '], ['otró'], ['CHEQUE']];
    }

    #[DataProvider('metodosNoCanonicos')]
    public function test_metodo_no_canonico_se_rechaza(string $metodo): void
    {
        $pago = $this->borradorPago($this->gasto, '100');
        $this->assertRechazado($pago->id, ['metodo' => $metodo]);
    }

    public function test_el_token_de_un_borrador_no_cambia_ni_de_mayusculas(): void
    {
        $pago = $this->borradorPago($this->gasto, '100', ['token_envio' => $this->uuid()]);
        $token = $this->fila($pago->id)['token_envio'];
        foreach ([strtoupper($token), ucfirst($token), $this->uuid()] as $variante) {
            $this->assertRechazado($pago->id, ['token_envio' => $variante]);
        }
        // Control: el borrador sigue siendo editable en lo demás.
        DB::table('pagos')->where('id', $pago->id)->update(['metodo' => 'cheque', 'version' => 2]);
        $this->assertSame('cheque', $this->fila($pago->id)['metodo']);
    }

    public static function tiposNoCanonicos(): array
    {
        return [['Registro'], ['REGISTRO'], ['registro '], ['cancelacion '], ['cancelación'], ['']];
    }

    #[DataProvider('tiposNoCanonicos')]
    public function test_movimiento_con_tipo_no_canonico_se_rechaza(string $tipo): void
    {
        $pago = $this->borradorPago($this->gasto, '100');
        try {
            DB::table('movimientos_pago')->insert(['pago_id' => $pago->id, 'tipo' => $tipo, 'token_envio' => (string) Str::uuid(),
                'huella' => str_repeat('c', 64), 'actor_id' => $this->laura->id, 'created_at' => now()]);
            $this->fail("Se admitió el tipo «{$tipo}»");
        } catch (QueryException) {
            $this->assertSame(0, MovimientoPago::query()->count());
        }
    }

    // --- Aplicación: UUID de idempotencia normalizados ---

    public static function grafias(): array
    {
        return [
            'minúsculas → mayúsculas' => ['strtolower', 'strtoupper'],
            'mayúsculas → minúsculas' => ['strtoupper', 'strtolower'],
            'mixta → mayúsculas' => ['ucfirst', 'strtoupper'],
        ];
    }

    #[DataProvider('grafias')]
    public function test_alta_reintentada_en_otra_grafia_es_idempotente_y_otro_contenido_es_conflicto(callable $primera, callable $segunda): void
    {
        $token = $this->uuid();
        $datos = ['referencia' => 'TRF-5555'];
        $this->enviarPago($this->gasto, '200', ['token_envio' => $primera($token)] + $datos)->assertSessionHasNoErrors();
        $this->enviarPago($this->gasto, '200', ['token_envio' => $segunda($token)] + $datos)->assertSessionHasNoErrors();
        $this->assertSame(strtolower($token), Pago::query()->sole()->token_envio);

        $this->enviarPago($this->gasto, '250', ['token_envio' => $segunda($token)] + $datos)->assertSessionHasErrors('token_envio');
        $this->enviarPago($this->gasto, '200', ['token_envio' => $segunda($token)] + $datos, $this->admin)->assertSessionHasErrors('token_envio');
        $this->assertSame([1, '200.00'], [Pago::query()->count(), Pago::query()->sole()->importe]);
    }

    #[DataProvider('grafias')]
    public function test_edicion_reintentada_en_otra_grafia_no_incrementa_la_version(callable $primera, callable $segunda): void
    {
        $pago = $this->borradorPago($this->gasto, '300');
        $otro = $this->borradorPago($this->gasto, '50');
        $token = $this->uuid();
        $datos = ['gasto_id' => $this->gasto->id, 'importe' => '350', 'fecha_pago' => Operacion::hoy(), 'metodo' => 'cheque', 'referencia' => 'CHQ-7788', 'version' => 1];
        $ruta = route('operaciones.presupuesto.pagos.update', [$this->operacion, $pago]);
        $this->actingAs($this->laura)->put($ruta, ['token_envio' => $primera($token)] + $datos)->assertSessionHasNoErrors();
        $this->put($ruta, ['token_envio' => $segunda($token)] + $datos)->assertSessionHasNoErrors();
        $this->assertSame([2, '350.00', strtolower($token)], [$pago->fresh()->version, $pago->fresh()->importe, $pago->fresh()->token_ultima_edicion]);

        $this->put($ruta, ['token_envio' => $segunda($token), 'importe' => '360'] + $datos)->assertSessionHasErrors('token_envio');
        $this->put(route('operaciones.presupuesto.pagos.update', [$this->operacion, $otro]), ['token_envio' => $segunda($token)] + $datos)
            ->assertSessionHasErrors('token_envio');
        $this->assertSame([2, '350.00', 1, '50.00'], [$pago->fresh()->version, $pago->fresh()->importe, $otro->fresh()->version, $otro->fresh()->importe]);
    }

    #[DataProvider('grafias')]
    public function test_evidencia_reintentada_en_otra_grafia_no_duplica_y_otro_contenido_es_conflicto(callable $primera, callable $segunda): void
    {
        $pago = $this->borradorPago($this->gasto, '100');
        $token = $this->uuid();
        $archivo = fn (string $contenido = '%PDF-1.4 constancia unica') => UploadedFile::fake()->createWithContent('constancia.pdf', $contenido);
        $this->evidencia($pago, $archivo(), null, $primera($token))->assertSessionHasNoErrors();
        $this->evidencia($pago, $archivo(), null, $segunda($token))->assertSessionHasNoErrors();
        $this->assertSame(strtolower($token), ComprobantePago::query()->sole()->token_envio);
        $this->assertCount(1, Storage::disk('privado')->allFiles('pagos'));

        $this->evidencia($pago, $archivo('%PDF-1.4 otra constancia'), null, $segunda($token))->assertSessionHasErrors('token_envio');
        $this->evidencia($pago, $archivo(), $this->admin, $segunda($token))->assertSessionHasErrors('token_envio');
        $this->assertSame(1, ComprobantePago::query()->count());
        $this->assertCount(1, Storage::disk('privado')->allFiles('pagos'));
    }

    #[DataProvider('grafias')]
    public function test_registro_y_cancelacion_reintentados_en_otra_grafia_son_idempotentes(callable $primera, callable $segunda): void
    {
        $pago = $this->borradorPago($this->gasto, '200');
        $this->evidencia($pago)->assertSessionHasNoErrors();
        $registro = $this->uuid();
        $this->registrarPago($pago, null, $primera($registro))->assertSessionHasNoErrors();
        $this->registrarPago($pago, null, $segunda($registro))->assertSessionHasNoErrors();

        $otro = $this->borradorPago($this->gasto, '100');
        $cancelacion = $this->uuid();
        $this->cancelarPago($otro, null, $primera($cancelacion))->assertSessionHasNoErrors();
        $this->cancelarPago($otro, null, $segunda($cancelacion))->assertSessionHasNoErrors();

        $this->assertSame('200.00', app(PagosRealizados::class)->pagadoGasto($this->gasto->id));
        $this->assertSame(['registrado', 'cancelado'], [$pago->fresh()->estado->value, $otro->fresh()->estado->value]);
        $this->assertSame([strtolower($registro), strtolower($cancelacion)], MovimientoPago::query()->orderBy('id')->pluck('token_envio')->all());
        $this->assertSame(2, DB::table('eventos_auditoria')->whereIn('accion', ['pago.registrado', 'pago.cancelado'])->count());
    }

    public function test_decision_repetida_en_otra_grafia_con_otro_actor_pago_o_decision_es_conflicto(): void
    {
        $pago = $this->borradorPago($this->gasto, '200');
        $this->evidencia($pago)->assertSessionHasNoErrors();
        $registro = $this->uuid();
        $this->registrarPago($pago, null, $registro)->assertSessionHasNoErrors();
        $this->flushSession();
        $this->registrarPago($pago, $this->admin, strtoupper($registro))->assertSessionHasErrors('token_envio');
        $this->flushSession();

        $otro = $this->borradorPago($this->gasto, '100');
        $this->cancelarPago($otro, null, strtoupper($registro))->assertSessionHasErrors('token_envio');
        $this->flushSession();
        $this->evidencia($otro)->assertSessionHasNoErrors();
        $this->registrarPago($otro, null, strtoupper($registro))->assertSessionHasErrors('token_envio');

        $this->assertSame('borrador', $otro->fresh()->estado->value);
        $this->assertSame(1, MovimientoPago::query()->count());
        $this->assertSame('200.00', app(PagosRealizados::class)->pagadoGasto($this->gasto->id));
    }
}
