<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\GestionCierreFinanciero;
use App\Models\CierreFinanciero;
use App\Models\ConciliacionFinanciera;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/** M10.5: restricciones de base de datos, carreras simuladas en SQLite y reversiÃ³n con conservaciÃ³n. */
class ConciliacionIntegridadM105Test extends TestCase
{
    use ContextoConciliacion, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        Storage::fake('public');
    }

    private function solicitud(): CierreFinanciero
    {
        $this->ordenConciliable();
        $this->solicitarHttp()->assertSessionHasNoErrors();
        $this->flushSession();

        return CierreFinanciero::query()->sole();
    }

    private function falla(\Closure $escritura, string $mensaje): void
    {
        try {
            $escritura();
            $this->fail("Se esperaba el rechazo: {$mensaje}");
        } catch (QueryException $e) {
            $this->assertStringContainsString($mensaje, $e->getMessage());
        }
    }

    public function test_la_base_no_admite_un_estado_cerrado_ni_reabrir_ni_borrar(): void
    {
        $cierre = $this->solicitud();
        $this->falla(fn () => DB::table('cierres_financieros')->where('id', $cierre->id)->update(['estado' => 'cerrado', 'abierta_operacion_id' => null]), 'cierre financiero inconsistente');
        $this->falla(fn () => DB::table('cierres_financieros')->where('id', $cierre->id)->update(['huella' => str_repeat('0', 64)]), 'solicitud de cierre inmutable');
        $this->falla(fn () => DB::table('cierres_financieros')->where('id', $cierre->id)->update(['estado' => 'retirado']), 'solicitud de cierre inmutable');
        $this->falla(fn () => DB::table('cierres_financieros')->where('id', $cierre->id)->delete(), 'historial financiero protegido');
        DB::table('cierres_financieros')->where('id', $cierre->id)->update(['estado' => 'retirado', 'abierta_operacion_id' => null]);
        $this->falla(fn () => DB::table('cierres_financieros')->where('id', $cierre->id)->update(['estado' => 'pendiente_autorizacion', 'abierta_operacion_id' => $cierre->operacion_id]), 'solicitud de cierre inmutable');

        $foto = ConciliacionFinanciera::query()->firstOrFail();
        $this->falla(fn () => DB::table('conciliaciones_financieras')->where('id', $foto->id)->update(['gastado' => '1.00']), 'historial financiero protegido');
        $this->falla(fn () => DB::table('conciliaciones_financieras')->where('id', $foto->id)->delete(), 'historial financiero protegido');
        $this->expectException(LogicException::class);
        $foto->delete();
    }

    public function test_solicitud_solo_sobre_evaluacion_conciliada_de_la_misma_orden_y_una_pendiente_por_orden(): void
    {
        $cierre = $this->solicitud();
        $base = collect(DB::table('cierres_financieros')->find($cierre->id))->except(['id', 'codigo'])->all();
        // Segunda pendiente para la misma orden: UNIQUE(abierta_operacion_id).
        $otraFoto = collect(DB::table('conciliaciones_financieras')->find($cierre->conciliacion_financiera_id))->except(['id'])->merge(['token_envio' => (string) Str::uuid()])->all();
        $fotoId = DB::table('conciliaciones_financieras')->insertGetId($otraFoto);
        $this->falla(fn () => DB::table('cierres_financieros')->insert(['conciliacion_financiera_id' => $fotoId, 'token_envio' => (string) Str::uuid()] + $base), 'UNIQUE');
        // Nace retirada o sin orden abierta: rechazada.
        $this->falla(fn () => DB::table('cierres_financieros')->insert(['conciliacion_financiera_id' => $fotoId, 'abierta_operacion_id' => null,
            'token_envio' => (string) Str::uuid()] + $base), 'solicitud de cierre inconsistente');
        // Sobre una evaluaciÃ³n no conciliada (con la pendiente ya retirada para aislar la regla).
        DB::table('cierres_financieros')->where('id', $cierre->id)->update(['estado' => 'retirado', 'abierta_operacion_id' => null]);
        $pendiente = DB::table('conciliaciones_financieras')->insertGetId(['resultado' => 'pendiente_conciliacion', 'token_envio' => (string) Str::uuid()] + $otraFoto);
        $this->falla(fn () => DB::table('cierres_financieros')->insert(['conciliacion_financiera_id' => $pendiente,
            'token_envio' => (string) Str::uuid()] + $base), 'solicitud de cierre inconsistente');
        $this->assertSame(1, CierreFinanciero::query()->count());
    }

    public function test_carreras_simuladas_serializadas_por_el_bloqueo_de_la_orden(): void
    {
        $this->ordenConciliable();
        $huella = $this->conciliacion()['huella'];
        $accion = app(GestionCierreFinanciero::class);
        // A: dos solicitudes con tokens distintos sobre los mismos datos: la segunda ve la primera tras el bloqueo.
        $accion->solicitar($this->laura, $this->operacion, $huella, (string) Str::uuid());
        try {
            $accion->solicitar($this->admin, $this->operacion, $huella, (string) Str::uuid());
            $this->fail('La segunda solicitud debÃ­a rechazarse.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Ya existe una solicitud', json_encode($e->errors(), JSON_UNESCAPED_UNICODE));
        }
        // B: retiro y solicitud nueva con el mismo token de retiro reutilizado en otra solicitud se rechaza.
        $cierre = CierreFinanciero::query()->sole();
        $token = (string) Str::uuid();
        $accion->retirar($this->laura, $this->operacion, $cierre->id, $token);
        $nueva = $accion->solicitar($this->laura, $this->operacion, $huella, (string) Str::uuid());
        $this->expectException(ValidationException::class);
        $accion->retirar($this->laura, $this->operacion, $nueva->id, $token);
    }

    public function test_reversion_de_la_migracion_se_niega_con_historia_y_procede_vacia(): void
    {
        $migracion = require database_path('migrations/2027_10_01_000001_crear_conciliacion_cierre_m105.php');
        $migracion->down();
        $this->assertFalse(Schema::hasTable('cierres_financieros'));
        $this->assertFalse(Schema::hasTable('conciliaciones_financieras'));
        $migracion->up();
        $this->assertTrue(Schema::hasTable('cierres_financieros'));

        $this->autorizado('1000');
        $this->evaluarHttp()->assertSessionHasNoErrors();
        $this->expectException(RuntimeException::class);
        $migracion->down();
    }
}
