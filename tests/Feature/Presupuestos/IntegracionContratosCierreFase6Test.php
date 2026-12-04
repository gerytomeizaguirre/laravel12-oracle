<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Proyectos\PrepararActuacionContractual;
use App\Enums\EstadoComprobacion;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoContrato;
use App\Enums\EstadoGasto;
use App\Enums\FacultadContractual;
use App\Enums\ResultadoConciliacion;
use App\Models\ActuacionContractual;
use App\Models\CierreFinanciero;
use App\Models\Contrato;
use App\Models\DocumentoContrato;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Queries\Proyectos\ObligacionesContractuales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Fase 6, integración de B-08 (D-20 a D-25) con las obligaciones contractuales (D-17, D-18, D-26, D-27): la conciliación
 * consulta ObligacionesContractuales solo de forma informativa; ninguna actuación preparada ni conformidad M8 habilita
 * el cierre, la liberación o la exención. Incluye la corrección de GestionGastos (contrato cancelado).
 */
class IntegracionContratosCierreFase6Test extends TestCase
{
    use ContextoConciliacion, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        $this->designarContractual($this->laura, FacultadContractual::Gestor);
        Storage::fake('privado');
        Storage::fake('public');
    }

    private function contrato(string $valor = '1000.00'): Contrato
    {
        return $this->nuevoContrato($this->proyectoExterno(), $valor)->fresh();
    }

    private function documento(Contrato $contrato, string $tipo = 'acta'): DocumentoContrato
    {
        $this->actingAs($this->laura)->post(route('contratos.documentos.store', $contrato), [
            'version' => $contrato->version, 'token_envio' => (string) Str::uuid(), 'tipo' => $tipo,
            'archivo' => UploadedFile::fake()->createWithContent('evidencia.pdf', '%PDF-1.4 evidencia '.Str::uuid()),
        ])->assertSessionHasNoErrors();
        $this->flushSession();

        return $contrato->documentos()->where('version_contrato', $contrato->version)->latest('id')->firstOrFail();
    }

    private function actuacion(Contrato $contrato, DocumentoContrato $documento, string $tipo, array $extra = []): ActuacionContractual
    {
        return app(PrepararActuacionContractual::class)->ejecutar($this->laura, $contrato->fresh(), $extra + [
            'token_envio' => (string) Str::uuid(), 'version_contrato' => $contrato->fresh()->version, 'tipo' => $tipo,
            'documento_contrato_id' => $documento->id, 'motivo' => 'Evidencia preparada para la revisión institucional independiente.',
        ]);
    }

    /** @return array{estado: string, contratos: list<array<string, mixed>>} */
    private function obligaciones(): array
    {
        return app(ObligacionesContractuales::class)->evaluar($this->operacion->fresh());
    }

    /** La comprobación «Contratos» sigue bloqueada y la conciliación no queda «Conciliado» ni admite el cierre. */
    private function assertCierreBloqueadoPorContratos(): void
    {
        $this->assertSame(EstadoComprobacion::Bloqueado, $this->comprobacion('contratos'));
        $this->assertNotSame(ResultadoConciliacion::Conciliado, $this->conciliacion()['resultado']);
        $this->solicitarHttp()->assertSessionHasErrors();
        $this->flushSession();
        $this->assertSame(0, CierreFinanciero::query()->count());
    }

    private function vistaConciliacion(): TestResponse
    {
        return $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk();
    }

    // ------------------------------------------------------------------ Escenarios contractuales en la conciliación

    public function test_1_contrato_con_compromisos_pendientes(): void
    {
        $contrato = $this->contrato();
        $this->autorizado('2000');
        $this->compromisoActivo('1000', ['contrato_id' => $contrato->id]);
        $fila = $this->obligaciones()['contratos'][0];
        $this->assertSame([$contrato->id, 'pendiente'], [$fila['contrato_id'], $fila['estado']]);
        $this->assertContains('Hay compromisos sin cumplimiento o gastos con pago pendiente.', $fila['motivos']);
        $this->assertCierreBloqueadoPorContratos();
        $this->vistaConciliacion()->assertSee('data-obligaciones-contractuales', false)
            ->assertSee("data-obligacion-contrato=\"{$contrato->id}\"", false)->assertSee($contrato->codigo)
            ->assertSee(route('contratos.obligaciones.show', $contrato), false);
    }

    public function test_2_contrato_con_gastos_y_pagos(): void
    {
        $contrato = $this->contrato();
        $this->autorizado('2000');
        $compromiso = $this->compromisoActivo('1000', ['contrato_id' => $contrato->id]);
        $gasto = $this->gastoConfirmado('800', $compromiso->id);
        $this->assertSame($contrato->id, (int) $gasto->contrato_id);
        $parte = ['proveedor_id' => $contrato->proveedores()->sole()->id];
        $this->pagoRegistrado($gasto, '500', $parte);
        $fila = $this->obligaciones()['contratos'][0];
        $this->assertSame(['800.00', '500.00', '300.00', 'pendiente'], [$fila['gastado'], $fila['pagado'], $fila['pendiente_pago'], $fila['estado']]);
        $this->assertCierreBloqueadoPorContratos();
        // El pago total tampoco certifica la extinción de obligaciones contractuales.
        $this->pagoRegistrado($gasto->fresh(), '300', $parte);
        $this->assertSame('0.00', $this->obligaciones()['contratos'][0]['pendiente_pago']);
        $this->assertCierreBloqueadoPorContratos();
    }

    public function test_3_contrato_con_conformidad_m8_verificable(): void
    {
        $contrato = $this->contrato();
        $decision = $this->conformidadM8($contrato, $this->documento($contrato));
        $resultado = $this->obligaciones();
        $this->assertSame([$decision], $resultado['contratos'][0]['decisiones_m8']);
        $this->assertNotSame('correcto', $resultado['estado']);
        // La conformidad M8 es evidencia, no conformidad contractual aprobada: el cierre sigue bloqueado.
        $this->assertCierreBloqueadoPorContratos();
    }

    public function test_4_contrato_sin_obligaciones_imputables_y_declaracion_preparada(): void
    {
        $contrato = $this->contrato();
        $this->assertStringContainsString('D-27', implode(' ', $this->obligaciones()['contratos'][0]['motivos']));
        $antes = $this->conciliacion()['huella'];
        $this->actuacion($contrato, $this->documento($contrato), 'sin_obligaciones');
        $fila = $this->obligaciones()['contratos'][0];
        $this->assertSame('sin_obligaciones', $fila['actuaciones_preparatorias'][0]['tipo']);
        $this->assertTrue($fila['actuaciones_preparatorias'][0]['vigente_como_evidencia']);
        $this->assertContains('Las actuaciones D-17/D-18/D-27 están preparadas; ninguna acredita todavía una decisión institucional.', $fila['motivos']);
        // La declaración preparatoria no cambia la huella ni el resultado: no es una exención.
        $this->assertSame($antes, $this->conciliacion()['huella']);
        $this->assertTrue($this->conciliacion()['aplica']);
        $this->assertCierreBloqueadoPorContratos();
    }

    public function test_5_contrato_con_evidencia_incompleta(): void
    {
        $contrato = $this->contrato();
        $this->assertContains('D-17: no hay conformidad M8 inequívoca de entregables para este contrato y versión.', $this->obligaciones()['contratos'][0]['motivos']);
        // Un documento comercial no es evidencia de conformidad: no se crea historia.
        try {
            $this->actuacion($contrato, $this->documento($contrato, 'comercial'), 'conformidad');
            $this->fail('Un documento comercial no respalda una conformidad.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('documento_contrato_id', $e->errors());
        }
        $this->assertSame(0, ActuacionContractual::query()->count());
        // La conformidad preparada con un acta queda como evidencia, pero sin efecto en el cierre.
        $this->actuacion($contrato, $this->documento($contrato), 'conformidad');
        $this->assertSame([], $this->obligaciones()['contratos'][0]['decisiones_m8']);
        $this->assertCierreBloqueadoPorContratos();
    }

    public function test_6_contrato_terminado_sin_acreditar_extincion(): void
    {
        $contrato = $this->contrato('5000.00');
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('5000', ['contrato_id' => $contrato->id]);
        // El fundamento propuesto de liberación (D-18) se prepara mientras el contrato admite documentación; no libera el saldo.
        $this->actuacion($contrato, $this->documento($contrato, 'modificacion'), 'fundamento_liberacion', [
            'compromiso_presupuestario_id' => $compromiso->id, 'importe_declarado' => '5000.00', 'naturaleza_acto' => 'Terminación documentada',
        ]);
        $this->designarContractual($this->sofia, FacultadContractual::Responsable);
        $this->actingAs($this->sofia)->patch(route('contratos.estado', $contrato), ['version' => $contrato->fresh()->version, 'estado' => 'terminado',
            'motivo' => 'Servicio concluido'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoContrato::Terminado, $contrato->fresh()->estado);
        $fila = $this->obligaciones()['contratos'][0];
        $this->assertSame('pendiente', $fila['estado']);
        // La terminación crea una versión nueva: la actuación anterior deja de ser evidencia vigente.
        $this->assertFalse($fila['actuaciones_preparatorias'][0]['vigente_como_evidencia']);
        $this->assertSame(['5000.00', EstadoCompromiso::Activo], [$compromiso->fresh()->importe_vigente, $compromiso->fresh()->estado]);
        $this->cerrarCompromiso($compromiso, 'liberacion', motivo: 'Contrato terminado y recibido')->assertSessionHasErrorsIn('compromiso', 'estado');
        $this->flushSession();
        $this->assertCierreBloqueadoPorContratos();
    }

    // ------------------------------------------------------------------ Interacción con B-08 y alcance

    public function test_orden_cancelada_con_contrato_no_es_d25_y_su_cierre_de_cancelacion_queda_bloqueado(): void
    {
        $this->contrato();
        $this->incidenciasResueltas();
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->assertTrue($this->conciliacion()['aplica']);
        $this->vistaConciliacion()->assertDontSee('data-d25', false)->assertSee('data-obligaciones-contractuales', false);
        $this->assertCierreBloqueadoPorContratos();
    }

    public function test_auditor_consulta_sin_preparar_y_un_tecnico_no_ve_las_obligaciones(): void
    {
        $contrato = $this->contrato();
        $this->actingAs($this->auditor)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee('data-obligaciones-contractuales', false);
        $documento = $this->documento($contrato);
        $this->actingAs($this->auditor)->post(route('contratos.obligaciones.store', $contrato), [
            'token_envio' => (string) Str::uuid(), 'version_contrato' => $contrato->version, 'tipo' => 'conformidad',
            'documento_contrato_id' => $documento->id, 'motivo' => 'Intento del Auditor sin facultad contractual.'])->assertForbidden();
        $this->actingAs($this->pedro)->get(route('operaciones.conciliacion.show', $this->operacion))->assertForbidden();
        $this->assertSame(0, ActuacionContractual::query()->count());
    }

    // ------------------------------------------------------------------ GestionGastos.php: contrato cancelado

    public function test_un_contrato_cancelado_no_respalda_la_confirmacion_de_un_gasto(): void
    {
        $contrato = $this->contrato('5000.00');
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('5000', ['contrato_id' => $contrato->id]);
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), [
            'concepto' => 'Servicio de montaje', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '700',
            'compromiso_presupuestario_id' => $compromiso->id, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $gasto = Gasto::query()->latest('id')->firstOrFail();
        $this->post(route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'factura',
            'archivo' => UploadedFile::fake()->createWithContent('factura.pdf', '%PDF-1.4 factura '.Str::uuid()),
        ])->assertSessionHasNoErrors();

        $this->designarContractual($this->sofia, FacultadContractual::Responsable);
        $this->actingAs($this->sofia)->patch(route('contratos.estado', $contrato), ['version' => $contrato->fresh()->version, 'estado' => 'cancelado',
            'motivo' => 'Rescindido durante la ejecución'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoContrato::Cancelado, $contrato->fresh()->estado);

        $this->actingAs($this->sofia)->post(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'version' => $gasto->fresh()->version,
        ])->assertSessionHasErrors('compromiso_presupuestario_id');
        $this->assertStringContainsString('cancelado', session('errors')->first('compromiso_presupuestario_id'));
        $this->assertSame(EstadoGasto::Borrador, $gasto->fresh()->estado);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'like', 'gasto.confirm%')->count());
    }

    public function test_un_contrato_terminado_si_respalda_el_costo_incurrido(): void
    {
        $contrato = $this->contrato('5000.00');
        $this->autorizado('10000');
        $compromiso = $this->compromisoActivo('5000', ['contrato_id' => $contrato->id]);
        $this->designarContractual($this->sofia, FacultadContractual::Responsable);
        $this->actingAs($this->sofia)->patch(route('contratos.estado', $contrato), ['version' => $contrato->fresh()->version, 'estado' => 'terminado',
            'motivo' => 'Servicio concluido'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoGasto::Confirmado, $this->gastoConfirmado('700', $compromiso->id)->estado);
    }

    /** Conformidad M8 mínima y verificable (mismo esquema que ObligacionesContractualesD17D27Test). */
    private function conformidadM8(Contrato $contrato, DocumentoContrato $documento): int
    {
        $proyectoId = $contrato->proyecto_id;
        $proveedorId = $contrato->proveedores()->sole()->id;
        $fecha = now()->toDateTimeString();
        // Como GestionContratos::cambiarEstado: la firma se verifica sobre la versión preparada y el contrato queda en la siguiente.
        if (! $contrato->versiones()->where('version', $contrato->version - 1)->exists()) {
            $contrato->versiones()->forceCreate([
                'version' => $contrato->version - 1, 'datos' => ['estado' => 'borrador'],
                'registrada_por_id' => $this->laura->id, 'created_at' => $fecha,
            ]);
        }
        DB::table('verificaciones_firma_contrato')->insert([
            'contrato_id' => $contrato->id, 'version_contrato' => $contrato->version - 1, 'documento_contrato_id' => $documento->id,
            'verificada_por_id' => $this->sofia->id, 'verificada_at' => $fecha, 'sha256' => str_repeat('a', 64),
            'resultado' => 'verificado', 'observaciones' => 'Contrato de prueba acreditado.', 'created_at' => $fecha, 'updated_at' => $fecha,
        ]);
        $hitoId = DB::table('hitos_proyecto')->insertGetId([
            'proyecto_id' => $proyectoId, 'token_envio' => (string) Str::uuid(), 'secuencia' => 1, 'codigo' => 'H-INT', 'nombre' => 'Hito contractual',
            'nombre_vigente' => 'Hito contractual', 'resultado_esperado' => 'Trabajo documentado', 'fecha_inicio' => now()->toDateString(),
            'fecha_fin' => now()->addDays(5)->toDateString(), 'orden' => 1, 'estado' => 'planificado', 'version' => 1,
            'creado_por_id' => $this->laura->id, 'created_at' => $fecha, 'updated_at' => $fecha,
        ]);
        $criterio = 'Entrega verificable del contrato';
        $hash = hash('sha256', $criterio);
        $entregableId = DB::table('entregables_proyecto')->insertGetId([
            'proyecto_id' => $proyectoId, 'hito_id' => $hitoId, 'token_envio' => (string) Str::uuid(), 'secuencia' => 1, 'codigo' => 'E-INT',
            'nombre' => 'Entrega contractual', 'nombre_vigente' => 'Entrega contractual', 'descripcion' => 'Entrega vinculada',
            'criterio_aceptacion' => $criterio, 'fecha_comprometida' => now()->addDays(5)->toDateString(), 'tipo_ejecucion' => 'externa',
            'estado' => 'planificado', 'version' => 1, 'creado_por_id' => $this->laura->id, 'created_at' => $fecha, 'updated_at' => $fecha,
        ]);
        $asignacionId = DB::table('asignaciones_ejecutor')->insertGetId([
            'proyecto_id' => $proyectoId, 'entregable_id' => $entregableId, 'token_envio' => (string) Str::uuid(), 'tipo' => 'externa',
            'proveedor_id' => $proveedorId, 'contrato_id' => $contrato->id, 'responsabilidad' => 'Ejecutar el entregable', 'activa' => true,
            'clave_activa' => 'e'.$entregableId.':p'.$proveedorId.':c'.$contrato->id, 'creado_por_id' => $this->laura->id,
            'created_at' => $fecha, 'updated_at' => $fecha,
        ]);
        $presentacion = DB::table('presentaciones_entregable')->insertGetId([
            'proyecto_id' => $proyectoId, 'entregable_id' => $entregableId, 'token_envio' => (string) Str::uuid(), 'numero' => 1,
            'entregable_version' => 1, 'criterio_hash' => $hash, 'tipo_ejecucion' => 'externa', 'asignacion_id' => $asignacionId,
            'proveedor_id' => $proveedorId, 'contrato_id' => $contrato->id, 'contrato_version' => $contrato->version,
            'personal_declarado' => 'Equipo de prueba', 'resultado' => 'Entrega registrada', 'condiciones' => '{}',
            'registrada_por_id' => $this->laura->id, 'created_at' => $fecha,
        ]);

        return DB::table('decisiones_entregable')->insertGetId([
            'presentacion_id' => $presentacion, 'entregable_id' => $entregableId, 'decision' => 'conforme',
            'resultado' => 'Entrega revisada y conforme', 'entregable_version' => 1, 'criterio_hash' => $hash,
            'condiciones' => '{}', 'verificada_por_id' => $this->sofia->id, 'created_at' => $fecha,
        ]);
    }
}
