<?php

namespace Tests\Feature\Presupuestos;

use App\Models\VersionPresupuesto;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * M10.1 / E2.3D (P6): la inmutabilidad de una versión presentada o decidida compara contenido exacto.
 *
 * En SQLite (BINARY) estas comparaciones ya eran exactas; la migración de M10.1 compara ahora como bytes (CAST … AS
 * BINARY) en MySQL/Percona, donde utf8mb4_unicode_ci igualaba mayúsculas, tildes, formas NFC/NFD y espacios finales
 * (verificado en el laboratorio Percona sobre una base desechable). Los controles de NULL se conservan.
 */
class ComparacionExactaVersionesM101Test extends TestCase
{
    use ContextoPresupuestos, RefreshDatabase;

    private const JUSTIFICACION = 'Reposición de la bomba de agua del área técnica';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
    }

    private const TOKEN = '9f0c1d2e-3a4b-4c5d-8e6f-7a8b9c0d1e2f';

    /** Versión presentada por la vía real; la justificación y el token se fijan mientras es borrador (editable). */
    private function presentadaCon(?string $justificacion, ?string $token = self::TOKEN): VersionPresupuesto
    {
        $this->crear()->assertSessionHasNoErrors();
        DB::table('versiones_presupuesto')->where('id', $this->vigente()->id)->update(['justificacion' => $justificacion, 'token_envio' => $token]);
        $this->partida(['concepto' => 'Partida 1', 'precio_unitario' => '500'])->assertSessionHasNoErrors();
        $this->presentar()->assertSessionHasNoErrors();
        $this->flushSession();
        $version = $this->vigente();
        $this->assertSame('presentada', $version->estado->value);
        $this->assertSame([$justificacion, $token], [$version->justificacion, $version->token_envio]);

        return $version;
    }

    public static function variantesDeContenido(): array
    {
        return [
            'mayúsculas' => [self::JUSTIFICACION, 'REPOSICIÓN DE LA BOMBA DE AGUA DEL ÁREA TÉCNICA'],
            'una sola mayúscula' => [self::JUSTIFICACION, 'reposición de la bomba de agua del área técnica'],
            'sin tildes' => [self::JUSTIFICACION, 'Reposicion de la bomba de agua del area tecnica'],
            'ñ frente a n' => ['Compra de piñones', 'Compra de pinones'],
            'NFC frente a NFD' => ["Reposici\u{00F3}n", "Reposicio\u{0301}n"],
            'espacio final' => [self::JUSTIFICACION, self::JUSTIFICACION.' '],
            'nulo a texto' => [null, 'Justificación añadida después'],
            'texto a nulo' => [self::JUSTIFICACION, null],
            'vacío a nulo' => ['', null],
        ];
    }

    #[DataProvider('variantesDeContenido')]
    public function test_justificacion_de_una_presentada_no_admite_variantes(?string $original, ?string $variante): void
    {
        $version = $this->presentadaCon($original);
        foreach (['presentada', 'aprobada', 'devuelta', 'rechazada'] as $estado) {
            $this->assertBloqueado($version->id, ['estado' => $estado, 'justificacion' => $variante]);
        }
        $this->assertSame($original, DB::table('versiones_presupuesto')->where('id', $version->id)->value('justificacion'));
        $this->assertSame('presentada', DB::table('versiones_presupuesto')->where('id', $version->id)->value('estado'));
    }

    public function test_justificacion_nula_sin_cambios_admite_la_decision(): void
    {
        $version = $this->presentadaCon(null);
        DB::table('versiones_presupuesto')->where('id', $version->id)->update(['estado' => 'aprobada', 'justificacion' => null]);
        $this->assertSame('aprobada', DB::table('versiones_presupuesto')->where('id', $version->id)->value('estado'));
        $this->assertBloqueado($version->id, ['justificacion' => 'Texto posterior']);
    }

    public function test_token_envio_no_admite_cambio_de_mayusculas_ni_nulos(): void
    {
        $version = $this->presentadaCon(self::JUSTIFICACION);
        foreach ([strtoupper(self::TOKEN), self::TOKEN.' ', null] as $variante) {
            $this->assertBloqueado($version->id, ['estado' => 'aprobada', 'token_envio' => $variante]);
        }
        $this->assertSame(['presentada', self::TOKEN], array_values((array) DB::table('versiones_presupuesto')->where('id', $version->id)->first(['estado', 'token_envio'])));
    }

    public function test_token_envio_nulo_no_admite_valor_y_sin_cambios_admite_la_decision(): void
    {
        $version = $this->presentadaCon(self::JUSTIFICACION, null);
        $this->assertBloqueado($version->id, ['estado' => 'aprobada', 'token_envio' => self::TOKEN]);
        DB::table('versiones_presupuesto')->where('id', $version->id)->update(['estado' => 'devuelta', 'token_envio' => null]);
        $this->assertSame('devuelta', DB::table('versiones_presupuesto')->where('id', $version->id)->value('estado'));
    }

    public static function estadosNoCanonicos(): array
    {
        return [['APROBADA'], ['Aprobada'], ['aprobada '], [' aprobada'], ['aprobadá'], ['Devuelta'], ['RECHAZADA'], ['rechazada '], ['']];
    }

    #[DataProvider('estadosNoCanonicos')]
    public function test_la_decision_debe_ser_exactamente_aprobada_devuelta_o_rechazada(string $estado): void
    {
        $version = $this->presentadaCon(self::JUSTIFICACION);
        try {
            DB::table('versiones_presupuesto')->where('id', $version->id)->update(['estado' => $estado]);
            $this->fail("Se admitió el estado «{$estado}»");
        } catch (QueryException $e) {
            // En SQLite puede responder antes el disparador de valores válidos («presupuesto inconsistente»).
            $this->assertMatchesRegularExpression('/presupuesto (aprobado o presentado no se modifica|inconsistente)/', $e->getMessage());
        }
        $this->assertSame('presentada', DB::table('versiones_presupuesto')->where('id', $version->id)->value('estado'));
    }

    public function test_la_transicion_a_un_estado_nulo_se_rechaza(): void
    {
        $version = $this->presentadaCon(self::JUSTIFICACION);
        $this->expectException(QueryException::class);
        DB::table('versiones_presupuesto')->where('id', $version->id)->update(['estado' => null]);
    }

    private function assertBloqueado(int $versionId, array $cambio): void
    {
        try {
            DB::table('versiones_presupuesto')->where('id', $versionId)->update($cambio);
            $this->fail('El disparador permitió el cambio: '.json_encode($cambio, JSON_UNESCAPED_UNICODE));
        } catch (QueryException $e) {
            $this->assertStringContainsString('el presupuesto aprobado o presentado no se modifica', $e->getMessage());
        }
    }
}
