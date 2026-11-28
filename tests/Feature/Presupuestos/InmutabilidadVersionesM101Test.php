<?php

namespace Tests\Feature\Presupuestos;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InmutabilidadVersionesM101Test extends TestCase
{
    use ContextoPresupuestos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
    }

    public function test_presentada_rechaza_cambios_sustantivos_incluso_junto_a_una_decision(): void
    {
        $version = $this->presentado();
        $original = DB::table('versiones_presupuesto')->where('id', $version->id)->first();
        $cambios = [
            'id' => $version->id + 1000,
            'numero' => 2,
            'justificacion' => 'Justificación sustituida',
            'version_base_id' => $version->id,
            'token_envio' => (string) Str::uuid(),
            'creada_por_id' => $this->sofia->id,
            'presentada_por_id' => null,
            'presentada_at' => null,
            'solicitud_autorizacion_id' => null,
            'total_estimado' => '801.00',
            'created_at' => '2020-01-01 00:00:00',
        ];

        foreach ($cambios as $campo => $valor) {
            foreach (['aprobada', 'presentada'] as $estado) {
                $this->assertBloqueado($version->id, [$campo => $valor, 'estado' => $estado], $campo.' / '.$estado);
            }
        }

        $this->assertEquals($original, DB::table('versiones_presupuesto')->where('id', $version->id)->first());
    }

    #[DataProvider('decisionesValidas')]
    public function test_presentada_admite_solo_transicion_de_estado_y_updated_at(string $decision): void
    {
        $version = $this->presentado();
        $original = DB::table('versiones_presupuesto')->where('id', $version->id)->first();
        $nuevoTimestamp = '2030-01-01 00:00:00';

        DB::table('versiones_presupuesto')->where('id', $version->id)
            ->update(['estado' => $decision, 'updated_at' => $nuevoTimestamp]);

        $actual = DB::table('versiones_presupuesto')->where('id', $version->id)->first();
        $this->assertSame($decision, $actual->estado);
        $this->assertSame($nuevoTimestamp, $actual->updated_at);
        $actual->estado = $original->estado;
        $actual->updated_at = $original->updated_at;
        $this->assertEquals($original, $actual);

        $this->assertBloqueado($version->id, ['justificacion' => 'Cambio posterior'], $decision);
        $this->assertBloqueado($version->id, ['estado' => 'presentada'], $decision.' / regreso');
    }

    public static function decisionesValidas(): array
    {
        return [['aprobada'], ['devuelta'], ['rechazada']];
    }

    public function test_borrador_conserva_su_edicion(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $version = $this->vigente();
        DB::table('versiones_presupuesto')->where('id', $version->id)
            ->update(['justificacion' => 'Corrección de borrador']);
        $this->assertSame('Corrección de borrador', $version->fresh()->justificacion);
    }

    private function assertBloqueado(int $versionId, array $cambio, string $contexto): void
    {
        try {
            DB::table('versiones_presupuesto')->where('id', $versionId)->update($cambio);
            $this->fail('El disparador permitió el cambio: '.$contexto);
        } catch (QueryException $e) {
            $this->assertStringContainsString('el presupuesto aprobado o presentado no se modifica', $e->getMessage(), $contexto);
        }
    }
}
