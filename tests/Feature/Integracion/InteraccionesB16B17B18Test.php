<?php

namespace Tests\Feature\Integracion;

use App\Actions\Recursos\SolicitarPrestamoRecurso;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoTicket;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Reserva;
use App\Models\SolicitudPrestamoRecurso;
use App\Models\Ticket;
use App\Queries\Dashboard\CentroMando;
use App\Queries\Recursos\DisponibilidadRecurso;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Feature\Recursos\ContextoRecursos;
use Tests\TestCase;

/**
 * Integración B-16/B-17/B-18: la continuidad de tickets en un proceso inactivo no habilita préstamos ni reservas
 * nuevas; las solicitudes pendientes no ocupan capacidad ni alteran indicadores; el Administrador no adquiere
 * facultades operativas; la auditoría del préstamo conserva el identificador de la solicitud y la reversión de la
 * migración B-17 no borra historia.
 */
class InteraccionesB16B17B18Test extends TestCase
{
    use ContextoRecursos, RefreshDatabase;

    private Proceso $origen;

    private Proceso $destino;

    private Operacion $orden;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->prepararRecursos();
        $this->origen = (new Proceso)->forceFill(['codigo' => 'PR-ORIGEN', 'nombre' => 'Origen', 'area_id' => $this->area->id, 'activo' => true]);
        $this->origen->save();
        $this->destino = (new Proceso)->forceFill(['codigo' => 'PR-DESTINO', 'nombre' => 'Destino', 'area_id' => $this->area->id, 'activo' => true]);
        $this->destino->save();
        $this->laura->procesos()->attach([$this->origen->id => ['activo' => true], $this->destino->id => ['activo' => true]]);
        $this->pedro->procesos()->attach([$this->destino->id => ['activo' => true]]);
        $this->taladro->forceFill(['proceso_id' => $this->origen->id])->save();
        $this->orden = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnEjecucion)
            ->create(['proceso_id' => $this->destino->id, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
    }

    private function datos(?int $operacionId = null): array
    {
        return ['codigo_recurso' => $this->taladro->codigo, 'operacion_id' => $operacionId ?? $this->orden->id, 'cantidad' => 1,
            'inicio' => CarbonImmutable::parse('2026-12-02 14:00:00', 'UTC'), 'fin' => CarbonImmutable::parse('2026-12-02 18:00:00', 'UTC'),
            'finalidad' => 'Apoyo temporal a la operación de destino', 'token_envio' => (string) Str::uuid()];
    }

    public function test_continuidad_en_proceso_inactivo_no_habilita_prestamos_ni_reservas_nuevas(): void
    {
        $ticket = (new Ticket)->forceFill(['codigo' => 'TCK-B18-B17', 'token_envio' => (string) Str::uuid(), 'tipo' => 'falla',
            'titulo' => 'Falla previa', 'descripcion' => 'Registrada antes de inactivar el proceso.', 'proceso_id' => $this->destino->id,
            'creado_por_id' => $this->laura->id, 'estado' => EstadoTicket::Asignado, 'prioridad' => 'alta', 'responsable_id' => $this->pedro->id,
            'clasificado_at' => now(), 'version' => 3]);
        $ticket->save();
        $this->travel(1)->minutes();
        $this->actingAs($this->admin)->patch(route('procesos.desactivar', $this->destino), ['motivo' => 'Proceso fusionado con otro del área.'])
            ->assertSessionHasNoErrors();
        $this->travel(1)->minutes();

        // B-18: el ticket anterior continúa.
        $this->actingAs($this->pedro)->patch(route('tickets.iniciar-atencion', $ticket), ['version' => 3])->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::EnAtencion, $ticket->fresh()->estado);
        // B-17: la orden del proceso inactivo no es destino válido de préstamo ni de reserva ordinaria.
        $this->assertThrows(fn () => app(SolicitarPrestamoRecurso::class)->ejecutar($this->laura, $this->datos()), ValidationException::class);
        $this->actingAs($this->laura)->post(route('recursos.reservas.store', $this->andamios), $this->datosReserva(['operacion_id' => $this->orden->id]))
            ->assertSessionHasErrors();
        $this->assertSame([0, 0], [SolicitudPrestamoRecurso::query()->count(), Reserva::query()->count()]);
        $this->assertFalse($this->destino->fresh()->activo, 'Ningún acto reactiva el proceso.');

        // B-16: la orden del proceso inactivo sigue contando como pendiente para quien conserva acceso (historia vigente).
        $centro = app(CentroMando::class)->consultar($this->laura, null, $this->destino->id, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'));
        $this->assertSame(1, $centro['trabajo']['pendientes']);
        $this->assertSame(1, $centro['oficiales']['tickets']['abiertos']);
    }

    public function test_recurso_de_proceso_inactivo_no_se_presta_y_la_solicitud_pendiente_no_ocupa_capacidad_ni_indicadores(): void
    {
        $antes = app(CentroMando::class)->consultar($this->laura, null, null, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'));
        $solicitud = app(SolicitarPrestamoRecurso::class)->ejecutar($this->laura, $this->datos());
        $evento = DB::table('eventos_auditoria')->where('accion', 'recurso.prestamo_solicitado')->sole();
        $this->assertSame($solicitud->id, json_decode($evento->valores, true)['solicitud_prestamo_id']['despues'], 'La auditoría conserva la solicitud.');
        $this->assertSame(['solicitud_prestamo'], json_decode($evento->campos, true));
        $this->assertSame(1, app(DisponibilidadRecurso::class)->consultar($this->taladro->fresh(), $this->datos()['inicio'], $this->datos()['fin'], 1)['disponible']);
        $despues = app(CentroMando::class)->consultar($this->laura, null, null, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'));
        $this->assertSame([$antes['trabajo'], $antes['oficiales']], [$despues['trabajo'], $despues['oficiales']]);

        $this->origen->forceFill(['activo' => false])->save();
        $this->assertThrows(fn () => app(SolicitarPrestamoRecurso::class)->ejecutar($this->laura, $this->datos()), ValidationException::class);
        $this->assertSame(1, SolicitudPrestamoRecurso::query()->count(), 'La solicitud previa se conserva sin cambios.');
        $this->assertSame('pendiente', $solicitud->fresh()->estado);
    }

    public function test_administrador_auditor_y_otra_area_sin_facultades_ni_idor(): void
    {
        app(SolicitarPrestamoRecurso::class)->ejecutar($this->laura, $this->datos());
        foreach ([$this->admin, $this->auditor, $this->pedro] as $actor) {
            $this->assertThrows(fn () => app(SolicitarPrestamoRecurso::class)->ejecutar($actor, $this->datos()), AuthorizationException::class);
            $this->actingAs($actor)->get(route('prestamos.index'))->assertForbidden();
        }
        // Otra área: no ve solicitudes ajenas ni puede solicitar para una orden ajena; Laura tampoco para la de Diego.
        $this->actingAs($this->otroSupervisor)->get(route('prestamos.index'))->assertOk()->assertDontSee($this->taladro->codigo);
        $this->assertThrows(fn () => app(SolicitarPrestamoRecurso::class)->ejecutar($this->otroSupervisor, $this->datos()), AuthorizationException::class);
        $this->assertThrows(fn () => app(SolicitarPrestamoRecurso::class)->ejecutar($this->laura, ['codigo_recurso' => $this->ajeno->codigo] + $this->datos($this->otraOperacion->id)),
            AuthorizationException::class);
        // Acceso revocado al proceso de destino: se revalida en el servidor.
        DB::table('proceso_usuario')->where('proceso_id', $this->destino->id)->where('user_id', $this->laura->id)->update(['activo' => false]);
        $this->assertThrows(fn () => app(SolicitarPrestamoRecurso::class)->ejecutar($this->laura->fresh(), $this->datos()), AuthorizationException::class);
        $this->assertSame(1, SolicitudPrestamoRecurso::query()->count());
        $this->assertSame(0, Reserva::query()->count());
    }

    public function test_reversion_de_la_migracion_b17_no_borra_solicitudes(): void
    {
        $migracion = require base_path('database/migrations/2028_06_01_000001_solicitudes_prestamo_recursos_b17.php');
        app(SolicitarPrestamoRecurso::class)->ejecutar($this->laura, $this->datos());
        $this->assertThrows(fn () => $migracion->down(), RuntimeException::class);
        $this->assertSame(1, SolicitudPrestamoRecurso::query()->count());

        DB::table('solicitudes_prestamo_recurso')->delete();
        $migracion->down();
        $this->assertFalse(Schema::hasTable('solicitudes_prestamo_recurso'));
        $migracion->up();
        $this->assertTrue(Schema::hasTable('solicitudes_prestamo_recurso'));
    }
}
