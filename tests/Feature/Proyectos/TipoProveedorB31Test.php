<?php

namespace Tests\Feature\Proyectos;

use App\Enums\TipoProveedor;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\VersionProveedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Versión reducida: proveedores y contratistas son un registro simple y común, sin homologación ni alcance por área o
 * proceso. Conserva el tipo explícito (B-31: persona individual o empresa), las versiones y la bitácora.
 */
class TipoProveedorB31Test extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private User $admin;

    private User $gestor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->admin = User::factory()->administrador()->create();
        $this->gestor = $this->crearSupervisor(['name' => 'Gestora de Proveedores']);
        $this->crearInfraestructura($this->gestor);
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'persona',
            'razon_social' => 'María José Ávila Núñez', 'contacto_comercial' => 'María José Ávila', 'correo' => 'mjavila@ejemplo.test',
            'telefono' => '9999-0000',
        ];
    }

    private function alta(array $cambios = []): TestResponse
    {
        return $this->actingAs($this->gestor)->post(route('proveedores.store'), $this->datos($cambios));
    }

    public function test_alta_de_persona_y_empresa_con_tipo_explicito_version_y_bitacora(): void
    {
        $this->alta()->assertSessionHasNoErrors()->assertRedirect();
        $this->alta(['tipo' => 'empresa', 'razon_social' => 'Constructora del Valle S. A.', 'correo' => 'valle@ejemplo.test'])->assertSessionHasNoErrors();
        [$persona, $empresa] = Proveedor::query()->orderBy('id')->get()->all();
        $this->assertSame([TipoProveedor::Persona, TipoProveedor::Empresa], [$persona->tipo, $empresa->tipo]);
        $this->assertSame('persona', VersionProveedor::query()->where('proveedor_id', $persona->id)->sole()->datos['tipo']);
        // Bitácora: el tipo es una clasificación; nombre, correo y teléfono de la persona no se copian.
        $evento = DB::table('eventos_auditoria')->where('entidad_tipo', 'proveedor')->where('entidad_id', $persona->id)->sole();
        $this->assertSame('persona', json_decode((string) $evento->valores, true)['tipo']);
        foreach (['Ávila', 'mjavila', '9999-0000'] as $dato) {
            $this->assertStringNotContainsString($dato, (string) $evento->valores.(string) $evento->campos);
        }
        $this->get(route('proveedores.show', $persona))->assertOk()->assertSee('data-tipo-proveedor="persona"', false)
            ->assertSee('Persona individual')->assertDontSee('Homologación');
        $this->get(route('proveedores.index'))->assertOk()->assertSeeInOrder(['Constructora del Valle S. A.', 'Empresa', 'María José Ávila Núñez', 'Persona individual']);
    }

    public function test_tipo_obligatorio_cerrado_y_sin_area_ni_proceso(): void
    {
        $this->alta(['tipo' => ''])->assertSessionHasErrors(['tipo' => 'Indica si el proveedor es una persona individual o una empresa.']);
        $this->alta(['tipo' => 'sociedad'])->assertSessionHasErrors('tipo');
        $this->alta(['area_id' => 1])->assertSessionHasErrors('area_id');
        $this->alta(['proceso_id' => 1])->assertSessionHasErrors('proceso_id');
        $this->assertSame(0, Proveedor::query()->count());
        $this->alta(['tipo' => 'persona', 'razon_social' => 'Ingeniería Integral S. A. de C. V.'])->assertSessionHasNoErrors();
        $this->assertSame(['persona'], Proveedor::query()->pluck('tipo')->map->value->all());
        $this->actingAs($this->gestor)->get(route('proveedores.create'))->assertOk()
            ->assertSee('<option value="">Selecciona</option>', false)->assertDontSee('name="area_id"', false)->assertDontSee('name="proceso_id"', false);
    }

    public function test_cambio_de_tipo_exige_motivo_crea_version_y_audita(): void
    {
        $this->alta(['tipo' => 'empresa', 'razon_social' => 'Taller Eléctrico Ríos'])->assertSessionHasNoErrors();
        $proveedor = Proveedor::query()->sole();
        $base = ['version' => 1, 'razon_social' => 'Taller Eléctrico Ríos', 'contacto_comercial' => 'María José Ávila',
            'correo' => 'mjavila@ejemplo.test', 'telefono' => '9999-0000'];
        $this->actingAs($this->gestor)->put(route('proveedores.update', $proveedor), $base + ['tipo' => 'persona'])->assertSessionHasErrors('motivo');
        $this->actingAs($this->gestor)->put(route('proveedores.update', $proveedor), $base + ['tipo' => 'persona', 'motivo' => 'Se acreditó que es un profesional individual.'])
            ->assertSessionHasNoErrors();
        $proveedor = $proveedor->fresh();
        $this->assertSame([TipoProveedor::Persona, 2], [$proveedor->tipo, $proveedor->version]);
        $evento = DB::table('eventos_auditoria')->where('accion', 'proveedor.actualizado')->sole();
        $this->assertSame(['antes' => 'empresa', 'despues' => 'persona'], json_decode((string) $evento->valores, true)['tipo']);
        // Versión desactualizada: no se pisa el tipo vigente.
        $this->actingAs($this->gestor)->put(route('proveedores.update', $proveedor), ['version' => 1, 'tipo' => 'empresa', 'motivo' => 'Edición con datos viejos.'] + $base)
            ->assertSessionHasErrors('version');
        $this->assertSame(TipoProveedor::Persona, $proveedor->fresh()->tipo);
    }

    public function test_evidencia_privada_la_ven_supervisores_y_auditor(): void
    {
        $this->alta()->assertSessionHasNoErrors();
        $persona = Proveedor::query()->sole();
        $this->actingAs($this->gestor)->post(route('proveedores.documentos.store', $persona), [
            'version' => $persona->version, 'token_envio' => (string) Str::uuid(), 'tipo' => 'Documento de identidad y RTN',
            'archivo' => UploadedFile::fake()->create('identidad.pdf', 20, 'application/pdf')])->assertSessionHasNoErrors();
        $documento = $persona->documentos()->sole();
        foreach ([User::factory()->rol('auditor')->create(), $this->crearSupervisor()] as $lector) {
            $this->actingAs($lector)->get(route('proveedores.show', $persona))->assertOk()->assertSee('Documento de identidad y RTN');
            $this->actingAs($lector)->get(route('proveedores.documentos.descargar', [$persona, $documento]))->assertOk();
        }
    }

    public function test_registro_reservado_a_supervisores_con_infraestructura(): void
    {
        $sinInfraestructura = $this->crearSupervisor();
        $financiero = $this->crearSupervisor(['supervisor_financiero' => true]);
        $this->crearInfraestructura($financiero);
        $operador = $this->crearOperador($this->crearInfraestructura());
        foreach ([$this->admin, User::factory()->rol('auditor')->create(), $operador, $sinInfraestructura, $financiero] as $actor) {
            $this->actingAs($actor)->post(route('proveedores.store'), $this->datos())->assertForbidden();
        }
        $this->assertSame(0, Proveedor::query()->count());
        $this->alta()->assertSessionHasNoErrors();
        $persona = Proveedor::query()->sole();
        // B-23: el Administrador no consulta la ficha; el Operador no consulta proveedores.
        $this->actingAs($this->admin)->get(route('proveedores.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('proveedores.show', $persona))->assertForbidden();
        $this->actingAs($operador)->get(route('proveedores.show', $persona))->assertForbidden();
        // Un Supervisor sin infraestructura a cargo la consulta, pero no la edita.
        $this->actingAs($sinInfraestructura)->get(route('proveedores.show', $persona))->assertOk();
        $this->actingAs($sinInfraestructura)->get(route('proveedores.edit', $persona))->assertForbidden();
    }
}
