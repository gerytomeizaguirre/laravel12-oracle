<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\GestionGastos;
use App\Models\ComprobanteGasto;
use App\Models\Gasto;
use App\Models\MovimientoGasto;
use App\Models\Operacion;
use App\Models\SolicitudAnulacionGasto;
use App\Queries\Presupuestos\GastosReales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * M10.3 / E2.3D (P6): los UUID de idempotencia de gastos se guardan y buscan en minúsculas (patrón de M10.2).
 *
 * En Percona utf8mb4_unicode_ci iguala mayúsculas y en SQLite se comparan bytes: sin normalizar, el mismo UUID en otra
 * grafía era un envío nuevo en SQLite y el mismo envío en Percona (donde la decisión repetida terminaba en conflicto).
 * Normalizado, ambos motores ven el mismo token; un reintento idéntico es idempotente y otro contenido es conflicto.
 */
class TokensIdempotenciaGastosM103Test extends TestCase
{
    use ContextoCompromisos, RefreshDatabase;

    private int $compromisoId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        $this->autorizado('10000');
        $this->compromisoId = $this->compromisoActivo('6000')->id;
        $this->actingAs($this->laura);
    }

    /** Grafías del mismo UUID: minúsculas, mayúsculas y mixta. */
    public static function grafias(): array
    {
        return [
            'minúsculas → mayúsculas' => ['strtolower', 'strtoupper'],
            'mayúsculas → minúsculas' => ['strtoupper', 'strtolower'],
            'mixta → mayúsculas' => ['ucfirst', 'strtoupper'],
        ];
    }

    private function uuid(): string
    {
        // Con letras garantizadas, para que las grafías difieran de verdad.
        return 'abcdef12-'.substr((string) Str::uuid(), 9);
    }

    private function datosGasto(string $token, string $importe = '125.50'): array
    {
        return ['concepto' => 'Material', 'descripcion' => 'Repuesto', 'fecha_incurrido' => Operacion::hoy(), 'importe' => $importe,
            'compromiso_presupuestario_id' => $this->compromisoId, 'token_envio' => $token];
    }

    private function crearGasto(string $token, string $importe = '125.50')
    {
        return $this->post(route('operaciones.presupuesto.gastos.store', $this->operacion), $this->datosGasto($token, $importe));
    }

    private function adjuntarComprobante(Gasto $gasto, string $token, string $tipo = 'factura', string $contenido = '%PDF-1.4 comprobante')
    {
        return $this->post(route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $gasto]), [
            'token_envio' => $token, 'tipo' => $tipo, 'archivo' => UploadedFile::fake()->createWithContent('factura.pdf', $contenido)]);
    }

    private function confirmarGasto(Gasto $gasto, string $token, ?int $version = null)
    {
        return $this->actingAs($this->sofia)->post(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]),
            ['token_envio' => $token, 'version' => $version ?? $gasto->fresh()->version]);
    }

    private function borradorConComprobante(): Gasto
    {
        $this->crearGasto($this->uuid())->assertSessionHasNoErrors();
        $gasto = Gasto::query()->latest('id')->firstOrFail();
        $this->adjuntarComprobante($gasto, $this->uuid(), 'factura', '%PDF-1.4 '.Str::uuid())->assertSessionHasNoErrors();
        $this->flushSession();

        return $gasto->fresh();
    }

    public function test_el_normalizador_solo_cambia_la_grafia(): void
    {
        $this->assertSame('abcdef12-3a4b-4c5d-8e6f-7a8b9c0d1e2f', GestionGastos::token('ABCDEF12-3A4B-4C5D-8E6F-7A8B9C0D1E2F'));
        $this->assertSame('abcdef12-3a4b-4c5d-8e6f-7a8b9c0d1e2f', GestionGastos::token('abcdef12-3a4b-4c5d-8e6f-7a8b9c0d1e2f'));
    }

    #[DataProvider('grafias')]
    public function test_creacion_reintentada_en_otra_grafia_es_idempotente_y_otro_contenido_es_conflicto(callable $primera, callable $segunda): void
    {
        $token = $this->uuid();
        $this->crearGasto($primera($token))->assertSessionHasNoErrors();
        $this->crearGasto($segunda($token))->assertSessionHasNoErrors();
        $gasto = Gasto::query()->sole();
        $this->assertSame(strtolower($token), $gasto->token_envio);

        $this->crearGasto($segunda($token), '126')->assertSessionHasErrors('token_envio');
        $this->assertSame(1, Gasto::query()->count());
        $this->assertSame('125.50', $gasto->fresh()->importe);
    }

    #[DataProvider('grafias')]
    public function test_edicion_reintentada_en_otra_grafia_no_incrementa_la_version(callable $primera, callable $segunda): void
    {
        $this->crearGasto($this->uuid())->assertSessionHasNoErrors();
        $gasto = Gasto::query()->sole();
        $token = $this->uuid();
        $ruta = route('operaciones.presupuesto.gastos.update', [$this->operacion, $gasto]);
        $datos = ['version' => 1] + $this->datosGasto($token, '800');
        $this->put($ruta, ['token_envio' => $primera($token)] + $datos)->assertSessionHasNoErrors();
        $this->put($ruta, ['token_envio' => $segunda($token)] + $datos)->assertSessionHasNoErrors();
        $this->assertSame([2, '800.00', strtolower($token)], [$gasto->fresh()->version, $gasto->fresh()->importe, $gasto->fresh()->token_ultima_edicion]);

        $this->put($ruta, ['token_envio' => $segunda($token), 'importe' => '900'] + $datos)->assertSessionHasErrors('token_envio');
        $this->assertSame([2, '800.00'], [$gasto->fresh()->version, $gasto->fresh()->importe]);
    }

    public function test_token_de_edicion_de_otro_gasto_en_otra_grafia_es_conflicto(): void
    {
        $this->crearGasto($this->uuid())->assertSessionHasNoErrors();
        $this->crearGasto($this->uuid(), '300')->assertSessionHasNoErrors();
        [$a, $b] = Gasto::query()->orderBy('id')->get()->all();
        $token = $this->uuid();
        $this->put(route('operaciones.presupuesto.gastos.update', [$this->operacion, $a]), ['version' => 1] + $this->datosGasto($token, '700'))->assertSessionHasNoErrors();
        $this->put(route('operaciones.presupuesto.gastos.update', [$this->operacion, $b]), ['version' => 1] + $this->datosGasto(strtoupper($token), '700'))
            ->assertSessionHasErrors('token_envio');
        $this->assertSame([1, '300.00'], [$b->fresh()->version, $b->fresh()->importe]);
    }

    #[DataProvider('grafias')]
    public function test_comprobante_reintentado_en_otra_grafia_no_duplica_y_otro_contenido_es_conflicto(callable $primera, callable $segunda): void
    {
        $this->crearGasto($this->uuid())->assertSessionHasNoErrors();
        $gasto = Gasto::query()->sole();
        $token = $this->uuid();
        $this->adjuntarComprobante($gasto, $primera($token))->assertSessionHasNoErrors();
        $this->adjuntarComprobante($gasto, $segunda($token))->assertSessionHasNoErrors();
        $comprobante = ComprobanteGasto::query()->sole();
        $this->assertSame(strtolower($token), $comprobante->token_envio);
        $this->assertCount(1, Storage::disk('privado')->allFiles());

        $this->adjuntarComprobante($gasto, $segunda($token), 'recibo')->assertSessionHasErrors('token_envio');
        $this->adjuntarComprobante($gasto, $segunda($token), 'factura', '%PDF-1.4 otro archivo')->assertSessionHasErrors('token_envio');
        $this->assertSame(1, ComprobanteGasto::query()->count());
        $this->assertCount(1, Storage::disk('privado')->allFiles());
    }

    #[DataProvider('grafias')]
    public function test_confirmacion_y_anulacion_reintentadas_en_otra_grafia_son_idempotentes(callable $primera, callable $segunda): void
    {
        $gasto = $this->borradorConComprobante();
        $version = $gasto->version;
        $confirmacion = $this->uuid();
        $this->confirmarGasto($gasto, $primera($confirmacion), $version)->assertSessionHasNoErrors();
        $this->confirmarGasto($gasto, $segunda($confirmacion), $version)->assertSessionHasNoErrors();
        $this->assertSame('125.50', app(GastosReales::class)->totalOrden($this->operacion->id));

        // D-08: la solicitud y la autorización son idempotentes, cada una con su token y en cualquier grafía.
        $anulacion = $this->uuid();
        $this->solicitarAnulacionGasto($gasto, 'Factura emitida con datos erróneos', token: $primera($anulacion))->assertSessionHasNoErrors();
        $this->solicitarAnulacionGasto($gasto, 'Factura emitida con datos erróneos', token: $segunda($anulacion))->assertSessionHasNoErrors();
        $solicitud = SolicitudAnulacionGasto::query()->sole();
        $this->assertSame(strtolower($anulacion), $solicitud->token_envio);
        $decision = $this->uuid();
        $this->autorizarAnulacionGasto($gasto, $solicitud, token: $primera($decision))->assertSessionHasNoErrors();
        $this->autorizarAnulacionGasto($gasto, $solicitud, token: $segunda($decision))->assertSessionHasNoErrors();

        $this->assertSame('anulado', $gasto->fresh()->estado->value);
        $this->assertSame([strtolower($confirmacion), strtolower($decision)],
            MovimientoGasto::query()->where('gasto_id', $gasto->id)->orderBy('id')->pluck('token_envio')->all());
        $this->assertSame(2, DB::table('eventos_auditoria')->where('entidad_tipo', 'gasto')->where('entidad_id', $gasto->id)->whereIn('accion', ['gasto.confirmado', 'gasto.anulado'])->count());
    }

    public function test_decision_repetida_con_otro_contenido_o_en_otra_decision_es_conflicto(): void
    {
        $gasto = $this->borradorConComprobante();
        $version = $gasto->version;
        $confirmacion = $this->uuid();
        $this->confirmarGasto($gasto, $confirmacion, $version)->assertSessionHasNoErrors();
        // Mismo token en otra grafía, otro contenido (versión distinta): conflicto.
        $this->confirmarGasto($gasto, strtoupper($confirmacion), $version + 1)->assertSessionHasErrors('token_envio');
        // El token de la confirmación no sirve para la anulación ni para confirmar otro gasto.
        $this->solicitarAnulacionGasto($gasto, 'Factura emitida con datos erróneos', token: strtoupper($confirmacion))->assertSessionHasErrors('token_envio');
        $otro = $this->borradorConComprobante();
        $this->confirmarGasto($otro, strtoupper($confirmacion))->assertSessionHasErrors('token_envio');
        $this->assertSame('borrador', $otro->fresh()->estado->value);

        $anulacion = $this->uuid();
        $this->solicitarAnulacionGasto($gasto, 'Factura emitida con datos erróneos', token: $anulacion)->assertSessionHasNoErrors();
        $this->solicitarAnulacionGasto($gasto, 'Otro motivo de anulación', token: strtoupper($anulacion))->assertSessionHasErrors('token_envio');
        $solicitud = SolicitudAnulacionGasto::query()->sole();
        // El token de la confirmación tampoco sirve como token de la autorización.
        $this->autorizarAnulacionGasto($gasto, $solicitud, token: strtoupper($confirmacion))->assertSessionHasErrors('token_envio');
        $this->autorizarAnulacionGasto($gasto, $solicitud)->assertSessionHasNoErrors();
        $this->assertSame('Factura emitida con datos erróneos', $gasto->fresh()->motivo_anulacion);
        $this->assertSame(2, MovimientoGasto::query()->count());
    }

    public function test_un_reintento_de_otro_usuario_con_el_mismo_token_es_conflicto(): void
    {
        $token = $this->uuid();
        $this->crearGasto($token)->assertSessionHasNoErrors();
        $this->actingAs($this->sofia)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), $this->datosGasto(strtoupper($token)))
            ->assertSessionHasErrors('token_envio');
        $this->assertSame(1, Gasto::query()->count());
    }
}
