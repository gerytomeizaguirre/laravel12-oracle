<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Enums\EstadoComprobacion;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoGasto;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoPago;
use App\Enums\FacultadEconomica;
use App\Models\CierreFinanciero;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\ReaperturaCierreFinanciero;
use App\Models\SolicitudCierreCompromiso;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Fase 6, revisión B: situaciones de órdenes canceladas señaladas como «sin salida». Se verifica el comportamiento real
 * (la cancelación ya se rechaza con obligaciones vigentes) y el único caso alcanzable queda bloqueado de forma segura,
 * sin borrar historia ni inventar procedimientos. Las decisiones necesarias se documentan en DISENO_PENDIENTES §12.
 */
class OrdenesCanceladasPendientesFase6Test extends TestCase
{
    use ContextoConciliacion, RefreshDatabase;

    private User $marta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
        Storage::fake('public');
        // Marta: conciliadora y aprobadora independiente (no registra, confirma ni paga en el escenario).
        $this->marta = User::factory()->rol('supervisor')->create(['name' => 'Marta Rivas']);
        $this->area->supervisores()->attach($this->marta->id);
        $this->procesoOrden->usuarios()->attach($this->marta, ['activo' => true]);
        foreach ([FacultadEconomica::Conciliador, FacultadEconomica::Aprobador] as $facultad) {
            app(GestionarDesignacionEconomica::class)->designar($this->admin, [
                'user_id' => $this->marta->id, 'facultad' => $facultad->value, 'area_id' => $this->area->id,
                'proceso_id' => $this->procesoOrden->id, 'excepcional' => false,
                'vigente_desde' => now()->format('Y-m-d H:i:s'), 'motivo' => 'Designación independiente de la prueba de cancelación.',
            ]);
        }
    }

    public function test_pago_en_borrador_impide_cancelar_la_orden_y_se_conserva(): void
    {
        $this->autorizado('2000');
        $gasto = $this->gastoConfirmado('800', $this->compromisoActivo('1000')->id);
        $pago = $this->borradorPago($gasto, '800');
        $this->cancelarOrden()->assertSessionHasErrors('estado');
        $this->assertNotSame(EstadoOperacion::Cancelada, $this->operacion->fresh()->estado);
        $this->assertSame(EstadoPago::Borrador, $pago->fresh()->estado);
        // El borrador sigue tramitándose por su circuito ordinario en la orden no cancelada.
        $this->cancelarPago($pago)->assertSessionHasNoErrors();
        $this->assertSame(EstadoPago::Cancelado, $pago->fresh()->estado);
        $this->assertSame(1, Pago::query()->count());
    }

    public function test_gasto_en_borrador_sobre_compromiso_propuesto_se_conserva_y_no_impide_el_cierre_de_cancelacion(): void
    {
        $this->autorizado('2000');
        $propuesto = $this->compromisoPropuesto('500');
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), [
            'concepto' => 'Servicio de montaje', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '100',
            'compromiso_presupuestario_id' => $propuesto->id, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $gasto = Gasto::query()->sole();
        $this->flushSession();
        // La cancelación anula el compromiso propuesto; el borrador se conserva como historia (no es costo).
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->assertSame([EstadoOperacion::Cancelada, EstadoCompromiso::Cancelado, EstadoGasto::Borrador],
            [$this->operacion->fresh()->estado, $propuesto->fresh()->estado, $gasto->fresh()->estado]);
        // No se confirma en la orden cancelada.
        $this->actingAs($this->sofia)->post(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'version' => $gasto->fresh()->version]);
        $this->assertSame(EstadoGasto::Borrador, $gasto->fresh()->estado);
        // La conciliación no lo cuenta como costo y el cierre de cancelación (D-24) procede.
        $this->incidenciasResueltas();
        $this->assertSame(EstadoComprobacion::NoAplica, $this->comprobacion('gastos'));
        $this->assertStringContainsString('borrador', $this->detalle('gastos'));
        $this->flushSession();
        $this->solicitarHttp()->assertSessionHasNoErrors();
        $this->assertSame(CierreFinanciero::CANCELACION, CierreFinanciero::query()->sole()->tipo);
        $this->assertSame(1, Gasto::query()->count());
    }

    public function test_borrador_sobre_compromiso_activo_impide_cancelar_la_orden(): void
    {
        $this->autorizado('2000');
        $activo = $this->compromisoActivo('1000');
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), [
            'concepto' => 'Servicio de montaje', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '100',
            'compromiso_presupuestario_id' => $activo->id, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $this->flushSession();
        $this->cancelarOrden()->assertSessionHasErrors('estado');
        $this->assertNotSame(EstadoOperacion::Cancelada, $this->operacion->fresh()->estado);
    }

    public function test_remanente_de_compromiso_cumplido_impide_cancelar_la_orden(): void
    {
        $this->autorizado('2000');
        $compromiso = $this->compromisoActivo('1000');
        $this->gastoConfirmado('700', $compromiso->id);
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.compromisos.cerrar', [$this->operacion, $compromiso->id]), [
            'tipo' => 'cumplimiento', 'motivo' => 'Obligación ejecutada y recibida conforme', 'token_envio' => (string) Str::uuid(),
            'archivo' => UploadedFile::fake()->createWithContent('acta.pdf', '%PDF-1.4 acta '.Str::uuid()),
        ])->assertSessionHasNoErrors();
        $solicitud = SolicitudCierreCompromiso::query()->where('abierta_compromiso_presupuestario_id', $compromiso->id)->sole();
        $this->autorizarCierreCompromiso($compromiso, $solicitud, $this->marta)->assertSessionHasNoErrors();
        $this->assertSame(EstadoCompromiso::Cumplido, $compromiso->fresh()->estado);

        $this->cancelarOrden()->assertSessionHasErrors('estado');
        $this->assertNotSame(EstadoOperacion::Cancelada, $this->operacion->fresh()->estado);
        $this->assertSame(EstadoCompromiso::Cumplido, $compromiso->fresh()->estado);
    }

    public function test_reapertura_pendiente_al_cancelar_queda_conservada_y_bloqueada_sin_salida_procedimental(): void
    {
        // Orden conciliable sin movimientos confirmados (presupuesto autorizado sin compromisos): la cancelación lo admite.
        $this->autorizado('1000');
        $this->incidenciasResueltas();
        $this->concluirTecnicamente();
        $this->solicitarHttp()->assertSessionHasNoErrors();
        $cierre = CierreFinanciero::query()->sole();
        $this->actingAs($this->marta)->post(route('operaciones.conciliacion.confirmar', [$this->operacion, $cierre->id]), [
            'token_envio' => (string) Str::uuid(), 'huella' => $cierre->huella, 'confirmacion_cierre' => '1',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('operaciones.conciliacion.reaperturas.store', [$this->operacion, $cierre->id]), [
            'token_envio' => (string) Str::uuid(), 'motivo_reapertura' => 'Corrección pendiente antes de finalizar',
            'archivo' => UploadedFile::fake()->createWithContent('constancia.pdf', '%PDF-1.4 '.Str::uuid()),
        ])->assertSessionHasNoErrors();
        $reapertura = ReaperturaCierreFinanciero::query()->sole();

        $this->flushSession();
        // Caso alcanzable: ni el cierre vigente ni la reapertura pendiente impiden cancelar la orden.
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::Cancelada, $this->operacion->fresh()->estado);
        // Cancelada: la reapertura queda solicitada; no se autoriza (orden terminal) ni la retira el gestor (sin facultad en
        // orden terminal). El cierre ordinario sigue vigente y el cierre de cancelación no procede: falta una decisión (§12).
        $this->actingAs($this->sofia)->post(route('operaciones.conciliacion.reaperturas.autorizar', [$this->operacion, $reapertura->id]), [
            'token_envio' => (string) Str::uuid(), 'confirmacion_reapertura' => '1']);
        $this->actingAs($this->laura)->post(route('operaciones.conciliacion.reaperturas.retirar', [$this->operacion, $reapertura->id]), [
            'token_envio' => (string) Str::uuid()]);
        $this->assertSame(ReaperturaCierreFinanciero::SOLICITADA, $reapertura->fresh()->estado);
        $this->assertTrue($cierre->fresh()->vigente());
        $this->assertSame(CierreFinanciero::ORDINARIO, $cierre->fresh()->tipo);
        $this->flushSession();
        $this->solicitarHttp()->assertSessionHasErrors();
        $this->assertSame(1, CierreFinanciero::query()->count());
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertOk()
            ->assertSee($reapertura->codigo);
    }
}
