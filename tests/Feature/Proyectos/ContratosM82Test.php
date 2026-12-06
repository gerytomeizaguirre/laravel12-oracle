<?php

namespace Tests\Feature\Proyectos;

use App\Contracts\Proyectos\ControlPreparacionProyecto;
use App\Enums\EstadoRequisito;
use App\Models\Area;
use App\Models\Contrato;
use App\Models\DocumentoContrato;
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
use Tests\TestCase;

class ContratosM82Test extends TestCase
{
    use ContratacionD06ParaPruebas, RefreshDatabase;

    private User $admin;

    private Proyecto $proyecto;

    private Area $area;

    private Proceso $proceso;

    private User $gestor;

    private User $responsableContractual;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2027, 4, 5, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $orden = Operacion::factory()->create();
        $this->area = Area::findOrFail($orden->area_id);
        $this->proceso = (new Proceso)->forceFill([
            'codigo' => 'M82-D06', 'nombre' => 'Proceso contractual M8.2',
            'area_id' => $this->area->id, 'activo' => true,
        ]);
        $this->proceso->save();
        $this->gestor = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->responsableContractual = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->area->supervisores()->attach([$this->gestor->id, $this->responsableContractual->id]);
        $this->proceso->usuarios()->attach($this->gestor->id, ['activo' => true]);
        $this->proceso->usuarios()->attach($this->responsableContractual->id, ['activo' => true]);
        $orden->forceFill(['proceso_id' => $this->proceso->id, 'supervisor_id' => $this->gestor->id])->save();
        $this->proyecto = (new Proyecto)->forceFill([
            'codigo' => 'PRY-2027-00001', 'token_envio' => (string) Str::uuid(), 'operacion_id' => $orden->id,
            'alcance' => 'Modernizar el tablero', 'modalidad' => 'externa', 'version' => 1, 'creado_por_id' => $this->admin->id,
        ]);
        $this->proyecto->save();
    }

    private function proveedor(array $cambios = []): Proveedor
    {
        return $this->proveedorContratacionParaPrueba($this->admin, $this->gestor, $this->responsableContractual,
            $this->area, $this->proceso, $cambios['razon_social'] ?? 'Servicios Técnicos Norte');
    }

    private function datosContrato(Proveedor $proveedor, array $cambios = []): array
    {
        return $cambios + [
            'referencia' => 'REF-2027-01', 'objeto' => 'Reparación de tablero', 'alcance' => 'Intervención eléctrica documentada.',
            'valor' => '1250.50', 'moneda' => 'HNL', 'fecha_inicio' => '2027-04-01', 'fecha_vencimiento' => '2027-12-31',
            'proveedor_ids' => [$proveedor->id], 'token_envio' => (string) Str::uuid(), 'requiere_garantia' => false,
        ];
    }

    private function contrato(Proveedor $proveedor): Contrato
    {
        $this->actingAs($this->gestor)->post(route('contratos.store', $this->proyecto), $this->datosContrato($proveedor))
            ->assertSessionHasNoErrors();

        return Contrato::query()->latest('id')->firstOrFail();
    }

    public function test_auditor_ve_proveedor_y_contrato_solo_mientras_tiene_proceso_asignado(): void
    {
        $this->withoutVite();
        $orden = $this->proyecto->operacion;
        $proceso = $this->proceso->id;
        $auditor = User::factory()->rol('auditor')->create();
        DB::table('proceso_usuario')->insert([
            'proceso_id' => $proceso, 'user_id' => $auditor->id, 'activo' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $visible = $this->proveedor();
        $ajeno = $this->proveedor(['razon_social' => 'Proveedor B01 sin contrato']);
        $contrato = $this->contrato($visible);
        $this->flushSession();

        $this->actingAs($auditor)->get(route('proveedores.index'))->assertOk()
            ->assertSee($visible->razon_social)->assertDontSee($ajeno->razon_social);
        $this->get(route('proveedores.show', $visible))->assertOk();
        $this->get(route('proveedores.show', $ajeno))->assertForbidden();
        $this->get(route('contratos.index'))->assertOk()->assertSee($contrato->codigo)->assertDontSee($ajeno->razon_social);
        $this->get(route('contratos.show', $contrato))->assertOk();
        $this->post(route('proveedores.store'), [])->assertForbidden();
        DB::table('procesos')->where('id', $proceso)->update(['activo' => false]);
        $this->get(route('contratos.show', $contrato))->assertOk();
        DB::table('proceso_usuario')->where('proceso_id', $proceso)->where('user_id', $auditor->id)->update(['activo' => false]);
        $this->get(route('contratos.show', $contrato))->assertForbidden();
        $this->get(route('proveedores.show', $visible))->assertForbidden();
    }

    public function test_proveedor_unico_y_reenvio_idempotente(): void
    {
        $token = (string) Str::uuid();
        $datos = ['token_envio' => $token, 'razon_social' => '  Servicios   Técnicos Norte ',
            'contacto_comercial' => 'Oficina', 'correo' => 'info@ejemplo.test', 'telefono' => '2222-2222'];
        $this->designarContratoParaPrueba($this->admin, $this->gestor, $this->responsableContractual, $this->area, $this->proceso);
        $datos += ['tipo' => 'empresa', 'area_id' => $this->area->id, 'proceso_id' => $this->proceso->id];
        $this->actingAs($this->gestor)->post(route('proveedores.store'), $datos)->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('proveedores.store'), $datos)->assertSessionHasNoErrors();
        $this->assertSame(1, Proveedor::count());
        $this->post(route('proveedores.store'), [...$datos, 'token_envio' => (string) Str::uuid(), 'razon_social' => 'servicios técnicos norte'])
            ->assertSessionHasErrors('razon_social');
        $this->assertSame(1, Proveedor::query()->sole()->versiones()->count());
    }

    public function test_contrato_con_partes_y_valor_no_crea_registros_financieros(): void
    {
        $uno = $this->proveedor();
        $dos = $this->proveedor(['razon_social' => 'Taller Regional']);
        $datos = $this->datosContrato($uno, ['proveedor_ids' => [$uno->id, $dos->id]]);
        $this->actingAs($this->gestor)->post(route('contratos.store', $this->proyecto), $datos)->assertSessionHasNoErrors();
        $this->post(route('contratos.store', $this->proyecto), $datos)->assertSessionHasNoErrors();
        $contrato = Contrato::query()->sole();
        $this->assertSame('borrador', $contrato->estado->value);
        $this->assertSame('1250.50', $contrato->valor);
        $this->assertSame(2, $contrato->proveedores()->count());
        $this->assertSame(1, $contrato->versiones()->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'contrato.creado')->count());
        $this->assertSame(EstadoRequisito::Pendiente, collect(app(ControlPreparacionProyecto::class)->requisitos($this->proyecto))->keyBy('clave')['contratos']->estado);
    }

    public function test_vigencias_invalidas_y_proveedor_inactivo_se_rechazan(): void
    {
        $proveedor = $this->proveedor();
        $this->actingAs($this->gestor)->post(route('contratos.store', $this->proyecto), $this->datosContrato($proveedor, [
            'fecha_vencimiento' => '2027-01-01',
        ]))->assertSessionHasErrors('fecha_vencimiento');
        $this->patch(route('proveedores.desactivar', $proveedor), ['version' => 1, 'motivo' => 'Sin operaciones activas'])
            ->assertSessionHasNoErrors();
        $this->post(route('contratos.store', $this->proyecto), $this->datosContrato($proveedor))
            ->assertSessionHasErrors('proveedor_ids');
        $this->assertSame(0, Contrato::count());
    }

    public function test_documento_privado_formalizacion_y_bloqueo_m83(): void
    {
        $proveedor = $this->proveedor();
        $contrato = $this->contrato($proveedor);
        $this->actingAs($this->gestor)->post(route('contratos.documentos.store', $contrato), [
            'version' => 1, 'token_envio' => (string) Str::uuid(), 'tipo' => 'contrato',
            'archivo' => UploadedFile::fake()->create('acuerdo.pdf', 25, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $documento = DocumentoContrato::query()->sole();
        Storage::disk(DocumentoContrato::DISCO)->assertExists($documento->ruta);
        $this->get(route('contratos.documentos.descargar', [$contrato, $documento]))->assertOk();
        $this->actingAs($this->responsableContractual)->patch(route('contratos.estado', $contrato), [
            'version' => 1, 'estado' => 'formalizado', 'fecha_formalizacion' => '2027-04-04',
            'motivo' => 'Se firmó el acuerdo', 'documento_id' => $documento->id,
            'firmas_verificadas' => '1', 'observaciones_firma' => 'Las firmas de ambas partes fueron revisadas.',
        ])->assertSessionHasNoErrors();
        $requisitos = collect(app(ControlPreparacionProyecto::class)->requisitos($this->proyecto))->keyBy('clave');
        $this->assertSame(EstadoRequisito::Cumplido, $requisitos['contratos']->estado);
        $this->assertSame(EstadoRequisito::NoVerificable, $requisitos['ejecutores_externos']->estado);
        $this->assertNotNull(app(ControlPreparacionProyecto::class)->impedimentoParaIniciar($this->proyecto->operacion));
        $this->assertSame('HNL', $contrato->fresh()->moneda);
        $this->actingAs($this->gestor)->put(route('contratos.update', $contrato), $this->datosContrato($proveedor, [
            'version' => 2, 'motivo' => 'Ajuste de alcance contractual', 'objeto' => 'Objeto revisado',
        ]))->assertSessionHasNoErrors();
        $this->assertSame('borrador', $contrato->fresh()->estado->value);
        $this->assertSame(1, DocumentoContrato::count());
        Storage::disk(DocumentoContrato::DISCO)->assertExists($documento->ruta);
        $this->assertSame(EstadoRequisito::Pendiente,
            collect(app(ControlPreparacionProyecto::class)->requisitos($this->proyecto))->keyBy('clave')['contratos']->estado);
    }

    public function test_auditor_solo_lectura_y_operador_sin_acceso_contractual(): void
    {
        $contrato = $this->contrato($this->proveedor());
        $auditor = User::factory()->rol('auditor')->create();
        $orden = $this->proyecto->operacion;
        $proceso = DB::table('procesos')->insertGetId([
            'codigo' => 'B01-LECTURA', 'nombre' => 'Lectura contractual', 'area_id' => $orden->area_id,
            'activo' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $orden->forceFill(['proceso_id' => $proceso])->save();
        DB::table('proceso_usuario')->insert([
            'proceso_id' => $proceso, 'user_id' => $auditor->id, 'activo' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $operador = User::factory()->rol('operador')->create();
        $this->actingAs($auditor)->get(route('contratos.show', $contrato))->assertOk();
        $this->post(route('contratos.documentos.store', $contrato), [])->assertForbidden();
        $this->actingAs($operador)->get(route('contratos.show', $contrato))->assertForbidden();
        $this->get(route('proveedores.index'))->assertForbidden();
    }

    public function test_supervisor_de_otro_alcance_no_ve_ni_edita_contrato(): void
    {
        $contrato = $this->contrato($this->proveedor());
        $otraArea = Area::factory()->create();
        $ajeno = User::factory()->rol('supervisor')->create(['area_id' => $otraArea->id]);
        $otraArea->supervisores()->attach($ajeno->id);
        $this->actingAs($ajeno)->get(route('contratos.show', $contrato))->assertForbidden();
        $this->get(route('contratos.index'))->assertOk()->assertDontSee($contrato->codigo);
        $this->get(route('contratos.edit', $contrato))->assertForbidden();
        $this->post(route('contratos.documentos.store', $contrato), [])->assertForbidden();
    }

    public function test_version_obsoleta_no_sobrescribe_contrato(): void
    {
        $proveedor = $this->proveedor();
        $contrato = $this->contrato($proveedor);
        $datos = $this->datosContrato($proveedor, ['version' => 1, 'motivo' => 'Ajuste de alcance aprobado', 'objeto' => 'Nuevo objeto']);
        $this->actingAs($this->gestor)->put(route('contratos.update', $contrato), $datos)->assertSessionHasNoErrors();
        $this->put(route('contratos.update', $contrato), $datos)->assertSessionHasErrors('version');
        $this->assertSame(2, $contrato->fresh()->version);
        $this->assertSame(2, $contrato->versiones()->count());
    }

    public function test_contrato_duplicado_y_proyecto_interno_se_rechazan(): void
    {
        $proveedor = $this->proveedor();
        $this->contrato($proveedor);
        $this->actingAs($this->gestor)->post(route('contratos.store', $this->proyecto), $this->datosContrato($proveedor, [
            'referencia' => ' ref-2027-01 ',
        ]))->assertSessionHasErrors('referencia');
        $this->proyecto->forceFill(['modalidad' => 'interna'])->save();
        $this->post(route('contratos.store', $this->proyecto), $this->datosContrato($proveedor, ['referencia' => 'OTRA']))
            ->assertForbidden();
        $this->assertSame(1, Contrato::count());
    }

    public function test_token_de_contrato_no_se_reutiliza_en_otro_proyecto(): void
    {
        $proveedor = $this->proveedor();
        $token = (string) Str::uuid();
        $this->actingAs($this->gestor)->post(route('contratos.store', $this->proyecto),
            $this->datosContrato($proveedor, ['token_envio' => $token]))->assertSessionHasNoErrors();
        $orden = Operacion::factory()->create(['area_id' => $this->area->id, 'proceso_id' => $this->proceso->id,
            'supervisor_id' => $this->gestor->id]);
        $otro = (new Proyecto)->forceFill([
            'codigo' => 'PRY-2027-00002', 'token_envio' => (string) Str::uuid(), 'operacion_id' => $orden->id,
            'alcance' => 'Otro proyecto', 'modalidad' => 'mixta', 'version' => 1, 'creado_por_id' => $this->admin->id,
        ]);
        $otro->save();
        $this->post(route('contratos.store', $otro), $this->datosContrato($proveedor, [
            'token_envio' => $token, 'referencia' => 'OTRA-REF',
        ]))->assertSessionHasErrors('token_envio');
        $this->assertSame(1, Contrato::count());
    }

    public function test_documento_invalido_no_deja_archivos_y_descarga_requiere_permiso(): void
    {
        $contrato = $this->contrato($this->proveedor());
        $raiz = config('filesystems.disks.privado.root');
        $archivosAntes = Storage::disk(DocumentoContrato::DISCO)->allFiles('contratos');
        $this->actingAs($this->gestor)->post(route('contratos.documentos.store', $contrato), [
            'version' => 1, 'token_envio' => (string) Str::uuid(), 'tipo' => 'contrato',
            'archivo' => UploadedFile::fake()->create('comando.exe', 1, 'application/x-msdownload'),
        ])->assertSessionHasErrors('archivo');
        $this->assertSame(0, DocumentoContrato::count());
        $this->assertSame($archivosAntes, Storage::disk(DocumentoContrato::DISCO)->allFiles('contratos'));
        $this->assertStringContainsString('sigo-pruebas-discos-', $raiz);

        $this->post(route('contratos.documentos.store', $contrato), [
            'version' => 1, 'token_envio' => (string) Str::uuid(), 'tipo' => 'contrato',
            'archivo' => UploadedFile::fake()->create('contrato.pdf', 1, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $documento = DocumentoContrato::query()->sole();
        $operador = User::factory()->rol('operador')->create();
        $this->actingAs($operador)->get(route('contratos.documentos.descargar', [$contrato, $documento]))->assertForbidden();
        $this->assertSame(1, DocumentoContrato::count());
    }

    public function test_formulario_obsoleto_y_desactivacion_conservan_historial(): void
    {
        $proveedor = $this->proveedor();
        $this->contrato($proveedor);
        $this->actingAs($this->gestor)->patch(route('proveedores.desactivar', $proveedor), [
            'version' => 1, 'motivo' => 'Terminó actividad comercial',
        ])->assertSessionHasNoErrors();
        $this->patch(route('proveedores.desactivar', $proveedor), [
            'version' => 1, 'motivo' => 'Reintento no válido',
        ])->assertSessionHasErrors('version');
        $this->assertFalse($proveedor->fresh()->activo);
        $this->assertSame(1, $proveedor->contratos()->count());
        $this->assertSame(2, $proveedor->versiones()->count());
    }

    public function test_documentos_y_versiones_impiden_reversion_con_datos(): void
    {
        $this->proveedor();
        $migracion = require database_path('migrations/2027_04_10_000001_crear_proveedores_contratos_m82.php');
        $this->expectException(\RuntimeException::class);
        $migracion->down();
    }

    public function test_formularios_listados_y_ficha_renderizan_con_alcance(): void
    {
        $proveedor = $this->proveedor();
        $contrato = $this->contrato($proveedor);
        // B-23/B-31: el Administrador ya no recibe el catálogo completo; solo los históricos pendientes de alcance.
        $this->actingAs($this->admin)->get(route('proveedores.index'))->assertOk()->assertDontSee($proveedor->codigo)
            ->assertSee('No hay proveedores históricos pendientes de alcance.');
        $this->get(route('proveedores.create'))->assertForbidden();
        $this->actingAs($this->gestor)->get(route('proveedores.index'))->assertOk()->assertSee($proveedor->codigo);
        $this->actingAs($this->gestor)->get(route('proveedores.create'))->assertOk()->assertSee('Razón social');
        $this->get(route('proveedores.edit', $proveedor))->assertOk();
        $this->get(route('contratos.index'))->assertOk()->assertSee($contrato->codigo);
        $this->get(route('contratos.create', $this->proyecto))->assertOk()->assertSee('Partes externas');
        $this->get(route('contratos.edit', $contrato))->assertOk();
        $this->get(route('contratos.show', $contrato))->assertOk()->assertSee('Garantías');
        $this->get(route('proyectos.show', $this->proyecto))->assertOk()->assertSee($contrato->codigo);
    }

    /** Fase 1 (F): «Nuevo contrato» desde el listado y «Proveedores» como pestaña de Contratación. */
    public function test_fase1_nuevo_contrato_y_pestana_proveedores(): void
    {
        $proveedor = $this->proveedor(); // designa además al gestor contractual del alcance
        $html = $this->actingAs($this->gestor)->get(route('contratos.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Nuevo contrato', $html);
        $this->assertStringContainsString('<option value="'.$this->proyecto->id.'">', $html);
        $this->assertMatchesRegularExpression('/data-pestanas-contratacion.*Contratos.*Proveedores/s', $html);
        preg_match('/<nav aria-label="Navegación principal".*?<\/nav>/s', $html, $nav);
        // Orden del asesor: los proveedores tienen su propio grupo en el menú, además de la pestaña de Contratación.
        // Versión reducida: proveedores y contratistas dentro de «Materiales»; los contratos van en el proyecto.
        $this->assertMatchesRegularExpression('/Materiales.*Proveedores y contratistas/su', html_entity_decode($nav[0]));

        $this->get(route('contratos.nuevo', ['proyecto_id' => $this->proyecto->id]))->assertRedirect(route('contratos.create', $this->proyecto));
        $this->get(route('contratos.nuevo'))->assertSessionHasErrors('proyecto_id');
        $this->get(route('contratos.nuevo', ['proyecto_id' => 999999]))->assertNotFound();
        $this->actingAs($this->gestor)->get(route('proveedores.index'))->assertOk()->assertSee('data-pestanas-contratacion', false);
        // El alta sigue quedando en borrador (no se formaliza automáticamente).
        $contrato = $this->contrato($proveedor);
        $this->assertSame('borrador', $contrato->fresh()->estado->value);

        // Administrador: sin facultad contractual no recibe el botón ni puede saltar al formulario.
        $this->actingAs($this->admin)->get(route('contratos.index'))->assertOk()->assertDontSee('data-nuevo-contrato', false)
            ->assertSee('Tu cuenta no puede registrar contratos')->assertSee('designó como <strong>gestor contractual</strong>', false);
        $this->assertContains($this->get(route('contratos.nuevo', ['proyecto_id' => $this->proyecto->id]))->getStatusCode(), [403, 404]);
    }
}
