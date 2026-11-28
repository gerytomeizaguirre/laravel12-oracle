<?php

namespace Tests\Feature\Presupuestos;

use App\Models\CierreFinanciero;
use App\Models\ConciliacionFinanciera;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * M10.5 / E2.3D (P6): resultado, estado, huella, token y código de conciliaciones y solicitudes de cierre se comparan
 * de forma exacta, y los UUID de idempotencia se guardan y buscan en minúsculas (patrón de M10.2–M10.4).
 *
 * En SQLite (BINARY) las comparaciones de la base ya eran exactas; la migración de M10.5 compara ahora como bytes
 * (CAST … AS BINARY) en MySQL/Percona, donde utf8mb4_unicode_ci admitía «CONCILIADO», «PENDIENTE_AUTORIZACION»,
 * «RETIRADO» o una huella, token o código cambiados de grafía (reproducido en una base desechable del laboratorio).
 * Sin normalizar, el mismo UUID en otra grafía era un envío nuevo en SQLite y el mismo envío en Percona.
 */
class ComparacionExactaCierreM105Test extends TestCase
{
    use ContextoConciliacion, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        Storage::fake('public');
        $this->ordenConciliable();
    }

    private function uuid(): string
    {
        return 'abcdef12-'.substr((string) Str::uuid(), 9);
    }

    private function solicitud(): CierreFinanciero
    {
        $this->solicitarHttp(token: $this->uuid())->assertSessionHasNoErrors();
        $this->flushSession();

        return CierreFinanciero::query()->latest('id')->firstOrFail();
    }

    private function fila(int $id): array
    {
        return (array) DB::table('cierres_financieros')->where('id', $id)->first();
    }

    private function assertRechazado(int $id, array $cambio): void
    {
        $antes = $this->fila($id);
        try {
            DB::table('cierres_financieros')->where('id', $id)->update($cambio);
            $this->fail('La base admitió el cambio: '.json_encode($cambio, JSON_UNESCAPED_UNICODE));
        } catch (QueryException) {
            $this->assertSame($antes, $this->fila($id));
        }
    }

    /** Fotografía conciliada de la orden, como fila base para altas directas. */
    private function foto(array $cambios = []): array
    {
        $this->evaluarHttp(token: $this->uuid())->assertSessionHasNoErrors();
        $this->flushSession();
        $foto = (array) DB::table('conciliaciones_financieras')->where('id', ConciliacionFinanciera::query()->max('id'))->first();
        unset($foto['id']);

        return $cambios + ['token_envio' => (string) Str::uuid()] + $foto;
    }

    // --- Base de datos ---

    public static function resultadosNoCanonicos(): array
    {
        return [['CONCILIADO'], ['Conciliado'], ['conciliado '], ['conciliadó'], ['NO_APLICA'], ['Bloqueado'], ['']];
    }

    #[DataProvider('resultadosNoCanonicos')]
    public function test_conciliacion_con_resultado_no_canonico_se_rechaza(string $resultado): void
    {
        $fila = $this->foto(['resultado' => $resultado]);
        $antes = ConciliacionFinanciera::query()->count();
        try {
            DB::table('conciliaciones_financieras')->insert($fila);
            $this->fail("Se admitió el resultado «{$resultado}»");
        } catch (QueryException) {
            $this->assertSame($antes, ConciliacionFinanciera::query()->count());
        }
    }

    public static function estadosNoCanonicos(): array
    {
        return [['PENDIENTE_AUTORIZACION'], ['Pendiente_autorizacion'], ['pendiente_autorizacion '], ['RETIRADO'], ['Desactualizado'], ['retirado '], ['']];
    }

    #[DataProvider('estadosNoCanonicos')]
    public function test_alta_de_solicitud_con_estado_no_canonico_se_rechaza(string $estado): void
    {
        $fotoId = DB::table('conciliaciones_financieras')->insertGetId($this->foto());
        try {
            DB::table('cierres_financieros')->insert(['operacion_id' => $this->operacion->id, 'conciliacion_financiera_id' => $fotoId,
                'abierta_operacion_id' => $this->operacion->id, 'estado' => $estado, 'huella' => str_repeat('a', 64), 'token_envio' => (string) Str::uuid(),
                'solicitado_por_id' => $this->laura->id, 'solicitado_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $this->fail("Se admitió el alta con estado «{$estado}»");
        } catch (QueryException) {
            $this->assertSame(0, CierreFinanciero::query()->count());
        }
    }

    #[DataProvider('estadosNoCanonicos')]
    public function test_transicion_de_una_pendiente_a_un_estado_no_canonico_se_rechaza(string $estado): void
    {
        $cierre = $this->solicitud();
        $abierta = $estado === 'Pendiente_autorizacion' || $estado === 'PENDIENTE_AUTORIZACION' || $estado === 'pendiente_autorizacion ';
        $this->assertRechazado($cierre->id, ['estado' => $estado] + ($abierta ? [] : ['abierta_operacion_id' => null, 'desactualizado_at' => now()]));
        $this->assertSame('pendiente_autorizacion', $this->fila($cierre->id)['estado']);
    }

    public function test_huella_token_y_codigo_de_una_pendiente_no_cambian_de_grafia(): void
    {
        $cierre = $this->solicitud();
        $f = $this->fila($cierre->id);
        foreach ([['huella' => strtoupper($f['huella'])], ['token_envio' => strtoupper($f['token_envio'])], ['codigo' => strtolower($f['codigo'])],
            ['codigo' => $f['codigo'].' '], ['codigo' => null]] as $cambio) {
            $this->assertNotSame($f[array_key_first($cambio)], reset($cambio));
            $this->assertRechazado($cierre->id, $cambio);
        }
        // Control: la transición válida sigue admitida.
        DB::table('cierres_financieros')->where('id', $cierre->id)->update(['estado' => 'desactualizado', 'abierta_operacion_id' => null, 'desactualizado_at' => now()]);
        $this->assertSame('desactualizado', $this->fila($cierre->id)['estado']);
    }

    // --- Aplicación: UUID de idempotencia ---

    public static function grafias(): array
    {
        return [
            'minúsculas → mayúsculas' => ['strtolower', 'strtoupper'],
            'mayúsculas → minúsculas' => ['strtoupper', 'strtolower'],
            'mixta → mayúsculas' => ['ucfirst', 'strtoupper'],
        ];
    }

    #[DataProvider('grafias')]
    public function test_evaluar_solicitar_y_retirar_reintentados_en_otra_grafia_son_idempotentes(callable $primera, callable $segunda): void
    {
        $t = $this->uuid();
        $this->evaluarHttp(token: $primera($t))->assertSessionHasNoErrors();
        $this->evaluarHttp(token: $segunda($t))->assertSessionHasNoErrors();
        $this->assertSame([strtolower($t)], ConciliacionFinanciera::query()->pluck('token_envio')->all());
        $this->evaluarHttp($this->admin, $segunda($t))->assertSessionHasErrors('token_envio');
        $this->assertSame(1, ConciliacionFinanciera::query()->count());

        $huella = $this->conciliacion()['huella'];
        $s = $this->uuid();
        $this->solicitarHttp(huella: $huella, token: $primera($s))->assertSessionHasNoErrors();
        $this->solicitarHttp(huella: $huella, token: $segunda($s))->assertSessionHasNoErrors();
        $cierre = CierreFinanciero::query()->sole();
        $this->assertSame(strtolower($s), $cierre->token_envio);
        $this->solicitarHttp($this->admin, $huella, $segunda($s))->assertSessionHasErrors('token_envio');
        $this->solicitarHttp(huella: str_repeat('f', 64), token: $segunda($s))->assertSessionHasErrors('token_envio');

        $r = $this->uuid();
        $this->retirarHttp($cierre, token: $primera($r))->assertSessionHasNoErrors();
        $this->retirarHttp($cierre, token: $segunda($r))->assertSessionHasNoErrors();
        $this->assertSame(['retirado', strtolower($r)], [$cierre->fresh()->estado->value, $cierre->fresh()->token_retiro]);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'cierre_financiero.retirado')->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'cierre_financiero.solicitado')->count());
    }

    public function test_retiro_repetido_en_otra_grafia_por_otro_actor_o_en_otra_solicitud_es_conflicto(): void
    {
        $cierre = $this->solicitud();
        $r = $this->uuid();
        $this->retirarHttp($cierre, token: $r)->assertSessionHasNoErrors();
        $this->flushSession();
        $this->retirarHttp($cierre, $this->admin, strtoupper($r))->assertSessionHasErrors('token_envio');
        $this->flushSession();

        $otra = $this->solicitud();
        $this->retirarHttp($otra, token: strtoupper($r))->assertSessionHasErrors('token_envio');
        $this->assertSame('pendiente_autorizacion', $otra->fresh()->estado->value);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'cierre_financiero.retirado')->count());
    }
}
