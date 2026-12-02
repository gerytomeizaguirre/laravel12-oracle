<?php

namespace Tests\Feature\Seguridad;

use App\Models\Area;
use App\Models\Contrato;
use App\Models\DocumentoContrato;
use App\Models\DocumentoGarantia;
use App\Models\DocumentoProveedor;
use App\Models\GarantiaContrato;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Proyectos\ContratacionD06ParaPruebas;
use Tests\TestCase;

/**
 * B-23 (decisiones 3, 5 y 33; DOC-01), defectos D1–D4 de la auditoría posterior a la Ronda 0: el Administrador conserva
 * la ficha administrativa del contrato, pero no el valor, el alcance, los documentos contractual_economica, las garantías,
 * las obligaciones ni la ficha y evidencias de proveedores. Supervisores con alcance y Auditor del proceso conservan el
 * acceso que ya tenían; las descargas permitidas siguen auditadas.
 */
class PrivacidadContractualB23Test extends TestCase
{
    use ContratacionD06ParaPruebas, RefreshDatabase;

    private const VALOR = '98765.43';

    private const ALCANCE = 'Alcance reservado B23 con condiciones económicas';

    private const COBERTURA = 'Cobertura reservada B23 por cumplimiento';

    private User $admin;

    private User $gestor;

    private User $responsable;

    private User $auditor;

    private User $auditorAjeno;

    private User $supervisorAjeno;

    private User $operador;

    private Area $area;

    private Proceso $proceso;

    private Proyecto $proyecto;

    private Proveedor $proveedor;

    private Contrato $contrato;

    private DocumentoContrato $documentoV1;

    private GarantiaContrato $garantia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2027, 4, 5, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $orden = Operacion::factory()->create();
        $this->area = Area::findOrFail($orden->area_id);
        $this->proceso = (new Proceso)->forceFill(['codigo' => 'B23-01', 'nombre' => 'Proceso contractual B-23',
            'area_id' => $this->area->id, 'activo' => true]);
        $this->proceso->save();
        $this->gestor = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->responsable = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $orden->forceFill(['proceso_id' => $this->proceso->id, 'supervisor_id' => $this->gestor->id])->save();
        // El Administrador tiene una relación administrativa con el proyecto (lo registró): no le concede detalle.
        $this->proyecto = (new Proyecto)->forceFill([
            'codigo' => 'PRY-B23-00001', 'token_envio' => (string) Str::uuid(), 'operacion_id' => $orden->id,
            'alcance' => 'Proyecto B-23', 'modalidad' => 'externa', 'version' => 1, 'creado_por_id' => $this->admin->id,
        ]);
        $this->proyecto->save();
        $this->proveedor = $this->proveedorContratacionParaPrueba($this->admin, $this->gestor, $this->responsable,
            $this->area, $this->proceso, 'Constructora Reservada B23');

        $this->auditor = User::factory()->rol('auditor')->create();
        $this->proceso->usuarios()->attach($this->auditor->id, ['activo' => true]);
        $this->auditorAjeno = User::factory()->rol('auditor')->create();
        $otraArea = Area::factory()->create();
        $this->supervisorAjeno = User::factory()->rol('supervisor')->create(['area_id' => $otraArea->id]);
        $otraArea->supervisores()->attach($this->supervisorAjeno->id);
        $this->operador = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->proceso->usuarios()->attach($this->operador->id, ['activo' => true]);

        $this->actingAs($this->gestor)->post(route('contratos.store', $this->proyecto), $this->datosContrato()
            + ['token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->contrato = Contrato::query()->sole();
        $this->actingAs($this->gestor)->post(route('contratos.documentos.store', $this->contrato), [
            'version' => 1, 'token_envio' => (string) Str::uuid(), 'tipo' => 'contrato',
            'archivo' => UploadedFile::fake()->create('contrato-reservado-v1.pdf', 20, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->documentoV1 = DocumentoContrato::query()->sole();
        $this->actingAs($this->gestor)->post(route('contratos.garantias.store', $this->contrato), [
            'tipo' => 'Fianza de cumplimiento', 'cobertura' => self::COBERTURA, 'fecha_inicio' => '2027-04-01',
            'fecha_vencimiento' => '2027-12-31', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $this->garantia = GarantiaContrato::query()->sole();
        $this->actingAs($this->gestor)->post(route('contratos.garantias.documentos.store', [$this->contrato, $this->garantia]), [
            'version' => 1, 'token_envio' => (string) Str::uuid(),
            'archivo' => UploadedFile::fake()->create('fianza-reservada.pdf', 20, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        // Versión 2 del contrato: el documento de la versión 1 queda como documento antiguo vinculado.
        $this->actingAs($this->gestor)->put(route('contratos.update', $this->contrato), $this->datosContrato()
            + ['version' => 1, 'motivo' => 'Ajuste documentado del alcance', 'alcance' => self::ALCANCE.' (versión 2)'])
            ->assertSessionHasNoErrors();
        $this->flushSession();
    }

    private function datosContrato(): array
    {
        return [
            'referencia' => 'REF-B23', 'objeto' => 'Obra eléctrica B23', 'alcance' => self::ALCANCE,
            'valor' => self::VALOR, 'moneda' => 'HNL', 'fecha_inicio' => '2027-04-01', 'fecha_vencimiento' => '2027-12-31',
            'proveedor_ids' => [$this->proveedor->id], 'requiere_garantia' => false,
        ];
    }

    private function documentoGarantia(): DocumentoGarantia
    {
        return DocumentoGarantia::query()->sole();
    }

    private function descargasAuditadas(): int
    {
        return DB::table('eventos_auditoria')->where('accion', 'documento.descarga')->count();
    }

    public function test_d1_administrador_conserva_la_ficha_administrativa_sin_valor_ni_alcance(): void
    {
        $ficha = $this->actingAs($this->admin)->get(route('contratos.show', $this->contrato))->assertOk()
            ->assertSee($this->contrato->codigo)->assertSee('Obra eléctrica B23')->assertSee('Constructora Reservada B23')
            ->assertSee('data-ficha-administrativa', false);
        foreach (['98765', self::ALCANCE, self::COBERTURA, 'contrato-reservado-v1.pdf', 'Ajuste documentado del alcance',
            route('contratos.obligaciones.show', $this->contrato), route('contratos.garantias.show', [$this->contrato, $this->garantia]),
            'data-valor-contractual'] as $protegido) {
            $ficha->assertDontSee($protegido, false);
        }
        $ficha->assertSee('1 garantía(s) registrada(s)');
        $this->actingAs($this->admin)->get(route('contratos.index'))->assertOk()->assertSee($this->contrato->codigo)
            ->assertDontSee('98765')->assertDontSee('<th class="p-2">Valor</th>', false);
        $this->actingAs($this->admin)->get(route('proyectos.show', $this->proyecto))->assertOk()->assertSee($this->contrato->codigo)
            ->assertDontSee('98.765')->assertDontSee('Valor contractual documental');
        $this->assertFalse($this->admin->can('verValores', Contrato::class));
        $this->assertFalse($this->admin->can('verDetalle', $this->contrato));
    }

    public function test_d1_supervisores_con_alcance_y_auditor_del_proceso_conservan_el_detalle(): void
    {
        foreach ([$this->gestor, $this->responsable, $this->auditor] as $actor) {
            $this->actingAs($actor)->get(route('contratos.show', $this->contrato))->assertOk()
                ->assertSee(self::VALOR)->assertSee(self::ALCANCE)->assertSee('contrato-reservado-v1.pdf')
                ->assertSee(route('contratos.obligaciones.show', $this->contrato), false);
            $this->actingAs($actor)->get(route('contratos.index'))->assertOk()->assertSee(self::VALOR);
            $this->actingAs($actor)->get(route('proyectos.show', $this->proyecto))->assertOk()->assertSee('98.765,43');
        }
        foreach ([$this->auditorAjeno, $this->supervisorAjeno] as $ajeno) {
            $this->actingAs($ajeno)->get(route('contratos.show', $this->contrato))->assertForbidden()->assertDontSee('98765');
            $this->actingAs($ajeno)->get(route('contratos.index'))->assertOk()->assertDontSee($this->contrato->codigo);
        }
        $this->actingAs($this->operador)->get(route('contratos.show', $this->contrato))->assertForbidden();
        $this->actingAs($this->operador)->get(route('contratos.index'))->assertForbidden();
    }

    public function test_d2_documentos_y_garantias_contractuales_se_deniegan_al_administrador_por_url_directa(): void
    {
        $antes = $this->descargasAuditadas();
        $rutas = [
            route('contratos.documentos.descargar', [$this->contrato, $this->documentoV1]),
            route('contratos.garantias.show', [$this->contrato, $this->garantia]),
            route('contratos.garantias.documentos.descargar', [$this->contrato, $this->garantia, $this->documentoGarantia()]),
        ];
        foreach ([$this->admin, $this->auditorAjeno, $this->supervisorAjeno, $this->operador] as $actor) {
            foreach ($rutas as $ruta) {
                $this->actingAs($actor)->get($ruta)->assertForbidden()->assertDontSee(self::COBERTURA)->assertDontSee('98765');
            }
        }
        $this->assertSame($antes, $this->descargasAuditadas(), 'Las denegaciones no se auditan como descargas.');
    }

    public function test_d2_documento_de_version_anterior_solo_para_quien_tiene_detalle_y_queda_auditado(): void
    {
        $this->assertSame(2, $this->contrato->fresh()->version);
        $antes = $this->descargasAuditadas();
        $this->actingAs($this->admin)->get(route('contratos.documentos.descargar', [$this->contrato, $this->documentoV1]))->assertForbidden();
        foreach ([$this->gestor, $this->auditor] as $actor) {
            $this->actingAs($actor)->get(route('contratos.documentos.descargar', [$this->contrato, $this->documentoV1]))->assertOk();
            $this->actingAs($actor)->get(route('contratos.garantias.documentos.descargar', [$this->contrato, $this->garantia, $this->documentoGarantia()]))->assertOk();
            $this->actingAs($actor)->get(route('contratos.garantias.show', [$this->contrato, $this->garantia]))->assertOk()->assertSee(self::COBERTURA);
        }
        $this->assertSame($antes + 4, $this->descargasAuditadas());
        $clases = DB::table('eventos_auditoria')->where('accion', 'documento.descarga')->pluck('valores')
            ->map(fn ($v) => json_decode($v, true)['clase'])->unique()->values()->all();
        $this->assertSame(['contractual_economica'], $clases);
    }

    public function test_d2_documento_de_otro_contrato_no_se_obtiene_manipulando_ids(): void
    {
        $this->actingAs($this->gestor)->post(route('contratos.store', $this->proyecto), ['token_envio' => (string) Str::uuid(),
            'referencia' => 'REF-B23-2'] + $this->datosContrato())->assertSessionHasNoErrors();
        $segundo = Contrato::query()->latest('id')->firstOrFail();
        $this->actingAs($this->gestor)->get(route('contratos.documentos.descargar', [$segundo, $this->documentoV1]))->assertNotFound();
        // Sin facultad, la respuesta es 403 antes de revelar si el documento pertenece al contrato.
        $this->actingAs($this->admin)->get(route('contratos.documentos.descargar', [$segundo, $this->documentoV1]))->assertForbidden();
        $this->actingAs($this->admin)->get(route('contratos.garantias.show', [$segundo, $this->garantia]))->assertNotFound();
    }

    public function test_d3_administrador_sin_ficha_ni_evidencias_de_proveedores_regularizados(): void
    {
        $documento = DocumentoProveedor::query()->sole();
        $this->actingAs($this->admin)->get(route('proveedores.show', $this->proveedor))->assertForbidden()
            ->assertDontSee('contacto@ejemplo.test');
        $this->actingAs($this->admin)->get(route('proveedores.documentos.descargar', [$this->proveedor, $documento]))->assertForbidden();
        $this->actingAs($this->admin)->get(route('proveedores.index'))->assertOk()->assertDontSee($this->proveedor->codigo)
            ->assertDontSee('Oficina comercial')->assertSee('data-regularizacion-alcance', false);
        $this->assertFalse($this->admin->can('regularizarAlcance', $this->proveedor), 'Un proveedor con alcance no se regulariza.');
        // Quien tiene el proceso conserva la ficha y la evidencia; los ajenos no.
        $antes = $this->descargasAuditadas();
        foreach ([$this->gestor, $this->auditor] as $actor) {
            $this->actingAs($actor)->get(route('proveedores.show', $this->proveedor))->assertOk()->assertSee('contacto@ejemplo.test');
            $this->actingAs($actor)->get(route('proveedores.documentos.descargar', [$this->proveedor, $documento]))->assertOk();
        }
        $this->assertSame($antes + 2, $this->descargasAuditadas());
        foreach ([$this->auditorAjeno, $this->supervisorAjeno] as $ajeno) {
            $this->actingAs($ajeno)->get(route('proveedores.show', $this->proveedor))->assertForbidden();
            $this->actingAs($ajeno)->get(route('proveedores.documentos.descargar', [$this->proveedor, $documento]))->assertForbidden();
        }
        $this->actingAs($this->operador)->get(route('proveedores.index'))->assertForbidden();
    }

    public function test_d3_filtro_de_partes_del_listado_de_contratos_no_expone_el_catalogo(): void
    {
        $this->proveedorContratacionParaPrueba($this->admin, $this->gestor, $this->responsable, $this->area, $this->proceso,
            'Proveedor Sin Contratos B23');
        $this->actingAs($this->gestor)->get(route('contratos.index'))->assertOk()->assertSee('Constructora Reservada B23')
            ->assertDontSee('Proveedor Sin Contratos B23');
        $this->actingAs($this->supervisorAjeno)->get(route('contratos.index'))->assertOk()->assertDontSee('Constructora Reservada B23');
    }

    public function test_d4_obligaciones_contractuales_solo_con_detalle_contractual(): void
    {
        foreach ([$this->admin, $this->auditorAjeno, $this->supervisorAjeno, $this->operador] as $actor) {
            $this->actingAs($actor)->get(route('contratos.obligaciones.show', $this->contrato))->assertForbidden();
            $this->actingAs($actor)->post(route('contratos.obligaciones.store', $this->contrato), [
                'token_envio' => (string) Str::uuid(), 'version_contrato' => 2, 'tipo' => 'conformidad',
                'documento_contrato_id' => $this->documentoV1->id, 'motivo' => 'Intento sin facultad contractual.',
            ])->assertForbidden();
        }
        foreach ([$this->gestor, $this->responsable, $this->auditor] as $actor) {
            $this->actingAs($actor)->get(route('contratos.obligaciones.show', $this->contrato))->assertOk()
                ->assertSee('Obligaciones de '.$this->contrato->codigo);
        }
        // El Auditor consulta, pero no prepara actuaciones.
        $this->actingAs($this->auditor)->get(route('contratos.obligaciones.show', $this->contrato))
            ->assertDontSee('Guardar evidencia preparatoria');
        $this->assertSame(0, DB::table('actuaciones_contractuales')->count());
    }

    public function test_auditor_pierde_el_detalle_al_revocarse_su_proceso(): void
    {
        $this->actingAs($this->auditor)->get(route('contratos.obligaciones.show', $this->contrato))->assertOk();
        DB::table('proceso_usuario')->where('user_id', $this->auditor->id)->where('proceso_id', $this->proceso->id)->update(['activo' => false]);
        $this->actingAs($this->auditor)->get(route('contratos.show', $this->contrato))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('contratos.obligaciones.show', $this->contrato))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('contratos.documentos.descargar', [$this->contrato, $this->documentoV1]))->assertForbidden();
    }

    public function test_usuario_inactivo_no_accede_al_detalle(): void
    {
        $this->gestor->forceFill(['activo' => false])->save();
        $respuesta = $this->actingAs($this->gestor)->get(route('contratos.documentos.descargar', [$this->contrato, $this->documentoV1]));
        $this->assertNotSame(200, $respuesta->getStatusCode());
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'documento.descarga')->where('actor_id', $this->gestor->id)->count());
    }
}
