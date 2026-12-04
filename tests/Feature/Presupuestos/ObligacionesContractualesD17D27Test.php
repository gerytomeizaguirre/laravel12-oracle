<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Proyectos\GestionarDesignacionContractual;
use App\Actions\Proyectos\PrepararActuacionContractual;
use App\Enums\FacultadContractual;
use App\Models\ActuacionContractual;
use App\Models\Contrato;
use App\Models\DesignacionContractual;
use App\Models\DocumentoContrato;
use App\Models\MovimientoCompromiso;
use App\Queries\Proyectos\ObligacionesContractuales;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ObligacionesContractualesD17D27Test extends TestCase
{
    use ContextoCompromisos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        $this->designarContractual($this->laura, FacultadContractual::Gestor);
        $this->withoutVite();
        Storage::fake('privado');
    }

    private function contrato(): Contrato
    {
        return $this->nuevoContrato($this->proyectoExterno(), '1000.00')->fresh();
    }

    private function documento(Contrato $contrato, string $tipo = 'acta'): DocumentoContrato
    {
        $this->actingAs($this->laura)->post(route('contratos.documentos.store', $contrato), [
            'version' => $contrato->version, 'token_envio' => (string) Str::uuid(), 'tipo' => $tipo,
            'archivo' => UploadedFile::fake()->create('evidencia.pdf', 20, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        return $contrato->documentos()->where('version_contrato', $contrato->version)->latest('id')->firstOrFail();
    }

    private function datos(Contrato $contrato, DocumentoContrato $documento, string $tipo = 'sin_obligaciones'): array
    {
        return [
            'token_envio' => (string) Str::uuid(), 'version_contrato' => $contrato->version,
            'tipo' => $tipo, 'documento_contrato_id' => $documento->id,
            'motivo' => 'Evidencia presentada para revisión institucional independiente.',
        ];
    }

    public function test_d27_prepara_historia_sin_certificar_cierre_y_reenvia_sin_duplicar(): void
    {
        $contrato = $this->contrato();
        $documento = $this->documento($contrato);
        $datos = $this->datos($contrato, $documento);
        $accion = app(PrepararActuacionContractual::class);
        $primera = $accion->ejecutar($this->laura, $contrato, $datos);
        $segunda = $accion->ejecutar($this->laura, $contrato, [...$datos, 'token_envio' => strtoupper($datos['token_envio'])]);
        $this->assertSame($primera->id, $segunda->id);
        $this->assertSame(1, ActuacionContractual::query()->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'contrato.actuacion_preparada')->count());
        $this->assertSame(0, MovimientoCompromiso::query()->count());
        $this->assertSame('pendiente', app(ObligacionesContractuales::class)->evaluar($this->operacion)['estado']);
        $this->actingAs($this->laura)->get(route('contratos.obligaciones.show', $contrato))->assertOk()
            ->assertSee('no habilita el cierre financiero')->assertSee(route('contratos.documentos.descargar', [$contrato, $documento]), false);
        $this->post(route('contratos.obligaciones.store', $contrato), [...$datos, 'token_envio' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, ActuacionContractual::query()->count());
    }

    public function test_d27_rechaza_obligaciones_existentes_y_una_declaracion_anterior_no_las_oculta(): void
    {
        $contrato = $this->contrato();
        $documento = $this->documento($contrato);
        app(PrepararActuacionContractual::class)->ejecutar($this->laura, $contrato, $this->datos($contrato, $documento));
        $this->autorizado('2000');
        $compromiso = $this->compromisoActivo('1000', ['contrato_id' => $contrato->id]);
        $resultado = app(ObligacionesContractuales::class)->evaluar($this->operacion);
        $this->assertSame('pendiente', $resultado['estado']);
        $this->assertSame($compromiso->id, $resultado['contratos'][0]['compromisos'][0]['id']);
        $this->actingAs($this->laura)->post(route('contratos.obligaciones.store', $contrato), $this->datos($contrato, $documento))
            ->assertSessionHasErrors('tipo');
        $this->assertSame(1, ActuacionContractual::query()->count());
    }

    public function test_d18_documenta_fundamento_sin_liberar_ni_duplicar_importes(): void
    {
        $contrato = $this->contrato();
        $documento = $this->documento($contrato, 'modificacion');
        $this->autorizado('2000');
        $compromiso = $this->compromisoActivo('1000', ['contrato_id' => $contrato->id]);
        $antes = $compromiso->movimientos()->count();
        $datos = $this->datos($contrato, $documento, 'fundamento_liberacion') + [
            'compromiso_presupuestario_id' => $compromiso->id, 'importe_declarado' => '300.00',
            'naturaleza_acto' => 'Modificación documentada',
        ];
        $actuacion = app(PrepararActuacionContractual::class)->ejecutar($this->laura, $contrato, $datos);
        $this->assertSame('300.00', $actuacion->importe_declarado);
        $this->assertSame('1000.00', $compromiso->fresh()->importe_vigente);
        $this->assertSame($antes, $compromiso->movimientos()->count());
        $this->actingAs($this->laura)->post(route('contratos.obligaciones.store', $contrato),
            [...$datos, 'token_envio' => (string) Str::uuid(), 'importe_declarado' => '1001.00'])
            ->assertSessionHasErrors('compromiso_presupuestario_id');
    }

    public function test_d17_documento_y_version_ajenos_no_se_aceptan_y_roles_no_escriben(): void
    {
        $contrato = $this->contrato();
        $documento = $this->documento($contrato);
        $datos = $this->datos($contrato, $documento, 'conformidad');
        foreach ([$this->admin, $this->pedro, $this->auditor, $this->otroSupervisor] as $actor) {
            $this->actingAs($actor)->post(route('contratos.obligaciones.store', $contrato), $datos)->assertForbidden();
        }
        $this->actingAs($this->laura)->post(route('contratos.obligaciones.store', $contrato),
            [...$datos, 'version_contrato' => $contrato->version + 1])->assertSessionHasErrors('version_contrato');
        $this->post(route('contratos.obligaciones.store', $contrato),
            [...$datos, 'documento_contrato_id' => 999999])->assertSessionHasErrors('documento_contrato_id');
        $this->assertSame(0, ActuacionContractual::query()->count());
    }

    public function test_sqlite_conserva_actuaciones_inmutables_aun_por_sql_directo(): void
    {
        $contrato = $this->contrato();
        $documento = $this->documento($contrato);
        $actuacion = app(PrepararActuacionContractual::class)->ejecutar($this->laura, $contrato, $this->datos($contrato, $documento));
        foreach ([fn () => DB::table('actuaciones_contractuales')->where('id', $actuacion->id)->update(['motivo' => 'Alterado']),
            fn () => DB::table('actuaciones_contractuales')->where('id', $actuacion->id)->delete()] as $accion) {
            try {
                $accion();
                $this->fail('La historia debe permanecer inmutable.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('Actuacion inmutable', $e->getMessage());
            }
        }
        $this->assertSame(1, ActuacionContractual::query()->count());
    }

    public function test_revocacion_y_token_con_otro_contenido_impiden_preparacion(): void
    {
        $contrato = $this->contrato();
        $documento = $this->documento($contrato);
        $datos = $this->datos($contrato, $documento);
        $accion = app(PrepararActuacionContractual::class);
        $accion->ejecutar($this->laura, $contrato, $datos);
        $this->actingAs($this->laura)->post(route('contratos.obligaciones.store', $contrato),
            [...$datos, 'motivo' => 'Otro contenido con el mismo token de envío.'])->assertSessionHasErrors('token_envio');
        $designacion = DesignacionContractual::query()->where('user_id', $this->laura->id)
            ->where('facultad', FacultadContractual::Gestor->value)->sole();
        app(GestionarDesignacionContractual::class)->revocar($this->admin, $designacion, 'Revocación documentada para la prueba.');
        $this->post(route('contratos.obligaciones.store', $contrato),
            [...$datos, 'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->assertSame(1, ActuacionContractual::query()->count());
    }

    public function test_token_directo_invalido_e_importe_no_positivo_no_crean_historia(): void
    {
        $contrato = $this->contrato();
        $documento = $this->documento($contrato);
        $datos = $this->datos($contrato, $documento);
        $accion = app(PrepararActuacionContractual::class);
        foreach (['', 'token-invalido'] as $token) {
            try {
                $accion->ejecutar($this->laura, $contrato, [...$datos, 'token_envio' => $token]);
                $this->fail('La Action debe validar también el token.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('token_envio', $e->errors());
            }
        }
        $this->autorizado('2000');
        $compromiso = $this->compromisoActivo('1000', ['contrato_id' => $contrato->id]);
        try {
            $accion->ejecutar($this->laura, $contrato, [...$datos,
                'tipo' => 'fundamento_liberacion', 'compromiso_presupuestario_id' => $compromiso->id,
                'importe_declarado' => '0.00', 'naturaleza_acto' => 'Modificación documentada',
            ]);
            $this->fail('El importe declarado debe ser positivo.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('compromiso_presupuestario_id', $e->errors());
        }
        $this->assertSame(0, ActuacionContractual::query()->count());
    }

    public function test_conformidad_m8_es_evidencia_de_version_y_la_presentacion_posterior_la_invalida(): void
    {
        $contrato = $this->contrato();
        $documento = $this->documento($contrato);
        $proyectoId = $contrato->proyecto_id;
        $proveedorId = $contrato->proveedores()->sole()->id;
        $fecha = now()->toDateTimeString();
        // Como GestionContratos::cambiarEstado: la firma se verifica sobre la versión preparada y el contrato queda en la siguiente.
        // nuevoContrato() registra solo la versión formalizada; se añade la preparada que la precede en el historial real.
        $contrato->versiones()->forceCreate([
            'version' => $contrato->version - 1, 'datos' => ['estado' => 'borrador'],
            'registrada_por_id' => $this->laura->id, 'created_at' => $fecha,
        ]);
        DB::table('verificaciones_firma_contrato')->insert([
            'contrato_id' => $contrato->id, 'version_contrato' => $contrato->version - 1,
            'documento_contrato_id' => $documento->id, 'verificada_por_id' => $this->sofia->id,
            'verificada_at' => $fecha, 'sha256' => str_repeat('a', 64),
            'resultado' => 'verificado', 'observaciones' => 'Contrato de prueba acreditado.',
            'created_at' => $fecha, 'updated_at' => $fecha,
        ]);
        $hitoId = DB::table('hitos_proyecto')->insertGetId([
            'proyecto_id' => $proyectoId, 'token_envio' => (string) Str::uuid(), 'secuencia' => 1,
            'codigo' => 'H-D17', 'nombre' => 'Hito contractual', 'nombre_vigente' => 'Hito contractual',
            'resultado_esperado' => 'Trabajo documentado', 'fecha_inicio' => now()->toDateString(),
            'fecha_fin' => now()->addDays(5)->toDateString(), 'orden' => 1, 'estado' => 'planificado',
            'version' => 1, 'creado_por_id' => $this->laura->id, 'created_at' => $fecha, 'updated_at' => $fecha,
        ]);
        $criterio = 'Entrega verificable del contrato';
        $hash = hash('sha256', $criterio);
        $entregableId = DB::table('entregables_proyecto')->insertGetId([
            'proyecto_id' => $proyectoId, 'hito_id' => $hitoId, 'token_envio' => (string) Str::uuid(),
            'secuencia' => 1, 'codigo' => 'E-D17', 'nombre' => 'Entrega contractual',
            'nombre_vigente' => 'Entrega contractual', 'descripcion' => 'Entrega vinculada',
            'criterio_aceptacion' => $criterio, 'fecha_comprometida' => now()->addDays(5)->toDateString(),
            'tipo_ejecucion' => 'externa', 'estado' => 'planificado', 'version' => 1,
            'creado_por_id' => $this->laura->id, 'created_at' => $fecha, 'updated_at' => $fecha,
        ]);
        $asignacionId = DB::table('asignaciones_ejecutor')->insertGetId([
            'proyecto_id' => $proyectoId, 'entregable_id' => $entregableId,
            'token_envio' => (string) Str::uuid(), 'tipo' => 'externa', 'proveedor_id' => $proveedorId,
            'contrato_id' => $contrato->id, 'responsabilidad' => 'Ejecutar el entregable', 'activa' => true,
            'clave_activa' => 'e'.$entregableId.':p'.$proveedorId.':c'.$contrato->id,
            'creado_por_id' => $this->laura->id, 'created_at' => $fecha, 'updated_at' => $fecha,
        ]);
        $presentar = fn (int $numero) => DB::table('presentaciones_entregable')->insertGetId([
            'proyecto_id' => $proyectoId, 'entregable_id' => $entregableId,
            'token_envio' => (string) Str::uuid(), 'numero' => $numero, 'entregable_version' => 1,
            'criterio_hash' => $hash, 'tipo_ejecucion' => 'externa', 'asignacion_id' => $asignacionId,
            'proveedor_id' => $proveedorId, 'contrato_id' => $contrato->id,
            'contrato_version' => $contrato->version, 'personal_declarado' => 'Equipo de prueba',
            'resultado' => 'Entrega registrada', 'condiciones' => '{}',
            'registrada_por_id' => $this->laura->id, 'created_at' => $fecha,
        ]);
        $primera = $presentar(1);
        $decisionId = DB::table('decisiones_entregable')->insertGetId([
            'presentacion_id' => $primera, 'entregable_id' => $entregableId, 'decision' => 'conforme',
            'resultado' => 'Entrega revisada y conforme', 'entregable_version' => 1,
            'criterio_hash' => $hash, 'condiciones' => '{}', 'verificada_por_id' => $this->sofia->id,
            'created_at' => $fecha,
        ]);
        $consulta = app(ObligacionesContractuales::class);
        $conforme = $consulta->evaluar($this->operacion);
        $this->assertSame([$decisionId], $conforme['contratos'][0]['decisiones_m8']);
        $this->assertNotSame('correcto', $conforme['estado']);
        $presentar(2);
        $this->assertSame([], $consulta->evaluar($this->operacion)['contratos'][0]['decisiones_m8']);
    }
}
