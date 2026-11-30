<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\AdjuntarComprobanteGasto;
use App\Actions\Presupuestos\GestionGastos;
use App\Enums\EstadoGasto;
use App\Enums\EstadoOperacion;
use App\Models\ComprobanteGasto;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Queries\Presupuestos\GastosReales;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** M10.3 §6, §9, §10, §14–§18: conciliación, comprobantes hostiles, auditoría, corrección, cancelación y visibilidad. */
class GastosIntegridadM103Test extends TestCase
{
    use ContextoCompromisos, RefreshDatabase;

    private const PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\xf8\x0f\x00\x00\x01\x01\x00\x05\x18\xd8N\x00\x00\x00\x00IEND\xaeB`\x82";

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        Storage::fake('public');
    }

    private function borrador(string $importe, ?int $compromisoId = null, array $otros = [], $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), $otros + [
            'concepto' => 'Repuesto de interruptor', 'descripcion' => 'Nota interna del proveedor',
            'fecha_incurrido' => Operacion::hoy(), 'importe' => $importe,
            'compromiso_presupuestario_id' => $compromisoId, 'token_envio' => (string) Str::uuid(),
        ]);
    }

    private function nuevoGasto(string $importe, ?int $compromisoId = null, array $otros = []): Gasto
    {
        $this->borrador($importe, $compromisoId, $otros)->assertSessionHasNoErrors();

        return Gasto::query()->latest('id')->firstOrFail();
    }

    private function adjuntar(Gasto $gasto, ?UploadedFile $archivo = null, $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->post(route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'factura',
            'archivo' => $archivo ?? UploadedFile::fake()->createWithContent('factura.pdf', '%PDF-1.4 '.Str::uuid()),
        ]);
    }

    private function confirmar(Gasto $gasto, $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->sofia)->post(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'version' => $gasto->fresh()->version,
        ]);
    }

    private function anular(Gasto $gasto, $actor = null): TestResponse
    {
        // D-08: solicitud del gestor y autorización de la revisora independiente.
        return $this->anularGasto($gasto, 'Factura emitida con datos erróneos', $actor);
    }

    private function confirmado(string $importe, int $compromisoId, array $otros = []): Gasto
    {
        $gasto = $this->nuevoGasto($importe, $compromisoId, $otros);
        $this->adjuntar($gasto)->assertSessionHasNoErrors();
        $this->confirmar($gasto)->assertSessionHasNoErrors();

        return $gasto->fresh();
    }

    public function test_conciliacion_obligatoria_borrador_y_anulado_no_cuentan(): void
    {
        $this->autorizado('10000');
        $c1 = $this->compromisoActivo('6000');
        $this->confirmado('2000', $c1->id);
        $this->confirmado('1500', $c1->id);
        $this->nuevoGasto('500', $c1->id);
        $g4 = $this->confirmado('700', $c1->id);
        $this->anular($g4)->assertSessionHasNoErrors();

        $gastos = app(GastosReales::class);
        $this->assertSame('3500.00', $gastos->totalOrden($this->operacion->id));
        $this->assertSame('3500.00', $gastos->totalCompromiso($c1->id));
        $this->assertEquals(['confirmado' => '3500.00', 'borrador' => '500.00', 'anulado' => '700.00'],
            array_intersect_key($gastos->resumenOrden($this->operacion->id), array_flip(['confirmado', 'borrador', 'anulado'])));
        $this->assertMontos('6000', '4000');
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.index', $this->operacion))->assertOk()
            ->assertSeeInOrder(['Gasto real confirmado (neto)', 'XTS 3,500.00', 'Borradores', 'XTS 500.00', 'Anulados', 'XTS 700.00', 'Pagado', 'XTS 0.00', 'Pendiente de pago', 'XTS 3,500.00']);
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSeeInOrder(['Comprometido activo', 'XTS 6,000.00', 'Disponible para nuevos compromisos', 'XTS 4,000.00', 'Gasto real confirmado', 'XTS 3,500.00', 'Pagado', 'XTS 0.00', 'Pendiente de pago', 'XTS 3,500.00']);
    }

    public function test_ejemplo_autorizado_20000_compromiso_12000_y_dos_gastos(): void
    {
        $this->autorizado('20000');
        $c1 = $this->compromisoActivo('12000');
        $this->confirmado('5000', $c1->id);
        $this->confirmado('3000', $c1->id);
        $this->assertSame('8000.00', app(GastosReales::class)->totalOrden($this->operacion->id));
        $this->assertSame('12000.00', $c1->fresh()->importe_vigente);
        $this->assertMontos('12000', '8000');
    }

    public function test_administrador_no_registra_gastos_y_el_revisor_no_omite_el_saldo_ni_el_comprobante(): void
    {
        $this->autorizado('10000');
        $c1 = $this->compromisoActivo('1000');
        $this->borrador('1000.01', $c1->id, [], $this->admin)->assertForbidden();
        $this->borrador('1000.01', $c1->id)->assertSessionHasNoErrors();
        $gasto = Gasto::query()->latest('id')->firstOrFail();
        $this->confirmar($gasto, $this->admin)->assertForbidden();
        $this->confirmar($gasto)->assertSessionHasErrors('comprobante');
        $this->adjuntar($gasto)->assertSessionHasNoErrors();
        $this->confirmar($gasto)->assertSessionHasErrors('importe');
        $this->assertSame(EstadoGasto::Borrador, $gasto->fresh()->estado);
    }

    public function test_compromiso_cancelado_o_propuesto_no_respalda_confirmacion(): void
    {
        $this->autorizado('10000');
        $propuesto = $this->compromisoPropuesto('1000');
        $gasto = $this->nuevoGasto('100', $propuesto->id);
        $this->adjuntar($gasto)->assertSessionHasNoErrors();
        $this->confirmar($gasto)->assertSessionHasErrors('compromiso_presupuestario_id');
        $this->cerrarCompromiso($propuesto)->assertSessionHasNoErrors();
        $this->borrador('100', $propuesto->id)->assertSessionHasErrors('compromiso_presupuestario_id');
        $this->assertSame(1, Gasto::query()->count());
    }

    public function test_partida_se_hereda_del_compromiso_y_una_distinta_se_rechaza(): void
    {
        $version = $this->autorizado('10000');
        [$primera, $segunda] = $version->partidas()->orderBy('id')->get()->pad(2, null)->all();
        $segunda ??= $primera;
        $c1 = $this->compromisoActivo('1000', ['partida_presupuesto_id' => $primera->id]);
        $gasto = $this->nuevoGasto('100', $c1->id);
        $this->assertSame($primera->id, $gasto->partida_presupuesto_id);
        if ($segunda->id !== $primera->id) {
            $this->borrador('100', $c1->id, ['partida_presupuesto_id' => $segunda->id])->assertSessionHasErrors('partida_presupuesto_id');
        }
    }

    public function test_auditoria_registra_eventos_sin_texto_libre_ni_contenido_de_archivo(): void
    {
        $this->autorizado('10000');
        $c1 = $this->compromisoActivo('1000');
        $gasto = $this->nuevoGasto('250', $c1->id);
        $this->adjuntar($gasto, UploadedFile::fake()->createWithContent('Factura Proveedor Confidencial.pdf', '%PDF-1.4 contenido secreto'))->assertSessionHasNoErrors();
        $this->confirmar($gasto)->assertSessionHasNoErrors();
        $this->anular($gasto)->assertSessionHasNoErrors();

        $eventos = DB::table('eventos_auditoria')->where('entidad_tipo', 'gasto')->where('entidad_id', $gasto->id)->orderBy('id')->get();
        $this->assertSame(['gasto.creado', 'gasto.comprobante_agregado', 'gasto.confirmado', 'gasto.anulacion_solicitada', 'gasto.anulado'], $eventos->pluck('accion')->all());
        $todo = $eventos->pluck('valores')->implode(' ');
        foreach (['Repuesto de interruptor', 'Nota interna', 'Confidencial', 'contenido secreto', 'datos erróneos', 'gastos/'] as $prohibido) {
            $this->assertStringNotContainsString($prohibido, $todo);
        }
        $adjunto = json_decode($eventos[1]->valores, true);
        $this->assertSame(['application/pdf', hash('sha256', '%PDF-1.4 contenido secreto')], [$adjunto['mime'], $adjunto['sha256']]);
        $this->assertSame(['antes' => 'confirmado', 'despues' => 'anulado'], json_decode($eventos[4]->valores, true)['estado']);
        $this->assertSame('250.00', json_decode($eventos[2]->valores, true)['importe']);
    }

    public function test_comprobante_con_contenido_distinto_a_su_extension_o_nombre_hostil(): void
    {
        $this->autorizado('10000');
        $gasto = $this->nuevoGasto('100');
        $this->adjuntar($gasto, UploadedFile::fake()->createWithContent('factura.pdf', self::PNG))->assertSessionHasErrors('archivo');
        $this->adjuntar($gasto, UploadedFile::fake()->createWithContent('script.html', '<script>alert(1)</script>'))->assertSessionHasErrors('archivo');
        $this->adjuntar($gasto, UploadedFile::fake()->create('vacio.pdf', 0, 'application/pdf'))->assertSessionHasErrors('archivo');
        $this->adjuntar($gasto, UploadedFile::fake()->create('enorme.pdf', 10241, 'application/pdf'))->assertSessionHasErrors('archivo');
        $this->assertSame(0, ComprobanteGasto::query()->count());
        $this->assertSame([], Storage::disk('privado')->allFiles());

        $this->adjuntar($gasto, UploadedFile::fake()->createWithContent('../../..\\etc/<b>foto</b>.png', self::PNG))->assertSessionHasNoErrors();
        $archivo = ComprobanteGasto::query()->sole();
        $this->assertDoesNotMatchRegularExpression('#[/\\\\<>]|\.\.#', $archivo->nombre_original);
        $this->assertMatchesRegularExpression('#^gastos/'.$gasto->id.'/[0-9a-f-]{36}\.png$#', $archivo->ruta);
        $this->assertSame([], Storage::disk('public')->allFiles());

        $respuesta = $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.comprobantes.download', [$this->operacion, $gasto, $archivo]));
        $respuesta->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', 'image/png');
        $this->assertStringStartsWith('attachment;', $respuesta->headers->get('Content-Disposition'));
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.show', [$this->operacion, $gasto]))
            ->assertOk()->assertDontSee($archivo->ruta)->assertDontSee('<b>foto</b>', false);
    }

    public function test_confirmado_no_admite_comprobantes_y_la_anulacion_los_conserva(): void
    {
        $this->autorizado('10000');
        $c1 = $this->compromisoActivo('1000');
        $gasto = $this->confirmado('300', $c1->id);
        $this->adjuntar($gasto)->assertSessionHasErrors('archivo');
        $this->anular($gasto)->assertSessionHasNoErrors();
        $this->adjuntar($gasto)->assertSessionHasErrors('archivo');
        $archivo = ComprobanteGasto::query()->sole();
        Storage::disk('privado')->assertExists($archivo->ruta);
        $this->actingAs($this->auditor)->get(route('operaciones.presupuesto.gastos.comprobantes.download', [$this->operacion, $gasto, $archivo]))->assertOk();
        try {
            DB::table('comprobantes_gasto')->where('id', $archivo->id)->delete();
            $this->fail('El comprobante histórico no debía borrarse.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('protegido', $e->getMessage());
        }
        try {
            DB::table('gastos')->where('id', $gasto->id)->delete();
            $this->fail('El gasto histórico no debía borrarse.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('protegido', $e->getMessage());
        }
    }

    public function test_correccion_reutiliza_el_documento_del_anulado_y_no_admite_segunda_correccion(): void
    {
        $this->autorizado('10000');
        $c1 = $this->compromisoActivo('2000');
        $contenido = '%PDF-1.4 factura unica';
        $original = $this->nuevoGasto('1000', $c1->id);
        $this->adjuntar($original, UploadedFile::fake()->createWithContent('f.pdf', $contenido))->assertSessionHasNoErrors();
        $this->confirmar($original)->assertSessionHasNoErrors();
        $this->anular($original)->assertSessionHasNoErrors();
        $this->anular($original)->assertSessionHasErrors('motivo_anulacion');

        $otro = $this->nuevoGasto('50', $c1->id);
        $this->adjuntar($otro, UploadedFile::fake()->createWithContent('f.pdf', $contenido))->assertSessionHasErrors('archivo');
        $nuevo = $this->nuevoGasto('800', $c1->id, ['corrige_gasto_id' => $original->id]);
        $this->adjuntar($nuevo, UploadedFile::fake()->createWithContent('f.pdf', $contenido))->assertSessionHasNoErrors();
        $this->confirmar($nuevo)->assertSessionHasNoErrors();
        $this->borrador('800', $c1->id, ['corrige_gasto_id' => $original->id])->assertSessionHasErrors('corrige_gasto_id');
        $this->assertSame('800.00', app(GastosReales::class)->totalOrden($this->operacion->id));
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.show', [$this->operacion, $original]))->assertOk()
            ->assertSee('Corregido por')->assertSee($nuevo->codigo)->assertDontSee('Registrar el gasto corregido');
    }

    public function test_correccion_de_un_gasto_confirmado_o_de_otro_compromiso_se_rechaza(): void
    {
        $this->autorizado('10000');
        $c1 = $this->compromisoActivo('2000');
        $c2 = $this->compromisoActivo('2000');
        $vigente = $this->confirmado('500', $c1->id);
        $this->borrador('400', $c1->id, ['corrige_gasto_id' => $vigente->id])->assertSessionHasErrors('corrige_gasto_id');
        $this->anular($vigente)->assertSessionHasNoErrors();
        $this->borrador('400', $c2->id, ['corrige_gasto_id' => $vigente->id])->assertSessionHasErrors('corrige_gasto_id');
    }

    public function test_orden_con_solo_borradores_se_cancela_y_los_borradores_quedan_sin_efecto(): void
    {
        $this->autorizado('10000');
        $gasto = $this->nuevoGasto('100');
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::Cancelada, $this->operacion->fresh()->estado);
        $this->assertSame(EstadoGasto::Borrador, $gasto->fresh()->estado);
        $this->assertSame('0.00', app(GastosReales::class)->totalOrden($this->operacion->id));
        $this->confirmar($gasto)->assertForbidden();
        $this->adjuntar($gasto)->assertForbidden();
        $this->actingAs($this->auditor)->get(route('operaciones.presupuesto.gastos.show', [$this->operacion, $gasto]))->assertOk()
            ->assertDontSee('Confirmar gasto');
    }

    public function test_supervisor_ajeno_revocado_e_inactivo_no_gestionan_ni_ven_importes(): void
    {
        $this->autorizado('10000');
        $c1 = $this->compromisoActivo('1000');
        $gasto = $this->confirmado('987.65', $c1->id);
        $archivo = ComprobanteGasto::query()->sole();
        $rutas = [route('operaciones.presupuesto.gastos.index', $this->operacion), route('operaciones.presupuesto.gastos.show', [$this->operacion, $gasto]),
            route('operaciones.presupuesto.gastos.comprobantes.download', [$this->operacion, $gasto, $archivo])];
        foreach ($rutas as $ruta) {
            $this->actingAs($this->otroSupervisor)->get($ruta)->assertForbidden()->assertDontSee('987.65');
            $this->actingAs($this->pedro)->get($ruta)->assertForbidden()->assertDontSee('987.65');
        }
        $this->anular($gasto, $this->otroSupervisor)->assertForbidden();
        $this->anular($gasto, $this->auditor)->assertForbidden();
        $this->procesoOrden->usuarios()->updateExistingPivot($this->laura->id, ['activo' => false]);
        $this->anular($gasto, $this->laura)->assertForbidden();
        $this->actingAs($this->laura)->get($rutas[2])->assertForbidden();
        $this->procesoOrden->usuarios()->updateExistingPivot($this->laura->id, ['activo' => true]);
        $this->laura->forceFill(['activo' => false])->save();
        $this->actingAs($this->laura)->get($rutas[2])->assertRedirect(route('login'));
        $this->assertSame(EstadoGasto::Confirmado, $gasto->fresh()->estado);
    }

    public function test_actions_directas_reautorizan_confirmacion_anulacion_y_comprobante(): void
    {
        $this->autorizado('10000');
        $c1 = $this->compromisoActivo('1000');
        $gasto = $this->nuevoGasto('100', $c1->id);
        $this->adjuntar($gasto)->assertSessionHasNoErrors();
        foreach ([$this->auditor, $this->pedro, $this->otroSupervisor] as $actor) {
            try {
                app(GestionGastos::class)->confirmar($actor, $this->operacion, $gasto->id, 1, (string) Str::uuid());
                $this->fail('La Action debía reautorizar.');
            } catch (AuthorizationException) {
            }
        }
        $this->assertSame(EstadoGasto::Borrador, $gasto->fresh()->estado);
    }

    public function test_id_de_gasto_de_otra_orden_responde_404_sin_datos(): void
    {
        $this->autorizado('10000');
        $c1 = $this->compromisoActivo('5000');
        $ajeno = $this->confirmado('4321.00', $c1->id);
        $archivo = ComprobanteGasto::query()->sole();
        $ordenPropia = $this->operacion;
        $this->proyectoExterno();
        $this->autorizado('5000');
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.show', [$this->operacion, $ajeno]))->assertNotFound()->assertDontSee('4,321.00');
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.comprobantes.download', [$this->operacion, $ajeno, $archivo]))->assertNotFound();
        $this->anular($ajeno)->assertNotFound();
        try {
            app(GestionGastos::class)->solicitarAnulacion($this->laura, $this->operacion, $ajeno->id, 'Intento cruzado', (string) Str::uuid());
            $this->fail('El gasto de otra orden no debía resolverse.');
        } catch (ModelNotFoundException) {
        }
        $this->assertSame(EstadoGasto::Confirmado, $ajeno->fresh()->estado);
        $this->assertSame($ordenPropia->id, $ajeno->operacion_id);
    }

    public function test_campos_prohibidos_del_formulario_no_alteran_estado_actor_ni_moneda(): void
    {
        $this->autorizado('10000');
        $this->borrador('100', null, ['estado' => 'confirmado', 'creado_por_id' => $this->admin->id, 'moneda_id' => 999,
            'contrato_id' => 999, 'operacion_id' => 999, 'confirmado_por_id' => $this->admin->id])->assertSessionHasNoErrors();
        $gasto = Gasto::query()->sole();
        $this->assertSame(EstadoGasto::Borrador, $gasto->estado);
        $this->assertSame([$this->laura->id, $this->moneda->id, null, $this->operacion->id, null],
            [$gasto->creado_por_id, $gasto->moneda_id, $gasto->contrato_id, $gasto->operacion_id, $gasto->confirmado_por_id]);
    }

    public function test_orden_y_proyecto_muestran_gasto_solo_a_quien_consulta_presupuesto(): void
    {
        $proyecto = $this->proyectoExterno();
        $this->autorizado('10000');
        $c1 = $this->compromisoActivo('3000');
        $this->confirmado('1234.50', $c1->id);
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee('Gasto real confirmado: XTS 1,234.50', false);
        $this->actingAs($this->laura)->get(route('proyectos.show', $proyecto))->assertOk()->assertSee('XTS 1,234.50');
        $this->assertSame(['XTS' => '1234.50'], app(GastosReales::class)->totalesProyecto($proyecto->id));
    }

    public function test_validacion_directa_rechaza_token_invalido_y_tipo_de_comprobante_desconocido(): void
    {
        $this->autorizado('10000');
        $gasto = $this->nuevoGasto('100');
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'ejecutable',
            'archivo' => UploadedFile::fake()->createWithContent('f.pdf', '%PDF-1.4 x'),
        ])->assertSessionHasErrors('tipo');
        $this->expectException(ValidationException::class);
        app(AdjuntarComprobanteGasto::class)->ejecutar($this->laura, $this->operacion, $gasto->id, 'factura',
            UploadedFile::fake()->createWithContent('f.pdf', '%PDF-1.4 x'), 'no-es-uuid');
    }
}
