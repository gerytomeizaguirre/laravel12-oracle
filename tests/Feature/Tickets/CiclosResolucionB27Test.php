<?php

namespace Tests\Feature\Tickets;

use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoTicket;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Proceso;
use App\Models\RecepcionOrden;
use App\Models\RectificacionVerificacionTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Models\VerificacionTicket;
use App\Queries\Tickets\CiclosTicket;
use App\Queries\Tickets\IndicadoresTicket;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * B-27 (D-07 §4.4.4, §4.4.7 y §4.4.8; D-11 §2.2): primera verificación válida (conforme no rectificada) y ciclos de
 * resolución reconstruidos con los registros de B-19, B-20 y B-28. Laura gestiona tickets sin ser aprobadora; Elena,
 * Diego y Tomás son aprobadores (Elena supervisa además las órdenes); Pedro atiende; Sara reporta; Ana audita.
 */
class CiclosResolucionB27Test extends TestCase
{
    use ConAutorizacionTecnica, ContextoActivos, RefreshDatabase;

    private Area $area;

    private Proceso $proceso;

    private User $admin;

    private User $laura;

    private User $elena;

    private User $diego;

    private User $tomas;

    private User $pedro;

    private User $sara;

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $this->area->id]);
        $this->laura = $this->supervisor('Laura Gómez', false);
        $this->elena = $this->supervisor('Elena Ríos');
        $this->diego = $this->supervisor('Diego Morales');
        $this->tomas = $this->supervisor('Tomás Paz');
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->sara = User::factory()->rol('operador')->create(['name' => 'Sara Solicitante', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->pedro, $this->sara, $this->ana] as $persona) {
            $this->proceso->usuarios()->attach($persona, ['activo' => true]);
        }
    }

    private function supervisor(string $nombre, bool $aprobador = true): User
    {
        $usuario = User::factory()->rol('supervisor')->create(['name' => $nombre, 'area_id' => $this->area->id]);
        $this->area->supervisores()->attach($usuario->id);
        if ($aprobador) {
            $this->area->aprobadores()->attach($usuario->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        }
        $this->proceso->usuarios()->attach($usuario, ['activo' => true]);

        return $usuario;
    }

    private function registrar(): Ticket
    {
        $this->actingAs($this->sara)->post(route('tickets.store'), ['tipo' => 'falla', 'titulo' => 'Bomba sin presión',
            'descripcion' => 'La bomba principal no levanta presión en la red.', 'proceso_id' => $this->proceso->id,
            'subarea_id' => '', 'activo_id' => '', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

        return Ticket::query()->latest('id')->firstOrFail();
    }

    private function clasificarYAsignar(Ticket $ticket): Ticket
    {
        $this->actingAs($this->laura)->patch(route('tickets.clasificar', $ticket), ['version' => $ticket->fresh()->version, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('tickets.asignar', $ticket), ['version' => $ticket->fresh()->version, 'responsable_id' => $this->pedro->id])->assertSessionHasNoErrors();

        return $ticket->fresh();
    }

    private function iniciarAtencion(Ticket $ticket): Ticket
    {
        $this->actingAs($this->pedro)->patch(route('tickets.iniciar-atencion', $ticket), ['version' => $ticket->fresh()->version])->assertSessionHasNoErrors();

        return $ticket->fresh();
    }

    private function proponer(Ticket $ticket): TestResponse
    {
        return $this->actingAs($this->pedro)->post(route('tickets.resoluciones.store', $ticket), ['version' => $ticket->fresh()->version,
            'token_envio' => (string) Str::uuid(), 'solucion' => 'Se reemplazó el sello mecánico.', 'resultado' => 'La bomba levanta 4 bar.',
            'observaciones' => '']);
    }

    private function verificar(User $actor, Ticket $ticket, string $decision = 'conforme'): TestResponse
    {
        $ticket = $ticket->fresh();
        $resolucion = $ticket->resoluciones()->orderByDesc('numero')->firstOrFail();

        return $this->actingAs($actor)->patch(route('tickets.resoluciones.verificar', [$ticket, $resolucion]), ['version' => $ticket->version,
            'decision' => $decision, 'motivo' => $decision === 'devuelta' ? 'Falta la medición en el extremo de la red.' : null]);
    }

    private function proponerCierre(Ticket $ticket): TestResponse
    {
        return $this->actingAs($this->elena)->post(route('tickets.cierre-sin-intervencion.store', $ticket), [
            'version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid(),
            'motivo' => 'La presión medida en sitio es normal; el manómetro reportado estaba desconectado.',
            'comprobacion' => 'Medición con manómetro calibrado: 4 bar estables durante 30 minutos.',
            'archivo' => UploadedFile::fake()->create('acta.pdf', 12, 'application/pdf'),
        ]);
    }

    private function solicitarRectificacion(Ticket $ticket): TestResponse
    {
        return $this->actingAs($this->laura)->post(route('tickets.rectificaciones.store', $ticket->fresh()), [
            'version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid(),
            'motivo' => 'El acta de sitio muestra que la verificación aprobó un cierre sin medición real.',
            'archivo' => UploadedFile::fake()->create('acta.pdf', 12, 'application/pdf'),
        ]);
    }

    private function decidirRectificacion(User $actor, Ticket $ticket, string $decision = 'autorizada'): TestResponse
    {
        $ticket = $ticket->fresh();

        return $this->actingAs($actor)->patch(route('tickets.rectificaciones.decidir', [$ticket, $ticket->rectificaciones()->latest('id')->firstOrFail()]),
            ['version' => $ticket->version, 'decision' => $decision, 'motivo' => 'La evidencia aportada acredita el error.']);
    }

    private function reabrir(Ticket $ticket): TestResponse
    {
        return $this->actingAs($this->sara)->post(route('tickets.reaperturas.store', $ticket->fresh()), [
            'version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid(),
            'motivo' => 'La bomba vuelve a perder presión por la tarde, igual que antes.',
        ]);
    }

    /** Ticket atendido por Pedro y verificado conforme por Diego; deja el reloj tras la verificación. */
    private function cerrado(?Ticket $ticket = null): Ticket
    {
        $ticket = ($ticket ?? $this->registrar())->fresh();
        if ($ticket->estado === EstadoTicket::PendienteClasificacion) {
            $ticket = $this->iniciarAtencion($this->clasificarYAsignar($ticket));
        }
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();

        return $ticket->fresh();
    }

    private function tiempos(Ticket $ticket): array
    {
        return app(IndicadoresTicket::class)->calcular($ticket->fresh());
    }

    /** @return list<array{0: int, 1: string, 2: bool, 3: bool, 4: bool}> número, origen, abierto, válida, rectificada */
    private function resumen(Ticket $ticket): array
    {
        return array_map(fn (array $c) => [$c['numero'], $c['origen'], $c['abierto'], $c['valida'], $c['rectificada']],
            app(CiclosTicket::class)->ciclos($ticket->fresh()));
    }

    private function primeraValida(Ticket $ticket): ?int
    {
        return app(CiclosTicket::class)->primeraVerificacionValida($ticket->fresh())?->id;
    }

    public function test_ciclo_ordinario_con_devolucion_mide_la_primera_verificacion_valida(): void
    {
        $ticket = $this->clasificarYAsignar($this->registrar());
        $this->travel(30)->minutes();
        $ticket = $this->iniciarAtencion($ticket);
        $this->travel(90)->minutes();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->travel(15)->minutes();
        $this->verificar($this->diego, $ticket, 'devuelta')->assertSessionHasNoErrors();
        // Abierto con una devolución: sin resolución verificada todavía y un único ciclo en curso.
        $this->assertSame([null, null, 1], [$this->tiempos($ticket)['resolucion'], $this->primeraValida($ticket), $this->tiempos($ticket)['devoluciones']]);
        $this->assertSame([[1, CiclosTicket::ORIGEN_REGISTRO, true, false, false]], $this->resumen($ticket));
        $this->travel(45)->minutes();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->travel(60)->minutes();
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();

        $conforme = VerificacionTicket::query()->where('ticket_id', $ticket->id)->where('decision', 'conforme')->sole();
        $this->assertSame($conforme->id, $this->primeraValida($ticket));
        $this->assertSame(['abierto' => false, 'atencion' => 30, 'resolucion' => 180, 'verificacion_valida' => 240, 'cierre' => 240,
            'primera_propuesta' => 120, 'devoluciones' => 1, 'reaperturas' => 0, 'rectificaciones' => 0, 'ciclos' => 1,
            'cierre_sin_intervencion' => false], $this->tiempos($ticket));
        $ciclo = app(CiclosTicket::class)->ciclos($ticket->fresh())[0];
        $this->assertSame([CiclosTicket::ORIGEN_REGISTRO, 2, 1, $conforme->id, 1, false],
            [$ciclo['origen'], $ciclo['verificaciones'], $ciclo['devoluciones'], $ciclo['verificacion_id'], $ciclo['ciclo_verificacion'], $ciclo['sin_intervencion']]);
        $this->assertTrue($ciclo['inicio']->equalTo($ticket->created_at));
        $this->assertTrue($ciclo['fin']->equalTo($conforme->created_at));
        $this->actingAs($this->laura)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSee(['Hasta la resolución verificada', '180 min', 'Primera verificación válida: 240 min', 'Devoluciones: 1', 'Rectificaciones: 0',
                'Ciclos de resolución (1)', 'Registro del ticket', 'Conforme válida'])
            ->assertDontSee('data-cierre-sin-intervencion', false);
    }

    public function test_rectificacion_autorizada_desplaza_la_primera_verificacion_valida_y_conserva_la_rectificada(): void
    {
        $ticket = $this->clasificarYAsignar($this->registrar());
        $ticket = $this->iniciarAtencion($ticket);
        $this->travel(60)->minutes();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->travel(60)->minutes();
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();
        $original = VerificacionTicket::query()->where('ticket_id', $ticket->id)->sole();
        $this->assertSame([60, 120], [$this->tiempos($ticket)['resolucion'], $this->tiempos($ticket)['verificacion_valida']]);

        $this->travel(1)->days();
        $this->solicitarRectificacion($ticket)->assertSessionHasNoErrors();
        $this->decidirRectificacion($this->tomas, $ticket)->assertSessionHasNoErrors();
        // Reenvío de la decisión: no crea otro ciclo.
        $this->decidirRectificacion($this->tomas, $ticket)->assertSessionHasErrors();
        // Rectificada y pendiente de nueva verificación: ya no hay resolución verificada válida.
        $this->assertNull($this->primeraValida($ticket));
        $this->assertSame([null, null, null, 1], [$this->tiempos($ticket)['resolucion'], $this->tiempos($ticket)['verificacion_valida'],
            $this->tiempos($ticket)['cierre'], $this->tiempos($ticket)['rectificaciones']]);
        $this->assertSame([[1, CiclosTicket::ORIGEN_REGISTRO, false, false, true], [2, 'rectificacion', true, false, false]], $this->resumen($ticket));

        // Nueva verificación devuelta (ciclo 2) y nueva propuesta verificada conforme: esa es la primera válida.
        $this->travel(30)->minutes();
        $this->verificar($this->elena, $ticket, 'devuelta')->assertSessionHasNoErrors();
        $this->travel(30)->minutes();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->travel(30)->minutes();
        $this->verificar($this->elena, $ticket)->assertSessionHasNoErrors();
        $nueva = VerificacionTicket::query()->where('ticket_id', $ticket->id)->latest('id')->firstOrFail();
        $this->assertSame($nueva->id, $this->primeraValida($ticket));
        $minutos = (int) $ticket->created_at->diffInMinutes($nueva->created_at);
        $tiempos = $this->tiempos($ticket);
        $this->assertSame([$minutos - 30, $minutos, $minutos, 1, 1, 2], [$tiempos['resolucion'], $tiempos['verificacion_valida'], $tiempos['cierre'],
            $tiempos['devoluciones'], $tiempos['rectificaciones'], $tiempos['ciclos']]);
        $ciclos = app(CiclosTicket::class)->ciclos($ticket->fresh());
        $this->assertSame([[1, CiclosTicket::ORIGEN_REGISTRO, false, false, true], [2, 'rectificacion', false, true, false]], $this->resumen($ticket));
        $this->assertSame([2, 1], [$ciclos[1]['verificaciones'], $ciclos[1]['devoluciones']]);
        $this->assertNotNull($ciclos[1]['reapertura_id']);
        // La verificación rectificada se conserva íntegra para auditoría.
        $this->assertTrue($original->fresh()->rectificada());
        $this->assertSame('conforme', $original->fresh()->decision->value);
        $this->actingAs($this->ana)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSee(['Ciclos de resolución (2)', 'Conforme, rectificada', 'Rectificación autorizada de la verificación', 'Rectificaciones: 1']);
    }

    public function test_rectificacion_rechazada_no_altera_la_primera_verificacion_valida(): void
    {
        $ticket = $this->cerrado();
        $antes = $this->tiempos($ticket);
        $this->solicitarRectificacion($ticket)->assertSessionHasNoErrors();
        $this->decidirRectificacion($this->tomas, $ticket, 'rechazada')->assertSessionHasNoErrors();
        $this->assertSame($antes, $this->tiempos($ticket));
        $this->assertSame([[1, CiclosTicket::ORIGEN_REGISTRO, false, true, false]], $this->resumen($ticket));
        $this->assertSame(0, $this->tiempos($ticket)['rectificaciones']);
    }

    public function test_reapertura_del_solicitante_no_borra_la_resolucion_anterior(): void
    {
        $ticket = $this->cerrado();
        $primera = VerificacionTicket::query()->where('ticket_id', $ticket->id)->sole();
        $antes = $this->tiempos($ticket);
        $this->travel(2)->days();
        $this->reabrir($ticket)->assertSessionHasNoErrors();

        // Reabierto: la verificación deja de sostener el cierre, pero sigue siendo la primera válida (no se rectificó).
        $tiempos = $this->tiempos($ticket);
        $this->assertSame([true, null, $antes['resolucion'], $antes['verificacion_valida'], 1],
            [$tiempos['abierto'], $tiempos['cierre'], $tiempos['resolucion'], $tiempos['verificacion_valida'], $tiempos['reaperturas']]);
        $this->assertSame($primera->id, $this->primeraValida($ticket));
        $this->assertSame([[1, CiclosTicket::ORIGEN_REGISTRO, false, true, false], [2, 'solicitante', true, false, false]], $this->resumen($ticket));

        // Nuevo cierre: dos ciclos válidos; la primera verificación válida sigue siendo la del primer ciclo.
        $this->travel(3)->hours();
        $this->cerrado($ticket);
        $this->assertSame($primera->id, $this->primeraValida($ticket));
        $this->assertSame([[1, CiclosTicket::ORIGEN_REGISTRO, false, true, false], [2, 'solicitante', false, true, false]], $this->resumen($ticket));
        $tiempos = $this->tiempos($ticket);
        $this->assertSame([$antes['resolucion'], 2], [$tiempos['resolucion'], $tiempos['ciclos']]);
        $this->assertGreaterThan($tiempos['verificacion_valida'], $tiempos['cierre']);

        // Rectificar la verificación vigente (segundo cierre) no afecta a la primera, que no se rectificó.
        $this->solicitarRectificacion($ticket)->assertSessionHasNoErrors();
        $this->decidirRectificacion($this->tomas, $ticket)->assertSessionHasNoErrors();
        $this->assertSame($primera->id, $this->primeraValida($ticket));
        $this->assertSame([[1, CiclosTicket::ORIGEN_REGISTRO, false, true, false], [2, 'solicitante', false, false, true],
            [3, 'rectificacion', true, false, false]], $this->resumen($ticket));
    }

    public function test_cierre_sin_intervencion_queda_fuera_de_la_primera_atencion_y_cuenta_para_la_resolucion(): void
    {
        $ticket = $this->registrar();
        $this->travel(20)->minutes();
        $this->proponerCierre($ticket)->assertSessionHasNoErrors();
        $this->travel(40)->minutes();
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();
        $tiempos = $this->tiempos($ticket);
        $this->assertSame([null, 20, 60, true, 1], [$tiempos['atencion'], $tiempos['resolucion'], $tiempos['verificacion_valida'],
            $tiempos['cierre_sin_intervencion'], $tiempos['ciclos']]);
        $this->assertTrue(app(CiclosTicket::class)->ciclos($ticket->fresh())[0]['sin_intervencion']);
        $this->actingAs($this->laura)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSee('data-cierre-sin-intervencion', false)->assertSee('Conforme válida · sin intervención');

        // Devuelto al trámite y resuelto con atención: ya no es un cierre sin intervención.
        $otro = $this->registrar();
        $this->proponerCierre($otro)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $otro, 'devuelta')->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::PendienteClasificacion, $otro->fresh()->estado);
        $this->cerrado($otro);
        $tiempos = $this->tiempos($otro);
        $this->assertSame([false, 1, 1], [$tiempos['cierre_sin_intervencion'], $tiempos['devoluciones'], $tiempos['ciclos']]);
        $this->assertNotNull($tiempos['atencion']);

        // Cierre sin intervención rectificado: la nueva verificación conforme mantiene la marca sobre la misma propuesta.
        $this->solicitarRectificacion($ticket)->assertSessionHasNoErrors();
        $this->decidirRectificacion($this->tomas, $ticket)->assertSessionHasNoErrors();
        $this->verificar($this->tomas, $ticket)->assertSessionHasNoErrors();
        $tiempos = $this->tiempos($ticket);
        $this->assertSame([true, 20, 2, null], [$tiempos['cierre_sin_intervencion'], $tiempos['resolucion'], $tiempos['ciclos'], $tiempos['atencion']]);
    }

    public function test_reapertura_por_conformidad_invalidada_se_reconoce_como_ciclo_sin_rectificar(): void
    {
        $ticket = $this->clasificarYAsignar($this->registrar());
        $this->actingAs($this->laura)->post(route('tickets.derivar-correctivo', $ticket), ['version' => $ticket->version,
            'supervisor_id' => $this->elena->id, 'fecha_inicio' => '2027-03-01', 'fecha_limite' => '2027-03-03'])->assertSessionHasNoErrors();
        $orden = OrdenCorrectiva::query()->where('ticket_id', $ticket->id)->sole()->operacion;
        $ticket = $this->iniciarAtencion($ticket);
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->travelTo(CarbonImmutable::create(2027, 3, 2, 12, 0, 0, Operacion::ZONA));
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), [
            'tipo' => 'correctiva', 'resultado' => 'resuelta', 'ejecutor_id' => $this->pedro->id,
            'inicio_real' => '2027-03-01T10:00', 'fin_real' => '2027-03-01T11:30', 'indisponibilidad_minutos' => '90',
            'falla_detectada' => 'Sello mecánico desgastado.', 'diagnostico' => 'Fuga en el sello que impide cebar la bomba.',
            'trabajo_realizado' => 'Cambio del sello mecánico y purga de la línea.', 'observaciones' => '', 'recomendaciones' => '',
        ])->assertSessionHasNoErrors();
        $orden->actividades()->update(['estado' => EstadoActividad::Completada->value, 'fecha_completada' => now()]);
        $this->actingAs($this->elena)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = RecepcionOrden::query()->where('operacion_id', $orden->id)->orderByDesc('numero')->firstOrFail();
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();
        $primera = VerificacionTicket::query()->where('ticket_id', $ticket->id)->sole();

        // La orden vuelve a ejecución y el verificador reabre por conformidad invalidada (sin registro de ciclo B-19/B-28).
        $this->travel(1)->hours();
        $this->actingAs($this->elena)->patch(route('operaciones.estado', $orden), ['estado' => 'en_ejecucion', 'motivo' => 'Se detectó vibración residual en la bomba.'])->assertSessionHasNoErrors();
        $this->actingAs($this->diego)->patch(route('tickets.reabrir', $ticket->fresh()), ['version' => $ticket->fresh()->version, 'motivo' => 'La orden volvió a ejecución por vibración.'])->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('reaperturas_ticket')->where('ticket_id', $ticket->id)->count());

        $ciclos = app(CiclosTicket::class)->ciclos($ticket->fresh());
        $this->assertSame([[1, CiclosTicket::ORIGEN_REGISTRO, false, true, false], [2, CiclosTicket::ORIGEN_INVALIDADA, true, false, false]], $this->resumen($ticket));
        $this->assertNull($ciclos[1]['reapertura_id']);
        $this->assertNotNull($ciclos[1]['inicio']);
        // Regla literal de D-07 §4.4.8: no fue rectificada, así que sigue siendo la primera verificación válida.
        $this->assertSame($primera->id, $this->primeraValida($ticket));
        $this->assertSame([1, 0, 2], [$this->tiempos($ticket)['reaperturas'], $this->tiempos($ticket)['rectificaciones'], $this->tiempos($ticket)['ciclos']]);
        $this->actingAs($this->diego)->get(route('tickets.show', $ticket))->assertOk()->assertSee('Conformidad invalidada (reabierta por el verificador)');
    }

    public function test_consulta_agregada_coincide_con_el_calculo_por_ticket_y_respeta_la_poblacion(): void
    {
        $ordinario = $this->cerrado();
        $rectificado = $this->cerrado();
        $this->solicitarRectificacion($rectificado)->assertSessionHasNoErrors();
        $this->decidirRectificacion($this->tomas, $rectificado)->assertSessionHasNoErrors();
        $this->verificar($this->elena, $rectificado)->assertSessionHasNoErrors();
        $pendiente = $this->cerrado();
        $this->solicitarRectificacion($pendiente)->assertSessionHasNoErrors();
        $this->decidirRectificacion($this->tomas, $pendiente)->assertSessionHasNoErrors();
        $reabierto = $this->cerrado();
        $this->reabrir($reabierto)->assertSessionHasNoErrors();
        $sinIntervencion = $this->registrar();
        $this->proponerCierre($sinIntervencion)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $sinIntervencion)->assertSessionHasNoErrors();
        $abierto = $this->registrar();

        $ciclos = app(CiclosTicket::class);
        $esperado = collect([$ordinario, $rectificado, $pendiente, $reabierto, $sinIntervencion, $abierto])
            ->mapWithKeys(fn (Ticket $t) => [$t->id => $this->primeraValida($t)])->filter()->sort()->values()->all();
        $this->assertCount(4, $esperado);
        $this->assertSame($esperado, $ciclos->primerasVerificacionesValidas(Ticket::query())->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
        // Una sola consulta para toda la población, sin cargar los tickets.
        DB::enableQueryLog();
        $ciclos->primerasVerificacionesValidas(Ticket::query()->visiblePara($this->ana))->get();
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
        // La población la acota el llamador: el Operador solo ve los tickets que atendió (no el sin intervención ni el abierto).
        $visibles = $ciclos->primerasVerificacionesValidas(Ticket::query()->visiblePara($this->pedro))->pluck('ticket_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $this->assertSame([$ordinario->id, $rectificado->id, $reabierto->id], $visibles);
        $this->assertSame([], $ciclos->primerasVerificacionesValidas(Ticket::query()->visiblePara($this->sofiaAjena()))->pluck('id')->all());
    }

    public function test_acceso_revocacion_proceso_inactivo_e_idor_sin_nuevas_rutas(): void
    {
        $ticket = $this->cerrado();
        $sinIntervencion = $this->registrar();
        $this->proponerCierre($sinIntervencion)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $sinIntervencion)->assertSessionHasNoErrors();
        foreach ([$this->laura, $this->diego, $this->ana, $this->admin, $this->pedro, $this->sara] as $actor) {
            $this->actingAs($actor)->get(route('tickets.show', $ticket))->assertOk()->assertSee('data-ciclos-resolucion', false);
        }
        // IDOR: el Operador que no reportó ni atendió el cierre sin intervención no ve sus ciclos; tampoco quien es de otra área.
        $this->actingAs($this->pedro)->get(route('tickets.show', $sinIntervencion))->assertForbidden();
        $this->actingAs($this->sofiaAjena())->get(route('tickets.show', $ticket))->assertForbidden();
        // Revocación de la asignación al proceso.
        DB::table('proceso_usuario')->where('proceso_id', $this->proceso->id)->where('user_id', $this->ana->id)->update(['activo' => false]);
        $this->actingAs($this->ana)->get(route('tickets.show', $ticket))->assertForbidden();
        $this->ana->forceFill(['activo' => false])->save();
        // Proceso inactivo: el historial y sus ciclos siguen consultables para quien conserva acceso.
        $this->actingAs($this->admin)->patch(route('procesos.desactivar', $this->proceso), ['motivo' => 'El proceso se fusiona con otro de la misma área.'])->assertSessionHasNoErrors();
        $this->actingAs($this->diego)->get(route('tickets.show', $ticket))->assertOk()->assertSee(['Ciclos de resolución (1)', 'Conforme válida']);
        $this->assertSame(1, $this->tiempos($ticket)['ciclos']);
    }

    public function test_calculo_de_solo_lectura_sin_consultas_por_ciclo_ni_cambios_en_el_historial(): void
    {
        $ticket = $this->cerrado();
        $this->reabrir($ticket)->assertSessionHasNoErrors();
        $this->cerrado($ticket);
        $this->solicitarRectificacion($ticket)->assertSessionHasNoErrors();
        $this->decidirRectificacion($this->tomas, $ticket)->assertSessionHasNoErrors();
        $this->verificar($this->elena, $ticket)->assertSessionHasNoErrors();
        $this->assertSame(3, $this->tiempos($ticket)['ciclos']);

        $huella = fn () => [DB::table('eventos_auditoria')->where('entidad_id', $ticket->id)->where('entidad_tipo', 'ticket')->count(), DB::table('verificaciones_ticket')->where('ticket_id', $ticket->id)->orderBy('id')->get()->toJson(),
            DB::table('reaperturas_ticket')->where('ticket_id', $ticket->id)->orderBy('id')->get()->toJson(),
            DB::table('rectificaciones_verificacion_ticket')->where('ticket_id', $ticket->id)->orderBy('id')->get()->toJson(),
            DB::table('tickets')->where('id', $ticket->id)->first()->version];
        $antes = $huella();
        // Precarga en el controlador: las consultas a ciclos y rectificaciones no crecen con el número de ciclos.
        $consultas = function (Ticket $t): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->laura)->get(route('tickets.show', $t))->assertOk();
            $total = collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/from "(reaperturas_ticket|rectificaciones_verificacion_ticket|verificaciones_ticket)"/', $q['query']))->count();
            DB::disableQueryLog();

            return $total;
        };
        $this->actingAs($this->laura)->get(route('tickets.show', $ticket))->assertOk()->assertSee('Ciclos de resolución (3)');
        $tresCiclos = $consultas($ticket);
        $unCiclo = $consultas($this->cerrado());
        $this->assertSame($unCiclo, $tresCiclos);
        app(IndicadoresTicket::class)->calcular($ticket->fresh());
        app(CiclosTicket::class)->ciclos($ticket->fresh());
        $this->assertSame($antes, $huella());
        // Reenvío de la última verificación: idempotente, sin un ciclo más.
        $ultima = VerificacionTicket::query()->where('ticket_id', $ticket->id)->latest('id')->firstOrFail();
        $this->actingAs($this->elena)->patch(route('tickets.resoluciones.verificar', [$ticket, $ultima->resolucion_ticket_id]),
            ['version' => $ticket->fresh()->version - 1, 'decision' => 'conforme'])->assertSessionHasNoErrors();
        $this->assertSame([3, $antes[1]], [$this->tiempos($ticket)['ciclos'], DB::table('verificaciones_ticket')->where('ticket_id', $ticket->id)->orderBy('id')->get()->toJson()]);
        $this->assertSame(1, RectificacionVerificacionTicket::query()->count());
    }

    private function sofiaAjena(): User
    {
        $otra = Area::factory()->create();
        $sofia = User::factory()->rol('supervisor')->create(['name' => 'Sofía Ajena', 'area_id' => $otra->id]);
        $otra->supervisores()->attach($sofia->id);

        return $sofia;
    }
}
