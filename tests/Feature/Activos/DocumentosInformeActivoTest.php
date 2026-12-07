<?php

namespace Tests\Feature\Activos;

use App\Models\Activo;
use App\Models\Area;
use App\Models\DocumentoActivo;
use App\Models\Proceso;
use App\Models\User;
use App\Queries\Activos\InformeActivo;
use App\Support\ArchivosPrivados;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Documentos del activo, aviso «sin plan preventivo» e informe PDF por activo (docs/ACTIVOS_DOCUMENTOS_INFORME.md).
 */
class DocumentosInformeActivoTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $ajeno;

    private Proceso $elec;

    private Activo $activo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake(ArchivosPrivados::DISCO);
        $this->travelTo(CarbonImmutable::create(2027, 4, 5, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create(['nombre' => 'Área A']);
        $otraArea = Area::factory()->create(['nombre' => 'Área B']);
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Eléctrico', 'area_id' => $area->id]);
        $hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $otraArea->id]);
        $this->supervisor = $this->lectorCon('supervisor', $this->elec);
        $this->supervisor->forceFill(['area_id' => $area->id])->save();
        $area->supervisores()->attach($this->supervisor->id);
        $this->operador = $this->lectorCon('operador', $this->elec);
        $this->operador->forceFill(['area_id' => $area->id])->save();
        $this->ajeno = $this->lectorCon('supervisor', $hidro);
        $otraArea->supervisores()->attach($this->ajeno->id);
        $this->activo = $this->activo($this->elec, $this->tipo([$this->elec]), ['codigo' => 'GEN-01', 'nombre' => 'Generador principal']);
        // El activo queda en la infraestructura del área: el operador del área trabaja en ella.
        $this->operador->refresh();
    }

    private function subir(User $actor, array $cambios = [], ?UploadedFile $archivo = null)
    {
        return $this->actingAs($actor)->post(route('activos.documentos.store', $this->activo), $cambios + [
            'tipo' => 'manual', 'titulo' => 'Manual de operación', 'token_envio' => (string) Str::uuid(),
            'archivo' => $archivo ?? UploadedFile::fake()->create('manual.pdf', 120, 'application/pdf'),
        ]);
    }

    public function test_documentos_privados_con_permisos_retiro_y_auditoria(): void
    {
        $this->subir($this->supervisor)->assertSessionHasNoErrors();
        $this->subir($this->supervisor, ['tipo' => 'garantia', 'titulo' => 'Garantía del fabricante', 'vence' => '2027-03-31'])->assertSessionHasNoErrors();
        $this->subir($this->admin, ['titulo' => 'Ficha del proveedor', 'tipo' => 'ficha_tecnica'])->assertSessionHasNoErrors();
        $this->assertSame(3, DocumentoActivo::query()->count());
        // Tipo de archivo no admitido; el operador y el supervisor ajeno no suben.
        $this->subir($this->supervisor, [], UploadedFile::fake()->create('virus.exe', 10, 'application/octet-stream'))->assertSessionHasErrors('archivo', null, 'documento');
        $this->subir($this->operador)->assertForbidden();
        $this->subir($this->ajeno)->assertForbidden();

        $garantia = DocumentoActivo::query()->where('tipo', 'garantia')->firstOrFail();
        Storage::disk(ArchivosPrivados::DISCO)->assertExists($garantia->ruta);
        $this->assertStringNotContainsString('garantia', $garantia->ruta); // nombre generado
        $this->actingAs($this->operador)->get(route('activos.show', $this->activo))->assertOk()
            ->assertSee('Garantía del fabricante')->assertSee('data-documento-vencido', false)->assertDontSee('Agregar documento');
        $this->actingAs($this->operador)->get(route('activos.documentos.descargar', $garantia))->assertOk();
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'documento.descarga', 'entidad_id' => $garantia->id]);
        $this->actingAs($this->ajeno)->get(route('activos.documentos.descargar', $garantia))->assertForbidden();

        $this->actingAs($this->supervisor)->post(route('activos.documentos.retirar', $garantia), ['motivo_retiro' => 'corto'])->assertSessionHasErrors('motivo_retiro', null, 'retiro-'.$garantia->id);
        $this->actingAs($this->supervisor)->post(route('activos.documentos.retirar', $garantia), ['motivo_retiro' => 'Garantía vencida, reemplazada por la extendida.'])->assertSessionHasNoErrors();
        $this->assertNotNull($garantia->fresh()->retirado_at);
        Storage::disk(ArchivosPrivados::DISCO)->assertExists($garantia->ruta); // el archivo se conserva
        $this->actingAs($this->operador)->get(route('activos.show', $this->activo))->assertDontSee('Garantía del fabricante');
        $this->assertDatabaseHas('eventos_auditoria', ['entidad_tipo' => 'documento_activo', 'accion' => 'activo.documento_retirado']);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('valores', 'like', '%'.$garantia->ruta.'%')->count());
    }

    public function test_aviso_de_activo_sin_plan_preventivo(): void
    {
        $inactivo = $this->activo($this->elec, $this->activo->tipo, ['codigo' => 'GEN-02', 'nombre' => 'Generador retirado', 'activo' => false]);
        $this->actingAs($this->supervisor)->get(route('activos.index'))->assertOk()->assertSee('1 sin plan preventivo');
        $this->actingAs($this->supervisor)->get(route('activos.index', ['cobertura' => 'sin_plan']))->assertOk()->assertSee('GEN-01')->assertDontSee('GEN-02');
        $this->actingAs($this->supervisor)->get(route('activos.show', $this->activo))->assertOk()->assertSee('data-sin-plan', false);

        // Un mantenimiento preventivo programado lo cubre.
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $this->activo->id, 'tipo' => 'preventivo', 'nombre' => 'Revisión mensual',
            'periodicidad' => 'mensual', 'fecha_programada' => '2027-04-10', 'responsable_id' => $this->operador->id])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->get(route('activos.index', ['cobertura' => 'sin_plan']))->assertOk()->assertDontSee('GEN-01');
        $this->actingAs($this->supervisor)->get(route('activos.show', $this->activo))->assertDontSee('data-sin-plan', false);
        $this->assertFalse($inactivo->activo);
    }

    public function test_informe_pdf_del_activo_con_alcance(): void
    {
        $this->subir($this->supervisor)->assertSessionHasNoErrors();
        $respuesta = $this->actingAs($this->operador)->get(route('activos.informe', $this->activo))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $respuesta->getContent());
        $this->assertStringContainsString('informe-activo-gen-01.pdf', (string) $respuesta->headers->get('Content-Disposition'));
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'reporte.exportado', 'actor_id' => $this->operador->id]);
        $this->actingAs($this->ajeno)->get(route('activos.informe', $this->activo))->assertForbidden();
        $html = view('activos.informe-pdf', app(InformeActivo::class)->datos($this->supervisor, $this->activo)
            + ['generadoPor' => 'Prueba', 'generado' => now()])->render();
        $this->assertStringContainsString('Manual de operación', $html);
        $this->assertStringContainsString('Sin plan preventivo', $html);
        $this->assertStringNotContainsString('Q ', $html); // sin importes
    }
}
