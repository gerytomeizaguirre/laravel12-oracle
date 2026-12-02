<?php

namespace Tests\Feature\Proyectos;

use App\Actions\Proyectos\GestionContratos;
use App\Actions\Proyectos\GestionHomologaciones;
use App\Actions\Proyectos\RegularizarAlcanceProveedor;
use App\Enums\EstadoContrato;
use App\Enums\TipoProveedor;
use App\Models\Area;
use App\Models\DocumentoProveedor;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\User;
use App\Models\VersionProveedor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Ronda 1, bloque C — B-31 opción B y B-09/DOC-02. Paso administrativo: el Administrador asigna solo área y proceso a
 * un proveedor histórico sin alcance completo, con motivo, versión N+1 y bitácora antes/después. Paso contractual: el
 * Gestor del alcance fija el tipo con el mecanismo versionado vigente y la homologación debe hacerse de nuevo.
 */
class RegularizacionAlcanceProveedorB31Test extends TestCase
{
    use ContratacionD06ParaPruebas, RefreshDatabase;

    private User $admin;

    private User $gestor;

    private User $responsable;

    private Area $area;

    private Area $otraArea;

    private Proceso $proceso;

    private Proceso $ajeno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->otraArea = Area::factory()->create();
        $this->proceso = (new Proceso)->forceFill(['codigo' => 'B31-01', 'nombre' => 'Proceso B-31', 'area_id' => $this->area->id, 'activo' => true]);
        $this->proceso->save();
        $this->ajeno = (new Proceso)->forceFill(['codigo' => 'B31-02', 'nombre' => 'Proceso ajeno', 'area_id' => $this->otraArea->id, 'activo' => true]);
        $this->ajeno->save();
        $this->gestor = User::factory()->rol('supervisor')->create(['name' => 'Gestora Contractual', 'area_id' => $this->area->id]);
        $this->responsable = User::factory()->rol('supervisor')->create(['name' => 'Responsable Contractual', 'area_id' => $this->area->id]);
        $this->designarContratoParaPrueba($this->admin, $this->gestor, $this->responsable, $this->area, $this->proceso);
    }

    private function historico(array $atributos = []): Proveedor
    {
        $historico = (new Proveedor)->forceFill($atributos + [
            'codigo' => 'PRV-HIST-1', 'razon_social' => 'Servicios Históricos S. de R.L.', 'razon_clave' => 'servicios históricos s. de r.l.',
            'contacto_comercial' => 'Contacto Privado', 'correo' => 'historico@ejemplo.test', 'telefono' => '0000-0000',
            'token_envio' => (string) Str::uuid(), 'creado_por_id' => $this->admin->id, 'activo' => true, 'version' => 1,
        ]);
        $historico->save();

        return $historico;
    }

    private function datos(Proveedor $proveedor, array $cambios = []): array
    {
        return $cambios + ['area_id' => $this->area->id, 'proceso_id' => $this->proceso->id, 'version' => $proveedor->fresh()->version,
            'motivo' => 'Alcance confirmado con el expediente de compras de 2025.'];
    }

    private function regularizar(User $actor, Proveedor $proveedor, array $cambios = [])
    {
        return $this->actingAs($actor)->patch(route('proveedores.alcance.update', $proveedor), $this->datos($proveedor, $cambios));
    }

    private function eventos(): int
    {
        return DB::table('eventos_auditoria')->where('accion', 'proveedor.alcance_regularizado')->count();
    }

    public function test_administrador_asigna_area_y_proceso_con_motivo_version_y_bitacora_sin_tocar_nada_mas(): void
    {
        $historico = $this->historico();
        $antes = collect($historico->fresh()->getAttributes())->except(['area_id', 'proceso_id', 'version', 'updated_at'])->all();
        $this->actingAs($this->admin)->get(route('proveedores.alcance.edit', $historico))->assertOk()
            ->assertSee('PRV-HIST-1')->assertSee('Servicios Históricos')->assertSee('Sin área')
            ->assertDontSee('historico@ejemplo.test')->assertDontSee('Contacto Privado')->assertDontSee('0000-0000');

        $this->regularizar($this->admin, $historico)->assertSessionHasNoErrors()->assertRedirect(route('proveedores.index'));
        $fresco = $historico->fresh();
        $this->assertSame([$this->area->id, $this->proceso->id, 2], [(int) $fresco->area_id, (int) $fresco->proceso_id, $fresco->version]);
        $this->assertSame($antes, collect($fresco->getAttributes())->except(['area_id', 'proceso_id', 'version', 'updated_at'])->all());
        $this->assertNull($fresco->getRawOriginal('tipo'));

        $version = VersionProveedor::query()->where('proveedor_id', $historico->id)->sole();
        $this->assertSame([2, 'Alcance confirmado con el expediente de compras de 2025.', $this->admin->id, null],
            [$version->version, $version->motivo, (int) $version->registrada_por_id, $version->datos['tipo']]);
        $evento = DB::table('eventos_auditoria')->where('accion', 'proveedor.alcance_regularizado')->sole();
        $this->assertSame([$this->admin->id, 'proveedor', $historico->id], [(int) $evento->actor_id, $evento->entidad_tipo, (int) $evento->entidad_id]);
        $this->assertSame(['area_id', 'proceso_id'], json_decode((string) $evento->campos, true));
        $valores = json_decode((string) $evento->valores, true);
        $this->assertSame(['antes' => null, 'despues' => $this->area->id], $valores['area_id']);
        $this->assertSame(['antes' => null, 'despues' => $this->proceso->id], $valores['proceso_id']);
        foreach (['historico@ejemplo.test', 'Contacto Privado', 'expediente de compras'] as $dato) {
            $this->assertStringNotContainsString($dato, (string) $evento->valores);
        }
        // Sale de la lista de pendientes y el Administrador sigue sin la ficha ni facultades contractuales.
        // (La primera consulta tras la redirección consume el aviso flash, que menciona el código.)
        $this->actingAs($this->admin)->get(route('proveedores.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('proveedores.index'))->assertDontSee('PRV-HIST-1');
        $this->actingAs($this->admin)->get(route('proveedores.show', $historico))->assertForbidden();
        $this->assertFalse($this->admin->can('update', $fresco));
        $this->assertFalse($this->admin->can('solicitarHomologacion', $fresco));
        $this->assertFalse($this->admin->can('decidirHomologacion', $fresco));
    }

    public function test_campos_no_autorizados_motivo_y_area_proceso_incompatibles_se_rechazan(): void
    {
        $historico = $this->historico();
        foreach ([['tipo' => 'empresa'], ['estado' => 'homologado'], ['homologacion' => 'aprobada'], ['activo' => '0'],
            ['razon_social' => 'Otra razón'], ['correo' => 'x@ejemplo.test'], ['creado_por_id' => $this->gestor->id]] as $campo) {
            $this->regularizar($this->admin, $historico, $campo)->assertSessionHasErrors(array_key_first($campo));
        }
        $this->regularizar($this->admin, $historico, ['motivo' => ''])->assertSessionHasErrors('motivo');
        $this->regularizar($this->admin, $historico, ['motivo' => 'corto'])->assertSessionHasErrors('motivo');
        // Proceso de otra área, inexistente o manipulado; área inexistente.
        $this->regularizar($this->admin, $historico, ['proceso_id' => $this->ajeno->id])->assertSessionHasErrors('proceso_id');
        $this->regularizar($this->admin, $historico, ['proceso_id' => 999999])->assertSessionHasErrors('proceso_id');
        $this->regularizar($this->admin, $historico, ['area_id' => 999999])->assertSessionHasErrors('area_id');
        $this->regularizar($this->admin, $historico, ['proceso_id' => 'abc'])->assertSessionHasErrors('proceso_id');
        $this->proceso->forceFill(['activo' => false])->save();
        $this->regularizar($this->admin, $historico)->assertSessionHasErrors('proceso_id');
        $this->assertSame([null, null, 1, 0, 0], [$historico->fresh()->area_id, $historico->fresh()->proceso_id, $historico->fresh()->version,
            VersionProveedor::query()->count(), $this->eventos()]);
        // ID de proveedor inexistente.
        $this->actingAs($this->admin)->patch('/proveedores/999999/alcance', $this->datos($historico))->assertNotFound();
    }

    public function test_un_proveedor_regularizado_no_se_reasigna_y_la_repeticion_es_idempotente(): void
    {
        $historico = $this->historico();
        $datos = $this->datos($historico);
        $this->actingAs($this->admin)->patch(route('proveedores.alcance.update', $historico), $datos)->assertSessionHasNoErrors();
        // Doble envío del mismo formulario: sin versión ni evento nuevos.
        $this->actingAs($this->admin)->patch(route('proveedores.alcance.update', $historico), $datos)->assertSessionHasNoErrors();
        $this->assertSame([2, 1, 1], [$historico->fresh()->version, VersionProveedor::query()->count(), $this->eventos()]);
        // Cambiar libremente el alcance de un regularizado: rechazado, sin efectos.
        $otro = (new Proceso)->forceFill(['codigo' => 'B31-03', 'nombre' => 'Otro proceso', 'area_id' => $this->area->id, 'activo' => true]);
        $otro->save();
        $this->regularizar($this->admin, $historico, ['proceso_id' => $otro->id])->assertForbidden();
        $this->actingAs($this->admin)->get(route('proveedores.alcance.edit', $historico))->assertForbidden();
        $this->assertSame([$this->proceso->id, 2], [(int) $historico->fresh()->proceso_id, $historico->fresh()->version]);
        // Un proveedor creado con alcance D-06 tampoco es elegible.
        $vigente = $this->proveedorContratacionParaPrueba($this->admin, $this->gestor, $this->responsable, $this->area, $this->proceso, 'Taller Vigente');
        $this->regularizar($this->admin, $vigente, ['proceso_id' => $otro->id])->assertForbidden();
        $this->assertSame($this->proceso->id, (int) $vigente->fresh()->proceso_id);
    }

    public function test_alcance_parcial_conserva_el_dato_registrado_y_solo_completa_el_que_falta(): void
    {
        $parcial = $this->historico(['area_id' => $this->area->id]);
        $this->regularizar($this->admin, $parcial, ['area_id' => $this->otraArea->id, 'proceso_id' => $this->ajeno->id])->assertSessionHasErrors('area_id');
        $this->assertSame([$this->area->id, null], [(int) $parcial->fresh()->area_id, $parcial->fresh()->proceso_id]);
        $this->regularizar($this->admin, $parcial)->assertSessionHasNoErrors();
        $evento = DB::table('eventos_auditoria')->where('accion', 'proveedor.alcance_regularizado')->sole();
        $this->assertSame(['proceso_id'], json_decode((string) $evento->campos, true));
        $this->assertSame(['antes' => $this->area->id, 'despues' => $this->area->id], json_decode((string) $evento->valores, true)['area_id']);
    }

    public function test_concurrencia_formulario_obsoleto_y_carrera_entre_administradores(): void
    {
        $historico = $this->historico();
        $segundo = User::factory()->administrador()->create();
        $leido = $this->datos($historico);
        $otro = (new Proceso)->forceFill(['codigo' => 'B31-04', 'nombre' => 'Proceso alterno', 'area_id' => $this->area->id, 'activo' => true]);
        $otro->save();
        // Dos administradores con el mismo formulario: el primero gana; el segundo, con otro proceso, se rechaza.
        $this->actingAs($this->admin)->patch(route('proveedores.alcance.update', $historico), $leido)->assertSessionHasNoErrors();
        $this->actingAs($segundo)->patch(route('proveedores.alcance.update', $historico), ['proceso_id' => $otro->id] + $leido)->assertForbidden();
        // Con el mismo alcance, la carrera no duplica efectos.
        $this->actingAs($segundo)->patch(route('proveedores.alcance.update', $historico), $leido)->assertSessionHasNoErrors();
        $this->assertSame([$this->proceso->id, 2, 1, 1], [(int) $historico->fresh()->proceso_id, $historico->fresh()->version,
            VersionProveedor::query()->count(), $this->eventos()]);

        // Versión desactualizada en un proveedor parcial todavía pendiente: rechazada.
        $parcial = $this->historico(['codigo' => 'PRV-HIST-2', 'razon_social' => 'Parcial S. A.', 'razon_clave' => 'parcial s. a.', 'area_id' => $this->area->id]);
        $parcial->forceFill(['version' => 3])->save();
        $this->regularizar($this->admin, $parcial, ['version' => 2])->assertSessionHasErrors('version');
        $this->assertNull($parcial->fresh()->proceso_id);
    }

    public function test_otros_roles_no_usan_el_acto_y_el_administrador_no_obtiene_documentos(): void
    {
        $historico = $this->historico();
        $auditor = User::factory()->rol('auditor')->create();
        $operador = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $supervisor = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->area->supervisores()->attach($supervisor->id);
        foreach ([$this->gestor, $this->responsable, $supervisor, $auditor, $operador] as $actor) {
            $this->actingAs($actor)->get(route('proveedores.alcance.edit', $historico))->assertForbidden();
            $this->regularizar($actor, $historico)->assertForbidden();
            $this->assertThrows(fn () => app(RegularizarAlcanceProveedor::class)->ejecutar($actor, $historico, $this->datos($historico)), AuthorizationException::class);
        }
        // Administrador desactivado: tampoco.
        $inactivo = User::factory()->administrador()->create(['activo' => false]);
        $this->assertThrows(fn () => app(RegularizarAlcanceProveedor::class)->ejecutar($inactivo, $historico, $this->datos($historico)), AuthorizationException::class);
        $this->assertSame([null, 0], [$historico->fresh()->area_id, $this->eventos()]);

        // Documentos del proveedor (contractual-económicos): el Administrador no los descarga, ni antes ni después.
        $this->regularizar($this->admin, $historico)->assertSessionHasNoErrors();
        $this->actingAs($this->gestor)->post(route('proveedores.documentos.store', $historico), ['version' => $historico->fresh()->version,
            'token_envio' => (string) Str::uuid(), 'tipo' => 'Escritura de constitución',
            'archivo' => UploadedFile::fake()->create('escritura.pdf', 20, 'application/pdf')])->assertSessionHasNoErrors();
        $documento = DocumentoProveedor::query()->sole();
        $this->actingAs($this->admin)->get(route('proveedores.documentos.descargar', [$historico, $documento]))->assertForbidden();
        $this->assertSame(0, DB::table('eventos_auditoria')->where('actor_id', $this->admin->id)->where('accion', 'like', '%descarga%')->count());
        // El Administrador tampoco homologa.
        $this->actingAs($this->admin)->post(route('proveedores.homologaciones.solicitar', $historico), ['version' => $historico->fresh()->version,
            'token_envio' => (string) Str::uuid(), 'procesos' => [$this->proceso->id], 'motivo' => 'Intento del administrador.'])->assertForbidden();
        $this->assertSame(0, DB::table('solicitudes_homologacion')->count());
    }

    public function test_gestor_completa_el_tipo_despues_con_version_rehomologa_y_sin_homologacion_no_formaliza(): void
    {
        $historico = $this->historico();
        // Antes de regularizar, el Gestor no puede fijar el tipo.
        $base = ['razon_social' => $historico->razon_social, 'contacto_comercial' => 'Contacto Privado', 'correo' => 'historico@ejemplo.test', 'telefono' => '0000-0000'];
        $this->actingAs($this->gestor)->put(route('proveedores.update', $historico), $base + ['version' => 1, 'tipo' => 'empresa', 'motivo' => 'Asignación de tipo.'])
            ->assertForbidden();
        $this->regularizar($this->admin, $historico)->assertSessionHasNoErrors();

        // Gestor ajeno (otra área, sin designación) no completa el tipo.
        $ajeno = User::factory()->rol('supervisor')->create(['area_id' => $this->otraArea->id]);
        $this->otraArea->supervisores()->attach($ajeno->id);
        $this->actingAs($ajeno)->put(route('proveedores.update', $historico), $base + ['version' => 2, 'tipo' => 'empresa', 'motivo' => 'Intento ajeno.'])
            ->assertForbidden();

        // El Gestor del alcance fija el tipo con motivo: versión 3 y bitácora del tipo.
        $this->actingAs($this->gestor)->put(route('proveedores.update', $historico), $base + ['version' => 2, 'tipo' => 'empresa'])->assertSessionHasErrors('motivo');
        $this->actingAs($this->gestor)->put(route('proveedores.update', $historico), $base + ['version' => 2, 'tipo' => 'empresa',
            'motivo' => 'Escritura de constitución verificada.'])->assertSessionHasNoErrors();
        $fresco = $historico->fresh();
        $this->assertSame([TipoProveedor::Empresa, 3], [$fresco->tipo, $fresco->version]);
        $this->assertSame([2 => null, 3 => 'empresa'], VersionProveedor::query()->where('proveedor_id', $historico->id)->orderBy('version')
            ->get()->mapWithKeys(fn ($v) => [$v->version => $v->datos['tipo']])->all());
        $this->assertSame(['antes' => null, 'despues' => 'empresa'],
            json_decode((string) DB::table('eventos_auditoria')->where('accion', 'proveedor.actualizado')->sole()->valores, true)['tipo']);

        // Sin homologación vigente, un contrato con el proveedor no se formaliza.
        $this->assertFalse(GestionHomologaciones::homologadoPara($fresco, $this->area->id, $this->proceso->id));
        $contrato = app(GestionContratos::class)->crear($this->gestor, $this->proyecto(), [
            'token_envio' => (string) Str::uuid(), 'referencia' => 'B31-REG-1', 'objeto' => 'Servicio regularizado', 'alcance' => 'Servicio',
            'valor' => '100.00', 'moneda' => 'HNL', 'fecha_inicio' => now()->subDay()->toDateString(),
            'fecha_vencimiento' => now()->addDays(30)->toDateString(), 'proveedor_ids' => [$historico->id], 'requiere_garantia' => false]);
        try {
            $this->formalizarContratoParaPrueba($this->gestor, $this->responsable, $contrato, now()->toDateTimeString());
            $this->fail('Sin homologación vigente no se formaliza.');
        } catch (ValidationException) {
            $this->assertSame(EstadoContrato::Borrador, $contrato->fresh()->estado);
        }

        // Homologación sobre la versión vigente (3), con evidencia privada en el expediente (DOC-02), por el Responsable;
        // un cambio de tipo posterior la deja sin efecto.
        $this->actingAs($this->gestor)->post(route('proveedores.documentos.store', $historico), ['version' => 3,
            'token_envio' => (string) Str::uuid(), 'tipo' => 'Escritura de constitución',
            'archivo' => UploadedFile::fake()->create('escritura.pdf', 20, 'application/pdf')])->assertSessionHasNoErrors();
        $solicitud = app(GestionHomologaciones::class)->solicitar($this->gestor, $fresco, ['version' => 3, 'token_envio' => (string) Str::uuid(),
            'procesos' => [$this->proceso->id], 'motivo' => 'Homologación tras la regularización.']);
        app(GestionHomologaciones::class)->decidir($this->responsable, $solicitud, ['resultado' => 'aprobada', 'motivo' => 'Expediente verificado.']);
        $this->assertTrue(GestionHomologaciones::homologadoPara($historico->fresh(), $this->area->id, $this->proceso->id));
        $this->actingAs($this->gestor)->put(route('proveedores.update', $historico), $base + ['version' => 3, 'tipo' => 'persona',
            'motivo' => 'Se acreditó que es un profesional individual.'])->assertSessionHasNoErrors();
        $this->assertFalse(GestionHomologaciones::homologadoPara($historico->fresh(), $this->area->id, $this->proceso->id));
        // La regularización administrativa no alteró el contrato existente.
        $this->assertSame(EstadoContrato::Borrador, $contrato->fresh()->estado);
    }

    public function test_b09_la_ficha_aplica_las_reglas_generales_de_homologacion_sin_listas_por_tipo(): void
    {
        $proveedor = $this->proveedorContratacionParaPrueba($this->admin, $this->gestor, $this->responsable, $this->area, $this->proceso, 'Taller Ríos');
        $this->actingAs($this->gestor)->get(route('proveedores.show', $proveedor))->assertOk()
            ->assertSee('data-reglas-homologacion', false)->assertSee('Aplican las reglas generales de homologación')
            ->assertDontSee('debe ratificar los documentos mínimos');
    }

    private function proyecto(): Proyecto
    {
        $orden = Operacion::factory()->create(['area_id' => $this->area->id, 'proceso_id' => $this->proceso->id, 'supervisor_id' => $this->gestor->id]);
        $proyecto = (new Proyecto)->forceFill([
            'codigo' => 'PRY-B31R-'.Str::random(4), 'token_envio' => (string) Str::uuid(), 'operacion_id' => $orden->id,
            'alcance' => 'Proyecto para regularización B-31', 'modalidad' => 'externa', 'version' => 1, 'creado_por_id' => $this->gestor->id,
        ]);
        $proyecto->save();

        return $proyecto;
    }
}
