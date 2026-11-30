<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Operaciones\DecidirAutorizacion;
use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\EstadoVersionPresupuesto;
use App\Models\DesignacionEconomica;
use App\Models\Operacion;
use App\Models\PartidaPresupuesto;
use App\Models\SolicitudAutorizacion;
use App\Models\VersionPresupuesto;
use App\Queries\Operaciones\AutorizacionOrden;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * M10.1 (verificación final): convivencia entre la versión vigente (propuesta) y la última versión aprobada.
 * Regla: una propuesta posterior (borrador, presentada, devuelta o rechazada) no invalida ni sustituye la
 * versión aprobada anterior; solo aprobar la nueva cambia el monto autorizado. El inicio de ejecución exige la
 * autorización técnica M5 y, si hay presupuesto, alguna versión aprobada.
 */
class VersionesAutorizadasM101Test extends TestCase
{
    use ContextoPresupuestos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
    }

    /** V1 por 10,000 aprobada y V2 por 12,000 (10,000 copiados + 2,000) en borrador. */
    private function v1AprobadaYv2Borrador(): array
    {
        $v1 = $this->aprobado(['10000']);
        $this->nuevaVersion()->assertSessionHasNoErrors();
        $this->partida(['concepto' => 'Ampliación', 'precio_unitario' => '2000'])->assertSessionHasNoErrors();
        $this->flushSession();

        return [$v1->fresh(), $this->vigente()];
    }

    private function autorizado(): ?string
    {
        $v = $this->presupuesto()->versionAutorizada;

        return $v === null ? null : number_format((float) $v->total_estimado, 2, '.', '');
    }

    private function impedimento(): ?string
    {
        return app(AutorizacionOrden::class)->impedimentoParaIniciar($this->operacion->fresh());
    }

    public function test_v2_en_borrador_no_altera_la_autorizacion_de_v1_ni_impide_iniciar(): void
    {
        $this->autorizarAlcanceVigente($this->operacion);
        [$v1, $v2] = $this->v1AprobadaYv2Borrador();
        $solicitudV1 = $v1->solicitud;

        $this->assertSame('12000.00', number_format((float) $v2->total_estimado, 2, '.', ''));
        $this->assertSame('10000.00', $this->autorizado());
        $this->assertSame([EstadoVersionPresupuesto::Aprobada, ['10000.00']], [$v1->estado, $this->importes($v1)]);
        $this->assertSame([EstadoSolicitudAutorizacion::Aprobada, $this->sofia->id], [$solicitudV1->estado, (int) $solicitudV1->decidida_por_id]);
        $this->assertNull($this->impedimento());

        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee('Estimado (versión 2)')->assertSee('XTS 12,000.00')->assertSee('XTS 10,000.00')
            ->assertSee('La versión 1 sigue siendo el monto autorizado');
        $this->pasarA('en_ejecucion')->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnEjecucion, $this->operacion->fresh()->estado);
    }

    public function test_v2_pendiente_conserva_v1_y_su_historial(): void
    {
        $this->autorizarAlcanceVigente($this->operacion);
        [$v1] = $this->v1AprobadaYv2Borrador();
        $antes = $v1->solicitud->only(['estado', 'huella', 'decidida_por_id', 'decidida_at']);
        $this->presentar()->assertSessionHasNoErrors();

        $this->assertSame(EstadoVersionPresupuesto::Presentada, $this->vigente()->estado);
        $this->assertSame('10000.00', $this->autorizado());
        $this->assertEquals($antes, $v1->solicitud->fresh()->only(['estado', 'huella', 'decidida_por_id', 'decidida_at']));
        $this->assertSame([EstadoVersionPresupuesto::Aprobada, '10000.00'], [$v1->fresh()->estado, number_format((float) $v1->fresh()->total_estimado, 2, '.', '')]);
        $this->assertNull($this->impedimento());
        // Solo la aprobación inicial cambió la versión autorizada.
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'presupuesto.version_autorizada_cambiada')->count());
    }

    public function test_sin_aprobacion_previa_borrador_o_rechazo_bloquean_el_inicio(): void
    {
        $this->autorizarAlcanceVigente($this->operacion);
        $this->crear()->assertSessionHasNoErrors();
        $this->partida(['precio_unitario' => '10000'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('ninguna versión está aprobada', (string) $this->impedimento());
        $this->pasarA('en_ejecucion')->assertSessionHasErrors('estado');

        $this->presentar()->assertSessionHasNoErrors();
        $this->flushSession();
        $this->decidir($this->sofia, 'rechazada', 'Sin fondos asignados.')->assertSessionHasNoErrors();
        $this->assertNull($this->autorizado());
        $this->assertStringContainsString('fue rechazada', (string) $this->impedimento());
        $this->pasarA('en_ejecucion')->assertSessionHasErrors('estado');
        $this->assertSame(EstadoOperacion::Planificada, $this->operacion->fresh()->estado);
    }

    public function test_v2_devuelta_o_rechazada_conserva_el_monto_de_v1(): void
    {
        $this->autorizarAlcanceVigente($this->operacion);
        [$v1] = $this->v1AprobadaYv2Borrador();
        $this->presentar()->assertSessionHasNoErrors();
        $this->flushSession();
        $this->decidir($this->sofia, 'devuelta', 'Justificar la ampliación.')->assertSessionHasNoErrors();
        $this->assertSame(['10000.00', $v1->id], [$this->autorizado(), $this->presupuesto()->versionAutorizada->id]);
        $this->assertNull($this->impedimento());

        $this->nuevaVersion()->assertSessionHasNoErrors();
        $this->presentar()->assertSessionHasNoErrors();
        $this->flushSession();
        $this->decidir($this->sofia, 'rechazada', 'No procede.')->assertSessionHasNoErrors();
        $this->assertSame(['10000.00', $v1->id], [$this->autorizado(), $this->presupuesto()->versionAutorizada->id]);
        $this->assertSame([EstadoVersionPresupuesto::Aprobada, EstadoVersionPresupuesto::Devuelta, EstadoVersionPresupuesto::Rechazada],
            VersionPresupuesto::query()->orderBy('numero')->pluck('estado')->all());
        $this->assertNull($this->impedimento());
    }

    public function test_aprobar_v2_cambia_el_monto_autorizado_a_12000_una_sola_vez(): void
    {
        [$v1, $v2] = $this->v1AprobadaYv2Borrador();
        $this->presentar()->assertSessionHasNoErrors();
        $this->flushSession();
        $this->decidir($this->sofia, 'aprobada')->assertSessionHasNoErrors();
        $this->assertSame(['12000.00', $v2->id], [$this->autorizado(), $this->presupuesto()->versionAutorizada->id]);
        $this->assertSame([EstadoVersionPresupuesto::Aprobada, ['10000.00']], [$v1->fresh()->estado, $this->importes($v1)]);

        $cambio = json_decode(DB::table('eventos_auditoria')->where('accion', 'presupuesto.version_autorizada_cambiada')->orderByDesc('id')->value('valores'), true);
        $this->assertSame(['antes' => $v1->id, 'despues' => $v2->id], $cambio['version_autorizada_id']);

        // Reenviar la misma decisión no genera otra autorización.
        $this->decidir($this->sofia, 'aprobada')->assertSessionHasErrors('decision');
        $this->assertSame(2, DB::table('eventos_auditoria')->where('accion', 'presupuesto.aprobado')->count());
        $this->assertSame(2, SolicitudAutorizacion::query()->where('estado', EstadoSolicitudAutorizacion::Aprobada->value)->count());
    }

    public function test_decidir_una_solicitud_superada_se_rechaza_sin_modificar_el_presupuesto(): void
    {
        [$v1] = $this->v1AprobadaYv2Borrador();
        $this->presentar()->assertSessionHasNoErrors();
        $this->flushSession();
        $solicitudV1 = $v1->solicitud;
        $partidas = PartidaPresupuesto::query()->orderBy('id')->get(['id', 'importe'])->toArray();

        $this->actingAs($this->sofia)->patch(route('operaciones.autorizaciones.decidir', [$this->operacion, $solicitudV1->id]), ['decision' => 'rechazada', 'motivo' => 'Intento sobre V1.'])
            ->assertSessionHasErrors('decision');
        try {
            app(DecidirAutorizacion::class)->ejecutar($this->sofia, $this->operacion, $solicitudV1, EstadoSolicitudAutorizacion::Aprobada, null);
            $this->fail('La solicitud superada no debía decidirse.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('decision', $error->errors());
        }
        $this->assertSame([EstadoVersionPresupuesto::Aprobada, EstadoSolicitudAutorizacion::Aprobada], [$v1->fresh()->estado, $solicitudV1->fresh()->estado]);
        $this->assertSame(EstadoVersionPresupuesto::Presentada, $this->vigente()->estado);
        $this->assertSame($partidas, PartidaPresupuesto::query()->orderBy('id')->get(['id', 'importe'])->toArray());
        $this->assertSame('10000.00', $this->autorizado());
    }

    public function test_orden_en_ejecucion_no_cambia_retroactivamente_con_una_propuesta_nueva(): void
    {
        $this->autorizarAlcanceVigente($this->operacion);
        [$v1] = $this->v1AprobadaYv2Borrador();
        $this->pasarA('en_ejecucion')->assertSessionHasNoErrors();
        $this->presentar()->assertSessionHasNoErrors();
        $this->flushSession();
        $this->decidir($this->sofia, 'rechazada', 'No procede.')->assertSessionHasNoErrors();

        $this->assertSame(EstadoOperacion::EnEjecucion, $this->operacion->fresh()->estado);
        $this->assertNull(app(AutorizacionOrden::class)->impedimentoParaContinuar($this->operacion->fresh()));
        $this->assertSame(['10000.00', $v1->id], [$this->autorizado(), $this->presupuesto()->versionAutorizada->id]);
        $this->assertSame(1, DB::table('operacion_transiciones')->where('operacion_id', $this->operacion->id)->where('estado_nuevo', 'en_ejecucion')->count());
    }

    public function test_la_aprobacion_presupuestaria_nunca_sustituye_la_autorizacion_tecnica(): void
    {
        $this->aprobado(['10000']);
        $this->assertSame('10000.00', $this->autorizado());
        $this->assertStringNotContainsString('presupuesto', (string) $this->impedimento());
        $this->assertNotNull($this->impedimento());
        $this->pasarA('en_ejecucion')->assertSessionHasErrors('estado');
        $this->assertSame(EstadoOperacion::Planificada, $this->operacion->fresh()->estado);

        // Una autorización técnica desactualizada tampoco se suple con el presupuesto aprobado.
        $this->autorizarAlcanceVigente($this->operacion);
        $this->tarea->forceFill(['fecha_limite' => '2026-12-12'])->save();
        $this->assertNotNull($this->impedimento());
        $this->pasarA('en_ejecucion')->assertSessionHasErrors('estado');
    }

    public function test_seguridad_del_aprobador_al_momento_efectivo_de_decidir(): void
    {
        $this->v1AprobadaYv2Borrador();
        $this->presentar()->assertSessionHasNoErrors();
        $solicitud = SolicitudAutorizacion::query()->orderByDesc('id')->firstOrFail();
        $decidir = fn ($actor) => app(DecidirAutorizacion::class)->ejecutar($actor, $this->operacion, $solicitud, EstadoSolicitudAutorizacion::Aprobada, null);

        // Quien preparó/presentó y supervisa la orden, aunque se le designe aprobadora, y el Administrador: denegados.
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $this->laura->id]);
        foreach ([$this->laura, $this->admin] as $actor) {
            try {
                $decidir($actor);
                $this->fail("{$actor->name} no debía decidir.");
            } catch (AuthorizationException) {
            }
        }
        // Designación revocada entre la presentación y la decisión.
        $this->actingAs($this->admin)->patch(route('areas.aprobadores.revocar', [$this->area, $this->sofia]))->assertSessionHasNoErrors();
        $designacion = DesignacionEconomica::query()->where('user_id', $this->sofia->id)
            ->where('facultad', 'aprobador')->firstOrFail();
        app(GestionarDesignacionEconomica::class)->revocar(
            $this->admin, $designacion, 'Revocación económica antes de decidir la versión.');
        try {
            $decidir($this->sofia);
            $this->fail('Una aprobadora revocada no debía decidir.');
        } catch (AuthorizationException) {
        }
        // Solicitud de otra orden usada desde esta: no se encuentra.
        $otra = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)
            ->create(['proceso_id' => $this->procesoOrden->id, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $this->expectException(ModelNotFoundException::class);
        try {
            app(DecidirAutorizacion::class)->ejecutar($this->sofia, $otra, $solicitud, EstadoSolicitudAutorizacion::Aprobada, null);
        } finally {
            $this->assertSame(EstadoVersionPresupuesto::Presentada, $this->vigente()->estado);
            $this->assertSame('10000.00', $this->autorizado());
        }
    }
}
