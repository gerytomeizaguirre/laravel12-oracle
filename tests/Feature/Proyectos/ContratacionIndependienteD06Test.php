<?php

namespace Tests\Feature\Proyectos;

use App\Actions\Proyectos\GestionarDesignacionContractual;
use App\Actions\Proyectos\GestionContratos;
use App\Actions\Proyectos\GestionHomologaciones;
use App\Actions\Proyectos\GestionProveedores;
use App\Enums\EstadoContrato;
use App\Enums\FacultadContractual;
use App\Models\Area;
use App\Models\DesignacionContractual;
use App\Models\DocumentoContrato;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\SolicitudHomologacion;
use App\Models\User;
use App\Queries\Proyectos\FacultadesContractuales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ContratacionIndependienteD06Test extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $gestor;

    private User $responsable;

    private Area $area;

    private Proceso $proceso;

    private Proyecto $proyecto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->proceso = (new Proceso)->forceFill([
            'codigo' => 'D06-01', 'nombre' => 'Proceso D06', 'area_id' => $this->area->id,
            'activo' => true,
        ]);
        $this->proceso->save();
        $this->gestor = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->responsable = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->area->supervisores()->attach([$this->gestor->id, $this->responsable->id]);
        $this->proceso->usuarios()->attach($this->gestor->id, ['activo' => true]);
        $this->proceso->usuarios()->attach($this->responsable->id, ['activo' => true]);
        $orden = Operacion::factory()->create(['area_id' => $this->area->id, 'proceso_id' => $this->proceso->id,
            'supervisor_id' => $this->gestor->id]);
        $this->proyecto = (new Proyecto)->forceFill([
            'codigo' => 'PRY-D06-01', 'token_envio' => (string) Str::uuid(), 'operacion_id' => $orden->id,
            'alcance' => 'Proyecto para contratación independiente', 'modalidad' => 'externa',
            'version' => 1, 'creado_por_id' => $this->gestor->id,
        ]);
        $this->proyecto->save();
    }

    private function designar(User $usuario, FacultadContractual $facultad): void
    {
        app(GestionarDesignacionContractual::class)->designar($this->admin, [
            'user_id' => $usuario->id, 'facultad' => $facultad->value, 'area_id' => $this->area->id,
            'proceso_id' => $this->proceso->id, 'vigente_desde' => now()->format('Y-m-d H:i:s'),
            'vigente_hasta' => now()->addDays(30)->format('Y-m-d H:i:s'),
            'motivo' => 'Designación contractual de prueba.']);
    }

    private function proveedor(): Proveedor
    {
        return app(GestionProveedores::class)->crear($this->gestor, [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'empresa', 'area_id' => $this->area->id,
            'proceso_id' => $this->proceso->id, 'razon_social' => 'Proveedor de prueba D06',
            'contacto_comercial' => 'Contacto de prueba', 'correo' => 'contrato@example.test',
            'telefono' => '0000-0000',
        ]);
    }

    public function test_designaciones_son_explicitas_revocables_y_no_habilitan_al_administrador(): void
    {
        $this->assertFalse(app(FacultadesContractuales::class)->tiene($this->gestor, $this->area->id,
            $this->proceso->id, FacultadContractual::Gestor));
        $this->designar($this->gestor, FacultadContractual::Gestor);
        $this->assertTrue(app(FacultadesContractuales::class)->tiene($this->gestor, $this->area->id,
            $this->proceso->id, FacultadContractual::Gestor));
        $this->assertFalse($this->admin->can('create', Proveedor::class));
        $designacion = DB::table('designaciones_contractuales')->first();
        app(GestionarDesignacionContractual::class)->revocar($this->admin,
            DesignacionContractual::findOrFail($designacion->id), 'Revocación justificada de prueba');
        $this->assertFalse(app(FacultadesContractuales::class)->tiene($this->gestor, $this->area->id,
            $this->proceso->id, FacultadContractual::Gestor));
        $this->assertSame(2, DB::table('eventos_designacion_contractual')->count());
    }

    public function test_designacion_vencida_y_proveedor_historico_no_crean_facultad_ni_homologacion(): void
    {
        $historico = (new Proveedor)->forceFill([
            'razon_social' => 'Proveedor histórico', 'razon_clave' => 'proveedor histórico',
            'contacto_comercial' => 'Contacto', 'correo' => 'historico@example.test',
            'telefono' => '0000-0000', 'token_envio' => (string) Str::uuid(),
            'creado_por_id' => $this->admin->id, 'activo' => true, 'version' => 1,
        ]);
        $historico->save();
        $this->assertNull($historico->tipo);
        $this->assertFalse(GestionHomologaciones::homologadoPara($historico, $this->area->id, $this->proceso->id));
        $this->assertSame(0, SolicitudHomologacion::query()->count());
        $this->designar($this->gestor, FacultadContractual::Gestor);
        $this->travel(31)->days();
        $this->assertFalse(app(FacultadesContractuales::class)->tiene($this->gestor, $this->area->id,
            $this->proceso->id, FacultadContractual::Gestor));
    }

    public function test_homologacion_exige_evidencia_y_decisor_independiente(): void
    {
        $this->designar($this->gestor, FacultadContractual::Gestor);
        $this->designar($this->responsable, FacultadContractual::Responsable);
        $proveedor = $this->proveedor();
        $this->assertFalse(GestionHomologaciones::homologadoPara($proveedor, $this->area->id, $this->proceso->id));
        $solicitud = app(GestionHomologaciones::class)->solicitar($this->gestor, $proveedor, [
            'token_envio' => (string) Str::uuid(), 'version' => $proveedor->version,
            'procesos' => [$this->proceso->id], 'motivo' => 'Expediente completo para este proceso.',
        ]);
        $this->expectException(ValidationException::class);
        app(GestionHomologaciones::class)->decidir($this->responsable, $solicitud, [
            'resultado' => 'aprobada', 'motivo' => 'Evidencia revisada y conforme.',
        ]);
    }

    public function test_rutas_contractuales_denegan_administrador_operador_auditor_y_supervisor_sin_designacion(): void
    {
        $datos = [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'empresa',
            'area_id' => $this->area->id, 'proceso_id' => $this->proceso->id,
            'razon_social' => 'Proveedor con alcance protegido', 'contacto_comercial' => 'Contacto',
            'correo' => 'proveedor@example.test', 'telefono' => '0000-0000',
        ];
        foreach ([$this->admin, $this->gestor, User::factory()->rol('operador')->create(),
            User::factory()->rol('auditor')->create()] as $actor) {
            $this->actingAs($actor)->post(route('proveedores.store'), $datos)->assertForbidden();
        }
        $this->assertSame(0, Proveedor::query()->count());
        $this->designar($this->gestor, FacultadContractual::Gestor);
        $proveedor = $this->proveedor();
        $ajeno = User::factory()->rol('supervisor')->create();
        $this->actingAs($ajeno)->get(route('proveedores.show', $proveedor))->assertForbidden();
        $this->post(route('proveedores.documentos.store', $proveedor), [])->assertForbidden();
        $this->assertSame(0, $proveedor->documentos()->count());
    }

    public function test_proveedor_documentado_se_homologa_y_su_version_actual_se_respeta(): void
    {
        $this->designar($this->gestor, FacultadContractual::Gestor);
        $this->designar($this->responsable, FacultadContractual::Responsable);
        $proveedor = $this->proveedor();
        $this->actingAs($this->gestor)->post(route('proveedores.documentos.store', $proveedor), [
            'token_envio' => (string) Str::uuid(), 'version' => $proveedor->version,
            'tipo' => 'Registro legal presentado', 'archivo' => UploadedFile::fake()->create('registro.pdf', 20, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $solicitud = app(GestionHomologaciones::class)->solicitar($this->gestor, $proveedor, [
            'token_envio' => (string) Str::uuid(), 'version' => $proveedor->version,
            'procesos' => [$this->proceso->id], 'motivo' => 'Se solicita aprobación del expediente.',
        ]);
        app(GestionHomologaciones::class)->decidir($this->responsable, $solicitud, [
            'resultado' => 'aprobada', 'motivo' => 'Documentación suficiente para el proceso.',
        ]);
        $this->assertTrue(GestionHomologaciones::homologadoPara($proveedor->fresh(), $this->area->id, $this->proceso->id));
        $this->assertSame(1, SolicitudHomologacion::query()->where('estado', 'aprobada')->count());
        $this->actingAs($this->gestor)->get(route('proveedores.index'))->assertOk();
        $this->get(route('proveedores.show', $proveedor))->assertOk();
        app(GestionProveedores::class)->actualizar($this->gestor, $proveedor, [
            'version' => $proveedor->version, 'motivo' => 'Cambio documentado del expediente',
            'tipo' => 'empresa', 'razon_social' => $proveedor->razon_social,
            'contacto_comercial' => 'Contacto actualizado', 'correo' => $proveedor->correo,
            'telefono' => $proveedor->telefono,
        ]);
        $this->assertFalse(GestionHomologaciones::homologadoPara($proveedor->fresh(), $this->area->id, $this->proceso->id));
    }

    public function test_formalizacion_rechaza_al_gestor_y_exige_documento_de_version_y_firmas(): void
    {
        $this->designar($this->gestor, FacultadContractual::Gestor);
        $this->designar($this->gestor, FacultadContractual::Responsable);
        $this->designar($this->responsable, FacultadContractual::Responsable);
        $proveedor = $this->proveedor();
        $contrato = app(GestionContratos::class)->crear($this->gestor, $this->proyecto, [
            'token_envio' => (string) Str::uuid(), 'referencia' => 'D06-1', 'objeto' => 'Servicio externo',
            'alcance' => 'Servicio de prueba', 'valor' => '100.00', 'moneda' => 'HNL',
            'fecha_inicio' => now()->subDay()->toDateString(), 'fecha_vencimiento' => now()->addDays(30)->toDateString(),
            'proveedor_ids' => [$proveedor->id], 'requiere_garantia' => false,
        ]);
        $this->assertSame(EstadoContrato::Borrador, $contrato->estado);
        try {
            app(GestionContratos::class)->cambiarEstado($this->gestor, $contrato, 1, EstadoContrato::Formalizado,
                'Decisión propia', now()->toDateString());
            $this->fail('El preparador no puede formalizar.');
        } catch (ValidationException) {
            $this->assertSame(EstadoContrato::Borrador, $contrato->fresh()->estado);
        }
        $this->expectException(ValidationException::class);
        app(GestionContratos::class)->cambiarEstado($this->responsable, $contrato, 1, EstadoContrato::Formalizado,
            'Sin firmas', now()->toDateString());
    }

    public function test_homologacion_multiarea_exige_designacion_independiente_para_cada_proceso(): void
    {
        $this->designar($this->gestor, FacultadContractual::Gestor);
        $this->designar($this->responsable, FacultadContractual::Responsable);
        $otraArea = Area::factory()->create();
        $otroProceso = (new Proceso)->forceFill([
            'codigo' => 'D06-02', 'nombre' => 'Otro proceso D06', 'area_id' => $otraArea->id, 'activo' => true,
        ]);
        $otroProceso->save();
        $otraArea->supervisores()->attach($this->responsable->id);
        $otroProceso->usuarios()->attach($this->responsable->id, ['activo' => true]);
        $proveedor = $this->proveedor();
        $this->actingAs($this->gestor)->post(route('proveedores.documentos.store', $proveedor), [
            'token_envio' => (string) Str::uuid(), 'version' => $proveedor->version,
            'tipo' => 'Registro presentado', 'archivo' => UploadedFile::fake()->create('registro.pdf', 20, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $solicitud = app(GestionHomologaciones::class)->solicitar($this->gestor, $proveedor, [
            'token_envio' => (string) Str::uuid(), 'version' => $proveedor->version,
            'procesos' => [$this->proceso->id, $otroProceso->id],
            'motivo' => 'Cobertura expresa de los dos procesos indicados.',
        ]);
        try {
            app(GestionHomologaciones::class)->decidir($this->responsable, $solicitud, [
                'resultado' => 'aprobada', 'motivo' => 'Revisión independiente de ambos procesos.',
            ]);
            $this->fail('No debe aprobarse un proceso sin designación.');
        } catch (ValidationException) {
            $this->assertSame('pendiente', $solicitud->fresh()->estado);
        }
        app(GestionarDesignacionContractual::class)->designar($this->admin, [
            'user_id' => $this->responsable->id, 'facultad' => FacultadContractual::Responsable->value,
            'area_id' => $otraArea->id, 'proceso_id' => $otroProceso->id,
            'vigente_desde' => now()->format('Y-m-d H:i:s'),
            'vigente_hasta' => now()->addDays(30)->format('Y-m-d H:i:s'),
            'motivo' => 'Responsabilidad expresa para el segundo proceso.',
        ]);
        app(GestionHomologaciones::class)->decidir($this->responsable, $solicitud, [
            'resultado' => 'aprobada', 'motivo' => 'Revisión independiente de ambos procesos.',
        ]);
        $this->assertTrue(GestionHomologaciones::homologadoPara($proveedor->fresh(), $this->area->id, $this->proceso->id));
        $this->assertTrue(GestionHomologaciones::homologadoPara($proveedor->fresh(), $otraArea->id, $otroProceso->id));
    }

    public function test_formalizacion_independiente_guarda_huella_y_no_duplica_decision(): void
    {
        $this->designar($this->gestor, FacultadContractual::Gestor);
        $this->designar($this->responsable, FacultadContractual::Responsable);
        $proveedor = $this->proveedor();
        $this->actingAs($this->gestor)->post(route('proveedores.documentos.store', $proveedor), [
            'token_envio' => (string) Str::uuid(), 'version' => 1,
            'tipo' => 'Registro legal', 'archivo' => UploadedFile::fake()->create('registro.pdf', 20, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $solicitud = app(GestionHomologaciones::class)->solicitar($this->gestor, $proveedor, [
            'token_envio' => (string) Str::uuid(), 'version' => 1, 'procesos' => [$this->proceso->id],
            'motivo' => 'Homologación para el proceso de prueba.',
        ]);
        app(GestionHomologaciones::class)->decidir($this->responsable, $solicitud, [
            'resultado' => 'aprobada', 'motivo' => 'La evidencia documental fue revisada.',
        ]);
        $contrato = app(GestionContratos::class)->crear($this->gestor, $this->proyecto, [
            'token_envio' => (string) Str::uuid(), 'referencia' => 'D06-2', 'objeto' => 'Servicio externo',
            'alcance' => 'Servicio de prueba', 'valor' => '100.00', 'moneda' => 'HNL',
            'fecha_inicio' => now()->subDay()->toDateString(), 'fecha_vencimiento' => now()->addDays(30)->toDateString(),
            'proveedor_ids' => [$proveedor->id], 'requiere_garantia' => false,
        ]);
        $this->actingAs($this->gestor)->post(route('contratos.documentos.store', $contrato), [
            'version' => 1, 'token_envio' => (string) Str::uuid(), 'tipo' => 'contrato',
            'archivo' => UploadedFile::fake()->create('contrato.pdf', 20, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $documento = DocumentoContrato::query()->where('contrato_id', $contrato->id)->sole();
        $resultado = app(GestionContratos::class)->cambiarEstado($this->responsable, $contrato, 1,
            EstadoContrato::Formalizado, 'Documento firmado revisado', now()->toDateString(), $documento->id,
            'Las dos partes figuran firmantes en el documento.', true);
        $this->assertSame(EstadoContrato::Formalizado, $resultado->estado);
        $verificacion = $contrato->verificacionesFirma()->sole();
        $this->assertSame(hash('sha256', Storage::disk('privado')->get($documento->ruta)), $verificacion->sha256);
        $this->assertSame($this->responsable->id, $verificacion->verificada_por_id);
        app(GestionContratos::class)->cambiarEstado($this->responsable, $contrato, 1,
            EstadoContrato::Formalizado, 'Documento firmado revisado', now()->toDateString(), $documento->id,
            'Las dos partes figuran firmantes en el documento.', true);
        $this->assertSame(1, $contrato->verificacionesFirma()->count());
        $adenda = app(GestionContratos::class)->actualizar($this->gestor, $contrato->fresh(), [
            'version' => 2, 'motivo' => 'Adenda documentada de alcance.',
            'referencia' => 'D06-2', 'objeto' => 'Servicio externo',
            'alcance' => 'Servicio ampliado por una adenda de prueba', 'valor' => '100.00', 'moneda' => 'HNL',
            'fecha_inicio' => now()->subDay()->toDateString(), 'fecha_vencimiento' => now()->addDays(30)->toDateString(),
            'proveedor_ids' => [$proveedor->id], 'requiere_garantia' => false,
        ]);
        $this->assertSame(EstadoContrato::Borrador, $adenda->estado);
        try {
            app(GestionContratos::class)->cambiarEstado($this->responsable, $adenda, 3,
                EstadoContrato::Formalizado, 'Adenda revisada de forma independiente', now()->toDateString(),
                $documento->id, 'Las firmas de la adenda fueron revisadas.', true);
            $this->fail('El documento de una versión anterior no formaliza la adenda.');
        } catch (ValidationException) {
            $this->assertSame(EstadoContrato::Borrador, $adenda->fresh()->estado);
        }
        $this->actingAs($this->gestor)->post(route('contratos.documentos.store', $adenda), [
            'version' => 3, 'token_envio' => (string) Str::uuid(), 'tipo' => 'contrato',
            'archivo' => UploadedFile::fake()->create('adenda.pdf', 20, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $documentoAdenda = $adenda->documentos()->where('version_contrato', 3)->sole();
        app(GestionContratos::class)->cambiarEstado($this->responsable, $adenda, 3,
            EstadoContrato::Formalizado, 'Adenda revisada de forma independiente', now()->toDateString(),
            $documentoAdenda->id, 'Las firmas de la adenda fueron revisadas.', true);
        $this->assertSame(2, $adenda->verificacionesFirma()->count());

        $conGarantia = app(GestionContratos::class)->crear($this->gestor, $this->proyecto, [
            'token_envio' => (string) Str::uuid(), 'referencia' => 'D06-GAR', 'objeto' => 'Servicio garantizado',
            'alcance' => 'Servicio de prueba con garantía', 'valor' => '100.00', 'moneda' => 'HNL',
            'fecha_inicio' => now()->subDay()->toDateString(), 'fecha_vencimiento' => now()->addDays(30)->toDateString(),
            'proveedor_ids' => [$proveedor->id], 'requiere_garantia' => true,
        ]);
        $this->actingAs($this->gestor)->post(route('contratos.documentos.store', $conGarantia), [
            'version' => 1, 'token_envio' => (string) Str::uuid(), 'tipo' => 'contrato',
            'archivo' => UploadedFile::fake()->create('contrato-garantizado.pdf', 20, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $documentoGarantizado = $conGarantia->documentos()->sole();
        try {
            app(GestionContratos::class)->cambiarEstado($this->responsable, $conGarantia, 1,
                EstadoContrato::Formalizado, 'Documento firmado revisado', now()->toDateString(),
                $documentoGarantizado->id, 'Las dos partes figuran firmantes en el documento.', true);
            $this->fail('Una garantía exigible y ausente debe bloquear la formalización.');
        } catch (ValidationException) {
            $this->assertSame(EstadoContrato::Borrador, $conGarantia->fresh()->estado);
            $this->assertSame(0, $conGarantia->verificacionesFirma()->count());
        }
        $this->actingAs($this->gestor)->post(route('contratos.garantias.store', $conGarantia), [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'Garantía documentada',
            'cobertura' => 'Cobertura de la versión contractual actual.',
            'fecha_inicio' => now()->subDay()->toDateString(),
            'fecha_vencimiento' => now()->addDays(30)->toDateString(),
        ])->assertSessionHasNoErrors();
        $garantia = $conGarantia->garantias()->sole();
        $this->post(route('contratos.garantias.documentos.store', [$conGarantia, $garantia]), [
            'token_envio' => (string) Str::uuid(), 'version' => 1,
            'archivo' => UploadedFile::fake()->create('garantia.pdf', 20, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        app(GestionContratos::class)->cambiarEstado($this->responsable, $conGarantia, 1,
            EstadoContrato::Formalizado, 'Documento firmado revisado', now()->toDateString(),
            $documentoGarantizado->id, 'La garantía y las firmas fueron revisadas.', true);
        $this->assertSame(EstadoContrato::Formalizado, $conGarantia->fresh()->estado);
    }
}
