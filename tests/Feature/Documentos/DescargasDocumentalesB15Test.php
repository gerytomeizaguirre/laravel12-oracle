<?php

namespace Tests\Feature\Documentos;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\TestCase;

class DescargasDocumentalesB15Test extends TestCase
{
    use ContextoActividades, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararContexto();
        Storage::fake('privado');
    }

    private function pdf(): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-b15-');
        file_put_contents($ruta, "%PDF-1.4\n".str_repeat('0', 128)."\n%%EOF");
        $this->beforeApplicationDestroyed(fn () => @unlink($ruta));

        return new UploadedFile($ruta, 'Evidencia.pdf', null, null, true);
    }

    public function test_version_nueva_conserva_la_anterior_y_no_rebaja_clasificacion_sensible(): void
    {
        $actividad = $this->actividad();
        $ruta = route('actividades.evidencias.store', $actividad);
        $this->actingAs($this->pedro)->post($ruta, [
            'archivo' => $this->pdf(), 'clasificacion' => 'operativa_sensible',
        ])->assertSessionHasNoErrors();
        $primera = $actividad->evidencias()->sole();
        $this->assertSame(1, $primera->numero_version);
        $this->assertSame('operativa_sensible', $primera->clasificacion);
        $this->assertSame(64, strlen($primera->sha256));
        $this->post($ruta, [
            'archivo' => $this->pdf(), 'clasificacion' => 'operativa',
            'evidencia_anterior_id' => $primera->id,
            'motivo_version' => 'Corrección documentada de la evidencia.',
        ])->assertSessionHasErrorsIn('evidencia', 'clasificacion');
        $this->post($ruta, [
            'archivo' => $this->pdf(), 'clasificacion' => 'operativa_sensible',
            'evidencia_anterior_id' => $primera->id,
            'motivo_version' => 'Corrección documentada de la evidencia.',
        ])->assertSessionHasNoErrors();
        $segunda = $actividad->evidencias()->whereKeyNot($primera->id)->sole();
        $this->assertSame(2, $segunda->numero_version);
        $this->assertSame($primera->id, $segunda->evidencia_anterior_id);
        $this->assertTrue(Storage::disk('privado')->exists($primera->ruta));
        $this->assertTrue(Storage::disk('privado')->exists($segunda->ruta));
        $this->post($ruta, [
            'archivo' => $this->pdf(), 'clasificacion' => 'operativa_sensible',
            'evidencia_anterior_id' => $primera->id,
            'motivo_version' => 'Intento de repetir la sustitución.',
        ])->assertSessionHasErrorsIn('evidencia', 'evidencia_anterior_id');
        $this->assertSame(2, $actividad->evidencias()->count());
    }

    public function test_descarga_autorizada_se_audita_sin_ruta_ni_nombre_y_ajena_se_deniega(): void
    {
        $actividad = $this->actividad();
        $ruta = 'evidencias/actividades/'.$actividad->id.'/archivo-privado.pdf';
        Storage::disk('privado')->put($ruta, '%PDF-1.4 prueba');
        $documento = $actividad->evidencias()->forceCreate([
            'user_id' => $this->pedro->id, 'nombre_original' => 'expediente-privado.pdf',
            'ruta' => $ruta, 'mime' => 'application/pdf', 'tamano' => 15,
        ]);
        $enlace = route('actividades.evidencias.show', [$actividad, $documento]);
        $this->actingAs($this->laura)->get($enlace)->assertOk();
        $evento = DB::table('eventos_auditoria')->where('accion', 'documento.descarga')->sole();
        $this->assertSame($this->laura->id, $evento->actor_id);
        $this->assertSame($documento->id, $evento->entidad_id);
        $valores = json_decode($evento->valores, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('evidencias', $valores['fuente']);
        $this->assertSame('sin_clasificacion_historica', $valores['clase']);
        $this->assertNull($valores['version']);
        $this->assertStringNotContainsString($ruta, $evento->valores);
        $this->assertStringNotContainsString('expediente-privado', $evento->valores);
        $this->actingAs($this->otroSupervisor)->get($enlace)->assertForbidden();
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'documento.descarga')->count());
    }

    public function test_una_version_nueva_de_evidencia_historica_es_la_segunda_y_ambas_quedan_intactas(): void
    {
        $actividad = $this->actividad();
        $historica = $actividad->evidencias()->forceCreate([
            'user_id' => $this->pedro->id, 'nombre_original' => 'anterior.pdf',
            'ruta' => 'evidencias/actividades/historica.pdf', 'mime' => 'application/pdf', 'tamano' => 10,
        ]);

        $this->actingAs($this->pedro)->post(route('actividades.evidencias.store', $actividad), [
            'archivo' => $this->pdf(), 'clasificacion' => 'operativa',
            'evidencia_anterior_id' => $historica->id,
            'motivo_version' => 'Nueva evidencia que sustituye la anterior.',
        ])->assertSessionHasNoErrors();

        $nueva = $actividad->evidencias()->whereKeyNot($historica->id)->sole();
        $this->assertSame(2, $nueva->numero_version);
        $this->assertNull($historica->fresh()->numero_version);
        try {
            DB::table('evidencias')->where('id', $historica->id)->update(['nombre_original' => 'alterado.pdf']);
            $this->fail('La evidencia histórica sustituida debe quedar inmutable.');
        } catch (QueryException) {
            $this->assertSame('anterior.pdf', $historica->fresh()->nombre_original);
        }
        try {
            DB::table('evidencias')->where('id', $nueva->id)->update(['nombre_original' => 'alterado.pdf']);
            $this->fail('La versión nueva debe permanecer inmutable.');
        } catch (QueryException) {
            $this->assertSame($nueva->nombre_original, $nueva->fresh()->nombre_original);
        }
        try {
            DB::table('evidencias')->where('id', $nueva->id)->delete();
            $this->fail('La versión nueva no puede eliminarse.');
        } catch (QueryException) {
            $this->assertDatabaseHas('evidencias', ['id' => $nueva->id]);
        }
    }
}
