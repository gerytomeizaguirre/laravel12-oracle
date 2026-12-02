<?php

namespace Tests\Feature\Proyectos;

use App\Actions\Proyectos\GestionarDesignacionContractual;
use App\Actions\Proyectos\GestionContratos;
use App\Actions\Proyectos\GestionHomologaciones;
use App\Enums\EstadoContrato;
use App\Enums\FacultadContractual;
use App\Enums\TipoProveedor;
use App\Models\Area;
use App\Models\DesignacionContractual;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\User;
use App\Models\VersionProveedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * B-31 (D-06 §2.3–2.4, A-06): tipo explícito del proveedor (persona individual o empresa). Reutiliza el circuito
 * D-06 existente (designación contractual, homologación, contrato y formalización) sin recrear el esquema.
 */
class TipoProveedorB31Test extends TestCase
{
    use ContratacionD06ParaPruebas, RefreshDatabase;

    private User $admin;

    private User $gestor;

    private User $responsable;

    private Area $area;

    private Proceso $proceso;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->proceso = (new Proceso)->forceFill(['codigo' => 'B31-01', 'nombre' => 'Proceso B-31', 'area_id' => $this->area->id, 'activo' => true]);
        $this->proceso->save();
        $this->gestor = User::factory()->rol('supervisor')->create(['name' => 'Gestora Contractual', 'area_id' => $this->area->id]);
        $this->responsable = User::factory()->rol('supervisor')->create(['name' => 'Responsable Contractual', 'area_id' => $this->area->id]);
        $this->designarContratoParaPrueba($this->admin, $this->gestor, $this->responsable, $this->area, $this->proceso);
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'persona', 'area_id' => $this->area->id, 'proceso_id' => $this->proceso->id,
            'razon_social' => 'María José Ávila Núñez', 'contacto_comercial' => 'María José Ávila', 'correo' => 'mjavila@ejemplo.test',
            'telefono' => '9999-0000',
        ];
    }

    private function alta(array $cambios = []): TestResponse
    {
        return $this->actingAs($this->gestor)->post(route('proveedores.store'), $this->datos($cambios));
    }

    private function historico(): Proveedor
    {
        $historico = (new Proveedor)->forceFill([
            'codigo' => 'PRV-HIST-1', 'razon_social' => 'Servicios Técnicos Históricos S. de R.L.', 'razon_clave' => 'servicios técnicos históricos s. de r.l.',
            'contacto_comercial' => 'Contacto', 'correo' => 'historico@ejemplo.test', 'telefono' => '0000-0000',
            'token_envio' => (string) Str::uuid(), 'creado_por_id' => $this->admin->id, 'activo' => true, 'version' => 1,
        ]);
        $historico->save();

        return $historico;
    }

    public function test_alta_de_persona_y_empresa_con_tipo_explicito_version_y_bitacora(): void
    {
        $this->alta()->assertSessionHasNoErrors()->assertRedirect();
        $this->alta(['tipo' => 'empresa', 'razon_social' => 'Constructora del Valle S. A.', 'correo' => 'valle@ejemplo.test'])->assertSessionHasNoErrors();
        [$persona, $empresa] = Proveedor::query()->orderBy('id')->get()->all();
        $this->assertSame([TipoProveedor::Persona, TipoProveedor::Empresa], [$persona->tipo, $empresa->tipo]);
        $this->assertSame(['persona', 'empresa'], [$persona->getRawOriginal('tipo'), $empresa->getRawOriginal('tipo')]);
        $this->assertSame('persona', VersionProveedor::query()->where('proveedor_id', $persona->id)->sole()->datos['tipo']);
        // Bitácora: el tipo es una clasificación; nombre, correo y teléfono de la persona no se copian.
        $evento = DB::table('eventos_auditoria')->where('entidad_tipo', 'proveedor')->where('entidad_id', $persona->id)->sole();
        $this->assertSame('persona', json_decode((string) $evento->valores, true)['tipo']);
        foreach (['Ávila', 'mjavila', '9999-0000'] as $dato) {
            $this->assertStringNotContainsString($dato, (string) $evento->valores.(string) $evento->campos);
        }
        $this->get(route('proveedores.show', $persona))->assertOk()->assertSee('data-tipo-proveedor="persona"', false)->assertSee('Persona individual');
        $this->get(route('proveedores.index'))->assertOk()->assertSeeInOrder(['Constructora del Valle S. A.', 'Empresa', 'María José Ávila Núñez', 'Persona individual']);
    }

    public function test_tipo_obligatorio_cerrado_y_nunca_deducido_de_la_razon_social(): void
    {
        $this->alta(['tipo' => ''])->assertSessionHasErrors(['tipo' => 'Indica si el proveedor es una persona individual o una empresa.']);
        $this->alta(['tipo' => 'sociedad'])->assertSessionHasErrors('tipo');
        $this->alta(['tipo' => 'PERSONA'])->assertSessionHasErrors('tipo');
        $this->assertSame(0, Proveedor::query()->count());
        // La razón social no determina el tipo: se guarda exactamente el elegido.
        $this->alta(['tipo' => 'persona', 'razon_social' => 'Ingeniería Integral S. A. de C. V.'])->assertSessionHasNoErrors();
        $this->alta(['tipo' => 'empresa', 'razon_social' => 'Juan Pérez', 'correo' => 'jp@ejemplo.test'])->assertSessionHasNoErrors();
        $this->assertSame(['persona', 'empresa'], Proveedor::query()->orderBy('id')->pluck('tipo')->map->value->all());
        // Formulario: sin valor preseleccionado en el alta.
        $this->actingAs($this->gestor)->get(route('proveedores.create'))->assertOk()
            ->assertSee('<option value="">Selecciona</option>', false)->assertSee('Razón social o nombre completo');
    }

    public function test_cambio_de_tipo_exige_motivo_crea_version_audita_y_reinicia_homologacion(): void
    {
        $proveedor = $this->proveedorContratacionParaPrueba($this->admin, $this->gestor, $this->responsable, $this->area, $this->proceso, 'Taller Eléctrico Ríos');
        $this->assertSame(TipoProveedor::Empresa, $proveedor->tipo);
        $this->assertTrue(GestionHomologaciones::homologadoPara($proveedor->fresh(), $this->area->id, $this->proceso->id));
        $base = ['version' => $proveedor->version, 'razon_social' => 'Taller Eléctrico Ríos', 'contacto_comercial' => 'Oficina comercial',
            'correo' => 'contacto@ejemplo.test', 'telefono' => '2222-2222'];
        $this->actingAs($this->gestor)->put(route('proveedores.update', $proveedor), $base + ['tipo' => 'persona'])->assertSessionHasErrors('motivo');
        $this->actingAs($this->gestor)->put(route('proveedores.update', $proveedor), $base + ['tipo' => 'persona', 'motivo' => 'Se acreditó que es un profesional individual.'])
            ->assertSessionHasNoErrors();
        $proveedor = $proveedor->fresh();
        $this->assertSame([TipoProveedor::Persona, 2], [$proveedor->tipo, $proveedor->version]);
        $this->assertSame(['empresa', 'persona'], VersionProveedor::query()->where('proveedor_id', $proveedor->id)->orderBy('version')->get()->map(fn ($v) => $v->datos['tipo'])->all());
        $evento = DB::table('eventos_auditoria')->where('accion', 'proveedor.actualizado')->sole();
        $this->assertSame(['tipo'], json_decode((string) $evento->campos, true));
        $this->assertSame(['antes' => 'empresa', 'despues' => 'persona'], json_decode((string) $evento->valores, true)['tipo']);
        // La homologación es de la versión anterior: el cambio de tipo exige revisarla de nuevo.
        $this->assertFalse(GestionHomologaciones::homologadoPara($proveedor, $this->area->id, $this->proceso->id));
        // Sin cambios: no hay versión ni evento nuevo.
        $this->actingAs($this->gestor)->put(route('proveedores.update', $proveedor), ['version' => 2, 'tipo' => 'persona', 'motivo' => 'Revisión sin cambios.'] + $base)
            ->assertSessionHasNoErrors();
        $this->assertSame([2, 1], [$proveedor->fresh()->version, DB::table('eventos_auditoria')->where('accion', 'proveedor.actualizado')->count()]);
        // Versión desactualizada: no se pisa el tipo vigente.
        $this->actingAs($this->gestor)->put(route('proveedores.update', $proveedor), ['version' => 1, 'tipo' => 'empresa', 'motivo' => 'Edición con datos viejos.'] + $base)
            ->assertSessionHasErrors('version');
        $this->assertSame(TipoProveedor::Persona, $proveedor->fresh()->tipo);
    }

    public function test_persona_individual_recorre_homologacion_contrato_y_formalizacion(): void
    {
        $this->alta()->assertSessionHasNoErrors();
        $persona = Proveedor::query()->sole();
        $this->actingAs($this->gestor)->post(route('proveedores.documentos.store', $persona), [
            'version' => $persona->version, 'token_envio' => (string) Str::uuid(), 'tipo' => 'Documento de identidad y RTN',
            'archivo' => UploadedFile::fake()->create('identidad.pdf', 20, 'application/pdf')])->assertSessionHasNoErrors();
        $solicitud = app(GestionHomologaciones::class)->solicitar($this->gestor, $persona, ['version' => $persona->version,
            'token_envio' => (string) Str::uuid(), 'procesos' => [$this->proceso->id], 'motivo' => 'Homologación del profesional para el proceso.']);
        app(GestionHomologaciones::class)->decidir($this->responsable, $solicitud, ['resultado' => 'aprobada', 'motivo' => 'Identidad y registro verificados.']);
        $contrato = app(GestionContratos::class)->crear($this->gestor, $this->proyecto(), [
            'token_envio' => (string) Str::uuid(), 'referencia' => 'B31-PER-1', 'objeto' => 'Consultoría eléctrica',
            'alcance' => 'Diagnóstico de tableros', 'valor' => '1500.00', 'moneda' => 'HNL',
            'fecha_inicio' => now()->subDay()->toDateString(), 'fecha_vencimiento' => now()->addDays(60)->toDateString(),
            'proveedor_ids' => [$persona->id], 'requiere_garantia' => false]);
        $formalizado = $this->formalizarContratoParaPrueba($this->gestor, $this->responsable, $contrato, now()->toDateTimeString());
        $this->assertSame(EstadoContrato::Formalizado, $formalizado->estado);
        $this->actingAs($this->gestor)->get(route('contratos.show', $contrato))->assertOk()->assertSee('María José Ávila Núñez')->assertSee('Persona individual');
    }

    public function test_historico_sin_tipo_se_conserva_sin_deducirlo_ni_habilitar_actos(): void
    {
        $historico = $this->historico();
        $this->assertNull($historico->fresh()->tipo);
        // B-23 (Ronda 1): el Administrador ya no consulta la ficha; solo lo ve en la lista de pendientes de alcance (B-31).
        $this->actingAs($this->admin)->get(route('proveedores.show', $historico))->assertForbidden();
        $this->actingAs($this->admin)->get(route('proveedores.index'))->assertOk()->assertSee('PRV-HIST-1')
            ->assertSee(route('proveedores.alcance.edit', $historico), false)->assertDontSee('historico@ejemplo.test');
        // Sin alcance D-06, nadie lo edita para asignarle un tipo (pendiente de decisión institucional).
        foreach ([$this->gestor, $this->responsable, $this->admin] as $actor) {
            $this->actingAs($actor)->put(route('proveedores.update', $historico), ['version' => 1, 'tipo' => 'empresa', 'motivo' => 'Asignación de tipo.',
                'razon_social' => $historico->razon_social, 'contacto_comercial' => 'Contacto', 'correo' => 'historico@ejemplo.test', 'telefono' => '0000-0000'])
                ->assertForbidden();
        }
        $this->assertSame([null, 1, 0], [$historico->fresh()->getRawOriginal('tipo'), $historico->fresh()->version, VersionProveedor::query()->count()]);
        // Puede figurar en un borrador, pero sin homologación no se formaliza: no gana facultades por carecer de tipo.
        $this->assertFalse(GestionHomologaciones::homologadoPara($historico, $this->area->id, $this->proceso->id));
        $contrato = app(GestionContratos::class)->crear($this->gestor, $this->proyecto(), [
            'token_envio' => (string) Str::uuid(), 'referencia' => 'B31-HIS-1', 'objeto' => 'Servicio heredado', 'alcance' => 'Servicio',
            'valor' => '100.00', 'moneda' => 'HNL', 'fecha_inicio' => now()->subDay()->toDateString(),
            'fecha_vencimiento' => now()->addDays(30)->toDateString(), 'proveedor_ids' => [$historico->id], 'requiere_garantia' => false]);
        try {
            $this->formalizarContratoParaPrueba($this->gestor, $this->responsable, $contrato, now()->toDateTimeString());
            $this->fail('Un contrato con una parte no homologada no se formaliza.');
        } catch (ValidationException) {
            $this->assertSame(EstadoContrato::Borrador, $contrato->fresh()->estado);
        }
        $this->assertNull($historico->fresh()->getRawOriginal('tipo'));
    }

    public function test_alta_denegada_sin_designacion_y_ficha_ajena_protegida(): void
    {
        foreach ([$this->admin, User::factory()->rol('auditor')->create(), User::factory()->rol('operador')->create(['area_id' => $this->area->id]),
            User::factory()->rol('supervisor')->create(['area_id' => $this->area->id])] as $actor) {
            $this->actingAs($actor)->post(route('proveedores.store'), $this->datos())->assertForbidden();
        }
        $this->assertSame(0, Proveedor::query()->count());
        $this->alta()->assertSessionHasNoErrors();
        $persona = Proveedor::query()->sole();
        // Supervisor de otra área que conoce el id: no consulta ni edita la ficha de la persona.
        $otraArea = Area::factory()->create();
        $ajeno = User::factory()->rol('supervisor')->create(['area_id' => $otraArea->id]);
        $otraArea->supervisores()->attach($ajeno->id);
        $this->actingAs($ajeno)->get(route('proveedores.show', $persona))->assertForbidden();
        $this->actingAs($ajeno)->get(route('proveedores.edit', $persona))->assertForbidden();
        // Revocada la designación, el gestor ya no cambia el tipo.
        DB::table('designaciones_contractuales')->where('user_id', $this->gestor->id)->get()->each(fn ($d) => app(GestionarDesignacionContractual::class)
            ->revocar($this->admin, DesignacionContractual::findOrFail($d->id), 'Revocación documentada de la designación.'));
        $this->actingAs($this->gestor)->put(route('proveedores.update', $persona), ['version' => 1, 'tipo' => 'empresa', 'motivo' => 'Cambio tras revocación.',
            'razon_social' => $persona->razon_social, 'contacto_comercial' => 'María José Ávila', 'correo' => 'mjavila@ejemplo.test', 'telefono' => '9999-0000'])
            ->assertForbidden();
        $this->assertSame(TipoProveedor::Persona, $persona->fresh()->tipo);
        $this->assertFalse($this->admin->can('create', Proveedor::class));
        $this->assertSame(FacultadContractual::Gestor->value, DB::table('designaciones_contractuales')->where('user_id', $this->gestor->id)->value('facultad'));
    }

    private function proyecto(): Proyecto
    {
        $orden = Operacion::factory()->create(['area_id' => $this->area->id, 'proceso_id' => $this->proceso->id, 'supervisor_id' => $this->gestor->id]);
        $proyecto = (new Proyecto)->forceFill([
            'codigo' => 'PRY-B31-'.Str::random(4), 'token_envio' => (string) Str::uuid(), 'operacion_id' => $orden->id,
            'alcance' => 'Proyecto para proveedores B-31', 'modalidad' => 'externa', 'version' => 1, 'creado_por_id' => $this->gestor->id,
        ]);
        $proyecto->save();

        return $proyecto;
    }
}
