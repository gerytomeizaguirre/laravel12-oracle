<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\AjustarCompromiso;
use App\Actions\Presupuestos\GestionCierreCompromiso;
use App\Actions\Proyectos\GestionHomologaciones;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoContrato;
use App\Enums\FacultadContractual;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\CompromisoPresupuestario;
use App\Models\Operacion;
use App\Models\Proveedor;
use App\Models\VersionContrato;
use App\Queries\Presupuestos\AutorizacionPresupuestaria;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** M10.2 §10: compromisos sobre contratos M8 reales, sin duplicar su valor ni alterar su historial. */
class ContratosCompromisosM102Test extends TestCase
{
    use ContextoCompromisos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
    }

    public function test_compromiso_contractual_de_20000_sobre_30000_no_duplica_el_valor_del_contrato(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '20000.00');
        $versionesContrato = VersionContrato::query()->where('contrato_id', $contrato->id)->count();
        $proveedores = Proveedor::query()->count();
        $this->autorizado('30000');

        $c = $this->compromisoActivo('20000', ['contrato_id' => $contrato->id]);
        $this->assertSame($contrato->id, (int) $c->contrato_id);
        $this->assertSame($contrato->version, $c->contrato_version);
        $this->assertMontos('20000', '10000');

        // M8 intacto: mismo valor, estado, versión e historial; ningún proveedor nuevo.
        $despues = $contrato->fresh();
        $this->assertSame('20000.00', $despues->valor);
        $this->assertSame(EstadoContrato::Formalizado, $despues->estado);
        $this->assertSame($contrato->version, $despues->version);
        $this->assertSame($versionesContrato, VersionContrato::query()->where('contrato_id', $contrato->id)->count());
        $this->assertSame($proveedores, Proveedor::query()->count());

        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSeeInOrder(['Comprometido activo', 'XTS 20,000.00', 'Disponible para nuevos compromisos', 'XTS 10,000.00'])
            ->assertSee('Informativo: no se suma al comprometido.');
        $this->actingAs($this->laura)->get(route('contratos.show', $contrato))->assertOk()
            ->assertSee('Situación económica del contrato')->assertSee($c->codigo)->assertSee(route('operaciones.presupuesto.show', $this->operacion), false);
    }

    public function test_no_se_duplica_la_asignacion_economica_del_contrato(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '20000.00');
        $this->autorizado('30000');
        $this->compromisoPropuesto('15000', ['contrato_id' => $contrato->id]);

        // Los propuestos también reservan saldo contractual: 15,000 + 6,000 superaría el valor nominal.
        $this->registrarCompromiso('6000', ['contrato_id' => $contrato->id])->assertSessionHasErrorsIn('compromiso', 'contrato_id');
        $this->compromisoPropuesto('5000', ['contrato_id' => $contrato->id]);
        $this->registrarCompromiso('0.01', ['contrato_id' => $contrato->id])->assertSessionHasErrorsIn('compromiso', 'contrato_id');
        $this->assertSame(2, CompromisoPresupuestario::query()->where('contrato_id', $contrato->id)->count());

        // Un incremento tampoco supera el saldo contractual, aunque haya presupuesto disponible.
        $c = CompromisoPresupuestario::query()->where('contrato_id', $contrato->id)->orderBy('id')->firstOrFail();
        $this->activarCompromiso($c)->assertSessionHasNoErrors();
        $this->ajustarCompromiso($c->fresh(), 'incremento', '1')->assertSessionHasErrorsIn('compromiso', 'contrato_id');
        $this->assertSame('15000.00', $c->fresh()->importe_vigente);
    }

    public function test_contrato_de_otra_orden_se_rechaza(): void
    {
        $ajeno = $this->nuevoContrato($this->proyectoExterno(), '5000.00');
        $this->proyectoExterno();
        $this->autorizado('10000');
        $this->registrarCompromiso('1000', ['contrato_id' => $ajeno->id])->assertSessionHasErrorsIn('compromiso', 'contrato_id');
        $this->registrarCompromiso('1000', ['contrato_id' => 999999])->assertSessionHasErrorsIn('compromiso', 'contrato_id');

        $propio = $this->compromisoPropuesto('1000');
        $this->vincularContrato($propio, $ajeno)->assertSessionHasErrorsIn('compromiso', 'contrato_id');
        $this->assertNull($propio->fresh()->contrato_id);
        $this->assertSame(0, CompromisoPresupuestario::query()->where('contrato_id', $ajeno->id)->count());
    }

    public function test_orden_sin_proyecto_no_tiene_contratos_que_vincular(): void
    {
        $contrato = $this->nuevoContrato($this->proyectoExterno(), '5000.00');
        $this->operacion = Operacion::query()->whereDoesntHave('proyecto')->orderBy('id')->firstOrFail();
        $this->autorizado('10000');
        $this->registrarCompromiso('1000', ['contrato_id' => $contrato->id])->assertSessionHasErrorsIn('compromiso', 'contrato_id');
    }

    public function test_moneda_incompatible_se_rechaza_sin_conversion(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '5000.00', 'HNL');
        $this->autorizado('10000');
        $this->registrarCompromiso('1000', ['contrato_id' => $contrato->id])->assertSessionHasErrorsIn('compromiso', 'contrato_id');
        $this->assertStringContainsString('no se aplican conversiones', session('errors')->getBag('compromiso')->first('contrato_id'));
        $this->assertSame(0, CompromisoPresupuestario::query()->count());
    }

    public function test_contrato_en_borrador_se_propone_pero_solo_se_activa_formalizado_y_cancelado_no_admite(): void
    {
        $proyecto = $this->proyectoExterno();
        $borrador = $this->nuevoContrato($proyecto, '5000.00', formalizar: false);
        $cancelado = $this->nuevoContrato($proyecto, '5000.00');
        $this->autorizado('10000');

        $c = $this->compromisoPropuesto('1000', ['contrato_id' => $borrador->id]);
        $this->activarCompromiso($c)->assertSessionHasErrorsIn('compromiso', 'contrato_id');
        $this->assertSame(EstadoCompromiso::Propuesto, $c->fresh()->estado);

        $this->designarContractual($this->sofia, FacultadContractual::Responsable);
        $this->actingAs($this->sofia)->patch(route('contratos.estado', $cancelado), ['version' => $cancelado->version, 'estado' => 'cancelado',
            'motivo' => 'Rescindido antes de iniciar'])->assertSessionHasNoErrors();
        $this->registrarCompromiso('1000', ['contrato_id' => $cancelado->id])->assertSessionHasErrorsIn('compromiso', 'contrato_id');
        $this->assertSame(1, CompromisoPresupuestario::query()->count());
    }

    public function test_vinculo_explicito_y_auditado_de_un_compromiso_existente(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '8000.00');
        $otro = $this->nuevoContrato($proyecto, '8000.00');
        $this->autorizado('10000');
        $c = $this->compromisoActivo('6000');

        // Los contratos existentes no generan compromisos por sí mismos.
        $this->assertSame(0, CompromisoPresupuestario::query()->where('contrato_id', $contrato->id)->count());

        $this->vincularContrato($c, $contrato)->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame($contrato->id, (int) $c->contrato_id);
        $this->assertSame('6000.00', $c->importe_vigente);
        $this->assertSame('vinculo_contrato', $c->movimientos->last()->tipo->value);
        $this->assertMontos('6000', '4000');
        $evento = DB::table('eventos_auditoria')->where('accion', 'compromiso.contrato_vinculado')->sole();
        $this->assertSame($contrato->id, json_decode($evento->valores, true)['contrato_id']);

        $this->vincularContrato($c, $otro)->assertSessionHasErrorsIn('compromiso', 'contrato_id');
        $this->assertSame($contrato->id, (int) $c->fresh()->contrato_id);
    }

    public function test_m8_no_baja_el_valor_ni_cambia_la_moneda_por_debajo_de_los_compromisos(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '20000.00');
        $this->autorizado('30000');
        $this->compromisoActivo('12000', ['contrato_id' => $contrato->id]);
        $datos = fn (array $cambios) => $cambios + ['referencia' => $contrato->referencia, 'objeto' => $contrato->objeto, 'alcance' => $contrato->alcance,
            'valor' => '20000.00', 'moneda' => 'XTS', 'fecha_inicio' => $contrato->fecha_inicio->toDateString(), 'fecha_vencimiento' => $contrato->fecha_vencimiento->toDateString(),
            'proveedor_ids' => $contrato->proveedores()->pluck('proveedores.id')->all(), 'version' => $contrato->version,
            'requiere_garantia' => false, 'motivo' => 'Adenda de alcance'];

        $this->designarContractual($this->laura, FacultadContractual::Gestor);
        $this->actingAs($this->laura)->put(route('contratos.update', $contrato), $datos(['valor' => '11999.99']))->assertSessionHasErrors('valor');
        $this->actingAs($this->laura)->put(route('contratos.update', $contrato), $datos(['moneda' => 'HNL']))->assertSessionHasErrors('moneda');
        $this->assertSame('20000.00', $contrato->fresh()->valor);

        $this->actingAs($this->laura)->put(route('contratos.update', $contrato), $datos(['valor' => '12000.00']))->assertSessionHasNoErrors();
        $this->assertSame('12000.00', $contrato->fresh()->valor);
    }

    public function test_terminar_el_contrato_no_libera_automaticamente_el_compromiso(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '5000.00');
        $this->autorizado('10000');
        $c = $this->compromisoActivo('5000', ['contrato_id' => $contrato->id]);

        $this->designarContractual($this->sofia, FacultadContractual::Responsable);
        $this->actingAs($this->sofia)->patch(route('contratos.estado', $contrato), ['version' => $contrato->fresh()->version, 'estado' => 'terminado',
            'motivo' => 'Servicio concluido'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoCompromiso::Activo, $c->fresh()->estado);
        $this->assertMontos('5000', '5000');

        // El estado «terminado» y un motivo libre no prueban que la obligación económica dejó de ser exigible.
        $this->cerrarCompromiso($c, 'liberacion', motivo: 'Contrato terminado y recibido')->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->assertMontos('5000', '5000');
        $this->assertSame(EstadoContrato::Terminado, $contrato->fresh()->estado);
    }

    public function test_contrato_vigente_no_libera_ni_reduce_compromiso_sin_decision_verificable(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '20000.00');
        $this->autorizado('30000');
        $c = $this->compromisoActivo('20000', ['contrato_id' => $contrato->id]);
        $this->assertMontos('20000', '10000');
        $antes = $c->movimientos()->count();

        $this->cerrarCompromiso($c, 'liberacion')->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->cerrarCompromiso($c, 'cancelacion')->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->ajustarCompromiso($c, 'reduccion', '5000')->assertSessionHasErrorsIn('compromiso', 'importe');
        $this->assertMontos('20000', '10000');
        $this->assertSame($antes, $c->movimientos()->count());
        $this->assertSame(EstadoContrato::Formalizado, $contrato->fresh()->estado);
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))
            ->assertOk()->assertSee('El compromiso contractual activo conserva su saldo.');

        foreach ([fn () => app(GestionCierreCompromiso::class)->solicitar($this->laura, $this->operacion, $c->id,
            TipoMovimientoCompromiso::Liberacion, 'Liberación sin soporte', (string) Str::uuid()),
            fn () => app(AjustarCompromiso::class)->ejecutar($this->laura, $this->operacion, $c->id,
                TipoMovimientoCompromiso::Reduccion, '1000', 'Reducción sin soporte', null)] as $accion) {
            try {
                $accion();
                $this->fail('La Action debía bloquear la liberación contractual.');
            } catch (ValidationException $error) {
                $this->assertNotEmpty($error->errors());
            }
        }
        $this->assertMontos('20000', '10000');
    }

    public function test_contrato_nuevo_con_presupuesto_no_se_formaliza_sin_cobertura_activa_autorizada(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '20000.00', formalizar: false);
        $this->designarContractual($this->laura, FacultadContractual::Gestor);
        $this->designarContractual($this->sofia, FacultadContractual::Responsable);
        $proveedor = $contrato->proveedores()->sole();
        // Clasificación expresa del fixture histórico: sin homologación retroactiva automática.
        $proveedor->forceFill(['tipo' => 'empresa', 'area_id' => $this->area->id,
            'proceso_id' => $this->procesoOrden->id])->save();
        $this->actingAs($this->laura)->post(route('proveedores.documentos.store', $proveedor), [
            'version' => 1, 'token_envio' => (string) Str::uuid(), 'tipo' => 'Registro legal presentado',
            'archivo' => UploadedFile::fake()->create('proveedor.pdf', 20, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $solicitud = app(GestionHomologaciones::class)->solicitar($this->laura, $proveedor, [
            'version' => 1, 'token_envio' => (string) Str::uuid(),
            'procesos' => [$this->procesoOrden->id], 'motivo' => 'Homologación expresa de este proceso.',
        ]);
        app(GestionHomologaciones::class)->decidir($this->sofia, $solicitud, [
            'resultado' => 'aprobada', 'motivo' => 'Evidencia del proveedor revisada.',
        ]);
        $this->autorizado('30000');
        $this->actingAs($this->laura)->post(route('contratos.documentos.store', $contrato), [
            'version' => $contrato->version, 'token_envio' => (string) Str::uuid(), 'tipo' => 'contrato',
            'archivo' => UploadedFile::fake()->create('contrato.pdf', 20, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $documento = $contrato->documentos()->sole();
        $formalizar = fn () => $this->actingAs($this->sofia)->patch(route('contratos.estado', $contrato), [
            'version' => $contrato->fresh()->version, 'estado' => 'formalizado', 'fecha_formalizacion' => Operacion::hoy(),
            'motivo' => 'Firma institucional documentada', 'documento_id' => $documento->id,
            'firmas_verificadas' => '1', 'observaciones_firma' => 'Ambas partes firmaron el documento revisado.',
        ]);

        $formalizar()->assertSessionHasErrors('estado');
        $this->assertSame(EstadoContrato::Borrador, $contrato->fresh()->estado);
        $this->assertMontos('0', '30000');

        $c = $this->compromisoPropuesto('20000', ['contrato_id' => $contrato->id]);
        $this->activarCompromiso($c)->assertSessionHasNoErrors();
        $this->assertMontos('20000', '10000');
        $formalizar()->assertSessionHasNoErrors();
        $this->assertSame(EstadoContrato::Formalizado, $contrato->fresh()->estado);
        $this->assertSame('20000.00', $c->fresh()->importe_vigente);
    }

    public function test_contrato_historico_formalizado_antes_del_presupuesto_no_inicia_trabajo_sin_cobertura(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '20000.00');
        $this->assertSame(0, CompromisoPresupuestario::query()->count());
        $this->autorizado('30000');
        $control = app(AutorizacionPresupuestaria::class);
        $this->assertStringContainsString('contratos formalizados sin cobertura', $control->impedimentoParaIniciar($this->operacion));
        $this->assertSame(EstadoContrato::Formalizado, $contrato->fresh()->estado);
        $this->assertMontos('0', '30000');

        $this->compromisoActivo('20000', ['contrato_id' => $contrato->id]);
        $this->assertNull($control->impedimentoParaIniciar($this->operacion));
        $this->assertMontos('20000', '10000');
    }

    public function test_detalle_del_contrato_oculta_compromisos_sin_permiso_presupuestario(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '5000.00');
        $this->autorizado('10000');
        $this->compromisoActivo('1000', ['contrato_id' => $contrato->id]);

        $respuesta = $this->actingAs($this->pedro)->get(route('contratos.show', $contrato));
        // El Operador no consulta presupuestos: o no ve el contrato o lo ve sin compromisos ni importes comprometidos.
        $respuesta->status() === 200
            ? $respuesta->assertDontSee('Situación económica del contrato')->assertDontSee('COM-')
            : $respuesta->assertForbidden();
        $this->actingAs($this->auditor)->get(route('contratos.show', $contrato))->assertOk()->assertSee('Situación económica del contrato');
    }
}
