<?php

namespace Tests\Feature\Presupuestos;

use App\Models\Gasto;
use App\Models\Operacion;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * M10.3 / E2.3D (P6): estados, tipos y campos textuales protegidos de gastos se comparan de forma exacta.
 *
 * En SQLite (BINARY) estas comparaciones ya eran exactas; la migración de M10.3 compara ahora como bytes (CAST … AS
 * BINARY) en MySQL/Percona, donde utf8mb4_unicode_ci igualaba mayúsculas, tildes, formas NFC/NFD y espacios finales
 * (reproducido y verificado en el laboratorio Percona sobre una base desechable). Los controles de NULL se conservan.
 */
class ComparacionExactaGastosM103Test extends TestCase
{
    use ContextoCompromisos, RefreshDatabase;

    private const INMUTABLE = 'gasto confirmado inmutable';

    private const CONCEPTO = 'Reparación de bomba';

    private const DESCRIPCION = 'Sustitución del sello mecánico';

    private const MOTIVO = 'Factura emitida con datos erróneos';

    private int $compromisoId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        $this->autorizado('10000');
        $this->compromisoId = $this->compromisoActivo('6000')->id;
    }

    /** Gasto confirmado por la vía real (borrador → comprobante → confirmación); anulado si se pide. */
    private function gasto(bool $anular = false, ?string $descripcion = self::DESCRIPCION): Gasto
    {
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), [
            'concepto' => self::CONCEPTO, 'descripcion' => $descripcion, 'fecha_incurrido' => Operacion::hoy(), 'importe' => '700',
            'compromiso_presupuestario_id' => $this->compromisoId, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $gasto = Gasto::query()->latest('id')->firstOrFail();
        $this->post(route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $gasto]), ['token_envio' => (string) Str::uuid(),
            'tipo' => 'factura', 'archivo' => UploadedFile::fake()->createWithContent('factura.pdf', '%PDF-1.4 '.Str::uuid())])->assertSessionHasNoErrors();
        $this->post(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]), ['token_envio' => (string) Str::uuid(),
            'version' => $gasto->fresh()->version])->assertSessionHasNoErrors();
        if ($anular) {
            $this->post(route('operaciones.presupuesto.gastos.anular', [$this->operacion, $gasto]), ['token_envio' => (string) Str::uuid(),
                'motivo_anulacion' => self::MOTIVO])->assertSessionHasNoErrors();
        }
        $this->flushSession();

        return $gasto->fresh();
    }

    private function fila(int $id): array
    {
        return (array) DB::table('gastos')->where('id', $id)->first();
    }

    private function assertRechazado(int $id, array $cambio, ?string $mensaje = self::INMUTABLE): void
    {
        $antes = $this->fila($id);
        try {
            DB::table('gastos')->where('id', $id)->update($cambio);
            $this->fail('La base admitió el cambio: '.json_encode($cambio, JSON_UNESCAPED_UNICODE));
        } catch (QueryException $e) {
            if ($mensaje !== null) {
                $this->assertStringContainsString($mensaje, $e->getMessage());
            }
        }
        $this->assertSame($antes, $this->fila($id));
    }

    public static function variantesDeTexto(): array
    {
        return [
            'concepto en mayúsculas' => ['concepto', 'REPARACIÓN DE BOMBA'],
            'concepto en minúsculas' => ['concepto', 'reparación de bomba'],
            'concepto sin tilde' => ['concepto', 'Reparacion de bomba'],
            'concepto NFD' => ['concepto', "Reparacio\u{0301}n de bomba"],
            'concepto con espacio final' => ['concepto', self::CONCEPTO.' '],
            'descripción sin tildes' => ['descripcion', 'Sustitucion del sello mecanico'],
            'descripción con espacio final' => ['descripcion', self::DESCRIPCION.' '],
            'descripción a nulo' => ['descripcion', null],
            'código en minúsculas' => ['codigo', 'token-minusculas'],
            'token en mayúsculas' => ['token_envio', 'token-mayusculas'],
            'huella en mayúsculas' => ['huella_envio', 'huella-mayusculas'],
        ];
    }

    #[DataProvider('variantesDeTexto')]
    public function test_campos_textuales_de_un_confirmado_no_admiten_variantes(string $campo, ?string $variante): void
    {
        $gasto = $this->gasto();
        $actual = $this->fila($gasto->id);
        $variante = match ($variante) {
            'token-minusculas' => strtolower((string) $actual['codigo']),
            'token-mayusculas' => strtoupper((string) $actual['token_envio']),
            'huella-mayusculas' => strtoupper((string) $actual['huella_envio']),
            default => $variante,
        };
        $this->assertNotSame($actual[$campo], $variante, 'La variante debe diferir en bytes del valor guardado.');
        foreach (['confirmado', 'anulado'] as $estado) {
            $extra = $estado === 'anulado' ? ['anulado_por_id' => $this->laura->id, 'anulado_at' => now(), 'motivo_anulacion' => self::MOTIVO] : [];
            $this->assertRechazado($gasto->id, [$campo => $variante, 'estado' => $estado] + $extra);
        }
    }

    public function test_descripcion_nula_no_admite_texto_y_sin_cambios_admite_la_anulacion(): void
    {
        $gasto = $this->gasto(false, null);
        $this->assertNull($this->fila($gasto->id)['descripcion']);
        foreach (['Añadida después', '', ' '] as $texto) {
            $this->assertRechazado($gasto->id, ['descripcion' => $texto]);
        }
        DB::table('gastos')->where('id', $gasto->id)->update(['estado' => 'anulado', 'anulado_por_id' => $this->laura->id, 'anulado_at' => now(),
            'motivo_anulacion' => self::MOTIVO, 'descripcion' => null]);
        $this->assertSame('anulado', $this->fila($gasto->id)['estado']);
    }

    public static function motivosDistintos(): array
    {
        return [
            'mayúsculas' => [strtoupper(self::MOTIVO)], 'sin tilde' => ['Factura emitida con datos erroneos'],
            'NFD' => ["Factura emitida con datos erro\u{0301}neos"], 'espacio final' => [self::MOTIVO.' '], 'nulo' => [null],
        ];
    }

    #[DataProvider('motivosDistintos')]
    public function test_motivo_de_anulacion_no_admite_variantes(?string $variante): void
    {
        $gasto = $this->gasto(true);
        $this->assertSame(self::MOTIVO, $this->fila($gasto->id)['motivo_anulacion']);
        $this->assertRechazado($gasto->id, ['motivo_anulacion' => $variante]);
    }

    public static function estadosNoCanonicos(): array
    {
        return [['ANULADO'], ['Anulado'], ['anulado '], [' anulado'], ['anulàdo'], ['BORRADOR'], ['Confirmado'], ['confirmado '], ['']];
    }

    #[DataProvider('estadosNoCanonicos')]
    public function test_estado_de_un_confirmado_debe_ser_exacto(string $estado): void
    {
        $gasto = $this->gasto();
        // En SQLite puede responder antes el disparador de valores válidos («gasto inconsistente»); en MySQL, el CHECK.
        $this->assertRechazado($gasto->id, ['estado' => $estado, 'anulado_por_id' => $this->laura->id, 'anulado_at' => now(),
            'motivo_anulacion' => self::MOTIVO], null);
        $this->assertSame('confirmado', $this->fila($gasto->id)['estado']);
    }

    #[DataProvider('estadosNoCanonicos')]
    public function test_un_anulado_no_cambia_a_variantes_de_estado(string $estado): void
    {
        $gasto = $this->gasto(true);
        $this->assertRechazado($gasto->id, ['estado' => $estado], null);
        $this->assertSame('anulado', $this->fila($gasto->id)['estado']);
    }

    public function test_alta_con_estado_no_canonico_se_rechaza(): void
    {
        $base = $this->fila($this->gasto()->id);
        unset($base['id']);
        foreach (['BORRADOR', 'Borrador', 'borrador ', 'confirmàdo'] as $i => $estado) {
            try {
                DB::table('gastos')->insert(['estado' => $estado, 'codigo' => null, 'token_envio' => (string) Str::uuid(),
                    'confirmado_por_id' => null, 'confirmado_at' => null] + $base);
                $this->fail("Se admitió el estado «{$estado}»");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(1, DB::table('gastos')->count());
    }

    public static function tiposNoCanonicos(): array
    {
        return [['Confirmacion'], ['CONFIRMACION'], ['confirmacion '], ['confirmación'], ['Anulacion'], ['anulación'], ['']];
    }

    #[DataProvider('tiposNoCanonicos')]
    public function test_movimiento_con_tipo_no_exacto_se_rechaza(string $tipo): void
    {
        $gasto = $this->gasto();
        $antes = DB::table('movimientos_gasto')->count();
        try {
            DB::table('movimientos_gasto')->insert(['gasto_id' => $gasto->id, 'tipo' => $tipo, 'token_envio' => (string) Str::uuid(),
                'huella' => str_repeat('c', 64), 'actor_id' => $this->laura->id, 'created_at' => now()]);
            $this->fail("Se admitió el tipo «{$tipo}»");
        } catch (QueryException) {
            $this->assertSame($antes, DB::table('movimientos_gasto')->count());
        }
    }

    public function test_cambios_validos_se_siguen_admitiendo(): void
    {
        $gasto = $this->gasto();
        // Mismo contenido exacto (incluidos los nulos) con la anulación: admitido.
        DB::table('gastos')->where('id', $gasto->id)->update(['concepto' => self::CONCEPTO, 'descripcion' => self::DESCRIPCION,
            'estado' => 'anulado', 'anulado_por_id' => $this->laura->id, 'anulado_at' => now(), 'motivo_anulacion' => self::MOTIVO]);
        $this->assertSame('anulado', $this->fila($gasto->id)['estado']);
        // Un borrador sigue siendo editable en sus textos (incluido el cambio de mayúsculas).
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), [
            'concepto' => 'Borrador', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '10',
            'compromiso_presupuestario_id' => $this->compromisoId, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $borrador = Gasto::query()->latest('id')->firstOrFail();
        DB::table('gastos')->where('id', $borrador->id)->update(['concepto' => 'BORRADOR', 'descripcion' => 'Añadida']);
        $this->assertSame(['BORRADOR', 'Añadida'], [$this->fila($borrador->id)['concepto'], $this->fila($borrador->id)['descripcion']]);
    }
}
