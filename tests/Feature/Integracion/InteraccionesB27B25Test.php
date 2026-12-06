<?php

namespace Tests\Feature\Integracion;

use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoTicket;
use App\Models\Activo;
use App\Models\Area;
use App\Models\IntervencionMantenimiento;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\PeriodoIndisponibilidad;
use App\Models\Proceso;
use App\Models\RecepcionOrden;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Tickets\CiclosTicket;
use App\Queries\Tickets\IndicadoresTicket;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * Integración B-27 (ciclos de resolución y primera verificación válida) y B-25 (períodos de indisponibilidad): los
 * períodos de un activo no alteran los ciclos ni los tiempos de sus tickets, los minutos manuales de intervenciones
 * anteriores no se suman a los períodos, y ninguno de los dos módulos concede actos al Administrador, al Auditor, a
 * asignaciones revocadas ni a procesos inactivos. Elena, Diego y Tomás son Supervisores aprobadores del proceso;
 * Laura gestiona tickets; Pedro atiende; Sara reporta; Ana audita.
 */
class InteraccionesB27B25Test extends TestCase
{
    use ConAutorizacionTecnica, ContextoActivos, RefreshDatabase;

    private Area $area;

    private Proceso $proceso;

    private Activo $equipo;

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
        $this->equipo = $this->activo($this->proceso, $this->tipo([$this->proceso]));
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
            'subarea_id' => '', 'activo_id' => $this->equipo->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

        return Ticket::query()->latest('id')->firstOrFail();
    }

    private function asignado(Ticket $ticket): Ticket
    {
        $this->actingAs($this->laura)->patch(route('tickets.clasificar', $ticket), ['version' => $ticket->fresh()->version, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('tickets.asignar', $ticket), ['version' => $ticket->fresh()->version, 'responsable_id' => $this->pedro->id])->assertSessionHasNoErrors();

        return $ticket->fresh();
    }

    private function iniciar(Ticket $ticket): Ticket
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

    private function verificar(User $actor, Ticket $ticket): TestResponse
    {
        $ticket = $ticket->fresh();

        return $this->actingAs($actor)->patch(route('tickets.resoluciones.verificar', [$ticket, $ticket->resoluciones()->orderByDesc('numero')->firstOrFail()]),
            ['version' => $ticket->version, 'decision' => 'conforme', 'motivo' => null]);
    }

    private function abrirPeriodo(User $actor, string $causa = 'Bomba detenida por fuga en el sello'): TestResponse
    {
        return $this->actingAs($actor)->post(route('activos.indisponibilidad.store', $this->equipo),
            ['causa' => $causa, 'programada' => '0', 'token_apertura' => (string) Str::uuid()]);
    }

    private function cerrarPeriodo(User $actor, ?PeriodoIndisponibilidad $periodo = null): TestResponse
    {
        $periodo ??= PeriodoIndisponibilidad::query()->whereNull('fin_real_at')->firstOrFail();

        return $this->actingAs($actor)->patch(route('activos.indisponibilidad.cerrar', [$this->equipo, $periodo]), ['token_cierre' => (string) Str::uuid()]);
    }

    private function corregirPeriodo(User $actor, PeriodoIndisponibilidad $periodo): TestResponse
    {
        return $this->actingAs($actor)->patch(route('activos.indisponibilidad.corregir', [$this->equipo, $periodo]), [
            'causa' => 'Mantenimiento programado del sello', 'programada' => '1', 'motivo' => 'La parada estaba en el plan semanal.',
            'revision' => $periodo->fresh()->revision, 'token_envio' => (string) Str::uuid()]);
    }

    private function lectura(Ticket $ticket): array
    {
        $ticket = $ticket->fresh();

        return [app(IndicadoresTicket::class)->calcular($ticket),
            array_map(fn (array $c) => [$c['numero'], $c['origen'], $c['abierto'], $c['valida'], $c['verificacion_id']], app(CiclosTicket::class)->ciclos($ticket->fresh()))];
    }

    public function test_periodos_del_activo_no_alteran_ciclos_ni_tiempos_de_sus_tickets(): void
    {
        $ticket = $this->iniciar($this->asignado($this->registrar()));
        $this->abrirPeriodo($this->elena)->assertSessionHasNoErrors();
        $this->travel(40)->minutes();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->travel(20)->minutes();
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();
        $this->travel(5)->minutes();
        $this->cerrarPeriodo($this->elena)->assertSessionHasNoErrors();
        $antes = $this->lectura($ticket);
        $eventosTicket = DB::table('eventos_auditoria')->where('entidad_tipo', 'ticket')->where('entidad_id', $ticket->id)->count();
        $this->assertSame([40, 60, 1], [$antes[0]['resolucion'], $antes[0]['verificacion_valida'], $antes[0]['ciclos']]);

        // Más actos de B-25 sobre el mismo activo: no cambian los ciclos, los tiempos ni la auditoría del ticket.
        $this->travel(1)->hours();
        $this->abrirPeriodo($this->elena, 'Parada para inspección')->assertSessionHasNoErrors();
        $this->travel(10)->minutes();
        $this->cerrarPeriodo($this->elena)->assertSessionHasNoErrors();
        $this->corregirPeriodo($this->elena, PeriodoIndisponibilidad::query()->latest('id')->firstOrFail())->assertSessionHasNoErrors();
        $this->assertSame($antes, $this->lectura($ticket));
        $this->assertSame($eventosTicket, DB::table('eventos_auditoria')->where('entidad_tipo', 'ticket')->where('entidad_id', $ticket->id)->count());
        $this->assertSame(EstadoTicket::Cerrado, $ticket->fresh()->estado);
        $this->assertSame('operativo', $this->equipo->fresh()->estado_tecnico->value);

        // Y los ciclos del ticket (reapertura del solicitante) no abren, cierran ni corrigen períodos.
        $this->actingAs($this->sara)->post(route('tickets.reaperturas.store', $ticket->fresh()), ['version' => $ticket->fresh()->version,
            'token_envio' => (string) Str::uuid(), 'motivo' => 'La bomba vuelve a perder presión por la tarde.'])->assertSessionHasNoErrors();
        $this->assertSame([2, 0], [$this->lectura($ticket)[0]['ciclos'], PeriodoIndisponibilidad::query()->whereNull('fin_real_at')->count()]);
        $this->assertSame([1, 1], [PeriodoIndisponibilidad::query()->latest('id')->firstOrFail()->correcciones()->count(), PeriodoIndisponibilidad::query()->where('id', '<', PeriodoIndisponibilidad::query()->max('id'))->count()]);
        // Historiales consistentes en ambas fichas.
        $this->actingAs($this->elena)->get(route('tickets.show', $ticket))->assertOk()->assertSee(['Ciclos de resolución (2)', 'Solicitada por quien reportó el ticket']);
        $this->actingAs($this->elena)->get(route('activos.indisponibilidad.index', $this->equipo))->assertOk()
            ->assertSeeInOrder(['Mantenimiento programado del sello', 'Bomba detenida por fuga en el sello']);
    }

    public function test_minutos_legados_de_la_intervencion_no_se_suman_a_los_periodos_ni_a_los_tiempos(): void
    {
        $ticket = $this->asignado($this->registrar());
        $this->actingAs($this->laura)->post(route('tickets.derivar-correctivo', $ticket), ['version' => $ticket->version,
            'supervisor_id' => $this->elena->id, 'fecha_inicio' => '2027-03-01', 'fecha_limite' => '2027-03-03'])->assertSessionHasNoErrors();
        $orden = OrdenCorrectiva::query()->where('ticket_id', $ticket->id)->sole()->operacion;
        $this->assertSame($this->equipo->id, (int) $orden->activo_id);
        $ticket = $this->iniciar($ticket);
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        // Pedro, responsable de una actividad vigente de la orden del activo, puede abrir un período (no cerrarlo).
        $this->abrirPeriodo($this->pedro)->assertSessionHasNoErrors();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 3, 0, Operacion::ZONA));
        $this->cerrarPeriodo($this->pedro)->assertForbidden();
        $this->cerrarPeriodo($this->elena)->assertSessionHasNoErrors();
        $this->travelTo(CarbonImmutable::create(2027, 3, 2, 12, 0, 0, Operacion::ZONA));
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), [
            'tipo' => 'correctiva', 'resultado' => 'resuelta', 'ejecutor_id' => $this->pedro->id,
            'inicio_real' => '2027-03-01T10:00', 'fin_real' => '2027-03-01T11:30',
            'falla_detectada' => 'Sello mecánico desgastado.', 'diagnostico' => 'Fuga en el sello que impide cebar la bomba.',
            'trabajo_realizado' => 'Cambio del sello mecánico y purga de la línea.', 'observaciones' => '', 'recomendaciones' => '',
        ])->assertSessionHasNoErrors();
        // Desde B-26 no se declaran minutos nuevos: el dato legado de 90 minutos se simula como registro anterior.
        DB::table('intervenciones_mantenimiento')->where('operacion_id', $orden->id)->update(['indisponibilidad_minutos' => 90]);
        $orden->actividades()->update(['estado' => EstadoActividad::Completada->value, 'fecha_completada' => now()]);
        $this->actingAs($this->elena)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = RecepcionOrden::query()->where('operacion_id', $orden->id)->orderByDesc('numero')->firstOrFail();
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();

        // Los 90 minutos manuales siguen en la intervención; el único período real dura 3 minutos y no se les suma.
        $intervencion = IntervencionMantenimiento::query()->where('activo_id', $this->equipo->id)->sole();
        $periodos = $this->equipo->fresh()->periodosIndisponibilidad()->get();
        $this->assertSame(90, $intervencion->indisponibilidad_minutos);
        $this->assertCount(1, $periodos);
        $this->assertSame(3, (int) $periodos[0]->inicio_real_at->diffInMinutes($periodos[0]->fin_real_at));
        $this->assertSame(3, (int) $periodos->sum(fn (PeriodoIndisponibilidad $p) => $p->inicio_real_at->diffInMinutes($p->fin_real_at)));
        // La intervención no crea períodos ni se vincula automáticamente a ellos (B-26 solo vincula de forma explícita).
        $this->assertNull($intervencion->periodo_indisponibilidad_id);
        // Los tiempos del ticket se miden con sus propias marcas, sin minutos de indisponibilidad.
        $tiempos = $this->lectura($ticket)[0];
        $this->assertSame([1, false], [$tiempos['ciclos'], $tiempos['abierto']]);
        $this->assertArrayNotHasKey('indisponibilidad_minutos', $tiempos);
    }

    public function test_administrador_y_auditor_sin_actos_operativos_en_ambos_modulos(): void
    {
        $ticket = $this->iniciar($this->asignado($this->registrar()));
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->abrirPeriodo($this->elena)->assertSessionHasNoErrors();
        $periodo = PeriodoIndisponibilidad::query()->sole();
        foreach ([$this->admin, $this->ana] as $actor) {
            $this->abrirPeriodo($actor)->assertForbidden();
            $this->cerrarPeriodo($actor, $periodo)->assertForbidden();
            $this->corregirPeriodo($actor, $periodo)->assertForbidden();
            $this->verificar($actor, $ticket)->assertForbidden();
            // Lectura autorizada de ambos historiales.
            $this->actingAs($actor)->get(route('activos.indisponibilidad.index', $this->equipo))->assertOk();
            $this->actingAs($actor)->get(route('tickets.show', $ticket))->assertOk()->assertSee('data-ciclos-resolucion', false);
        }
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();
        $this->actingAs($this->sara)->post(route('tickets.rectificaciones.store', $ticket->fresh()), [
            'version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid(),
            'motivo' => 'El acta de sitio muestra que la verificación aprobó un cierre sin medición real.',
            'archivo' => UploadedFile::fake()->create('acta.pdf', 12, 'application/pdf')])->assertForbidden();
        $this->actingAs($this->laura)->post(route('tickets.rectificaciones.store', $ticket->fresh()), [
            'version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid(),
            'motivo' => 'El acta de sitio muestra que la verificación aprobó un cierre sin medición real.',
            'archivo' => UploadedFile::fake()->create('acta.pdf', 12, 'application/pdf')])->assertSessionHasNoErrors();
        $solicitud = $ticket->fresh()->rectificaciones()->sole();
        foreach ([$this->admin, $this->ana] as $actor) {
            $this->actingAs($actor)->patch(route('tickets.rectificaciones.decidir', [$ticket, $solicitud]),
                ['version' => $ticket->fresh()->version, 'decision' => 'autorizada', 'motivo' => 'La evidencia aportada acredita el error.'])->assertForbidden();
        }
        $this->assertSame([null, 1, 'pendiente'], [$periodo->fresh()->fin_real_at, $periodo->fresh()->revision, $solicitud->fresh()->estado->value]);
        // Una cuenta desactivada pierde también los actos que tenía: el middleware cierra la sesión antes de la acción.
        $this->elena->forceFill(['activo' => false])->save();
        $this->cerrarPeriodo($this->elena, $periodo)->assertRedirect();
        $this->assertNull($periodo->fresh()->fin_real_at);
        $this->assertGuest();
    }

    public function test_revocacion_y_proceso_inactivo_sin_facultades_nuevas(): void
    {
        $ticket = $this->iniciar($this->asignado($this->registrar()));
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->abrirPeriodo($this->elena)->assertSessionHasNoErrors();
        $periodo = PeriodoIndisponibilidad::query()->sole();

        // Revocada la asignación de Diego al proceso: ni verifica el ticket ni actúa sobre períodos.
        $this->proceso->usuarios()->updateExistingPivot($this->diego->id, ['activo' => false]);
        $this->verificar($this->diego, $ticket)->assertForbidden();
        $this->cerrarPeriodo($this->diego, $periodo)->assertForbidden();
        $this->corregirPeriodo($this->diego, $periodo)->assertForbidden();

        // Proceso inactivo: sin aperturas nuevas; continúan el cierre del período y la verificación anteriores.
        $this->travel(1)->minutes();
        $this->actingAs($this->admin)->patch(route('procesos.desactivar', $this->proceso), ['motivo' => 'El proceso se fusiona con otro de la misma área.'])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
        $this->cerrarPeriodo($this->elena, $periodo)->assertSessionHasNoErrors();
        $this->abrirPeriodo($this->elena)->assertForbidden();
        $this->abrirPeriodo($this->admin)->assertForbidden();
        $this->verificar($this->admin, $ticket)->assertForbidden();
        $this->verificar($this->tomas, $ticket)->assertSessionHasNoErrors();
        $this->assertSame([EstadoTicket::Cerrado, 1, 1], [$ticket->fresh()->estado, PeriodoIndisponibilidad::query()->count(), $this->lectura($ticket)[0]['ciclos']]);
        $this->assertFalse($this->proceso->fresh()->activo);
    }

    public function test_migracion_b25_ordenada_tras_b19_b28_y_reversible_solo_sin_periodos(): void
    {
        $this->assertSame(['2028_07_01_000001_reapertura_solicitante_cierre_sin_intervencion_b19_b20',
            '2028_07_01_000002_rectificaciones_verificacion_ticket_b28', '2028_08_01_000001_crear_periodos_indisponibilidad_b25',
            '2028_09_01_000001_vincular_intervenciones_periodo_b26', '2028_10_01_000001_crear_infraestructura_mantenimientos_presupuesto_anual',
            '2028_11_01_000001_agregar_responsable_externo_activos', '2028_12_01_000001_agregar_justificacion_mixta_proyectos', '2028_12_02_000001_agregar_infraestructura_tickets', '2028_12_03_000001_vincular_tareas_trabajo_con_actividades',
            '2028_12_05_000001_crear_inventario_materiales', '2028_12_06_000001_crear_adquisiciones',
            '2028_12_07_000001_ampliar_inventario_etapa2', '2028_12_07_000002_ampliar_adquisiciones_etapa2',
            '2028_12_08_000001_crear_registros_tiempo', '2028_12_09_000001_crear_cuadrillas_y_ausencias',
            '2028_12_10_000001_crear_politicas_sla', '2028_12_11_000001_agregar_verificacion_dos_pasos',
            '2028_12_12_000001_crear_documentos_activo', '2028_12_13_000001_agregar_permiso_trabajo',
            '2028_12_14_000001_crear_especialidades_tecnicas', '2028_12_15_000001_crear_encuestas_y_origenes_compra',
            '2028_12_16_000001_agregar_sla_mantenimientos', '2029_01_01_000001_organizar_por_infraestructura', '2029_01_02_000001_ciclo_mantenimiento_revision', '2029_01_03_000001_operadores_tarea_trabajo'],
            DB::table('migrations')->where('migration', '>=', '2028_07_01')->orderBy('id')->pluck('migration')->all());
        // Historial existente de tickets (con ciclos B-19/B-28) y activos, sin períodos: B-25 se revierte y se reaplica
        // sin tocarlo.
        $ticket = $this->iniciar($this->asignado($this->registrar()));
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();
        $antes = [$this->lectura($ticket), DB::table('activos')->orderBy('id')->get()->toJson()];
        // B-26 depende de los períodos: se revierte antes y se reaplica después.
        $vinculos = require database_path('migrations/2028_09_01_000001_vincular_intervenciones_periodo_b26.php');
        $migracion = require database_path('migrations/2028_08_01_000001_crear_periodos_indisponibilidad_b25.php');
        $vinculos->down();
        $migracion->down();
        $this->assertFalse(\Schema::hasTable('periodos_indisponibilidad'));
        $this->assertFalse(\Schema::hasTable('correcciones_periodo_indisponibilidad'));
        $migracion->up();
        $vinculos->up();
        $this->assertSame($antes, [$this->lectura($ticket), DB::table('activos')->orderBy('id')->get()->toJson()]);
        $this->assertSame(1, collect(\Schema::getIndexes('periodos_indisponibilidad'))
            ->filter(fn (array $i) => $i['unique'] && $i['columns'] === ['abierto_activo_id'])->count());
        // Con un período registrado, la reversión se niega y lo conserva.
        $this->abrirPeriodo($this->elena)->assertSessionHasNoErrors();
        $this->assertThrows(fn () => $migracion->down(), \RuntimeException::class);
        $this->assertSame(1, PeriodoIndisponibilidad::query()->count());
    }

    public function test_rutas_sin_nombres_repetidos_y_auditoria_sin_textos_libres(): void
    {
        $nombres = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->getName())->filter()->values();
        $this->assertSame([], $nombres->duplicates()->values()->all());
        foreach (['activos.indisponibilidad.index' => 'GET', 'activos.indisponibilidad.store' => 'POST', 'activos.indisponibilidad.cerrar' => 'PATCH',
            'activos.indisponibilidad.corregir' => 'PATCH', 'tickets.show' => 'GET', 'tickets.reaperturas.store' => 'POST',
            'tickets.rectificaciones.decidir' => 'PATCH', 'tickets.cierre-sin-intervencion.store' => 'POST'] as $nombre => $metodo) {
            $ruta = Route::getRoutes()->getByName($nombre);
            $this->assertNotNull($ruta, $nombre);
            $this->assertContains($metodo, $ruta->methods(), $nombre);
            $this->assertContains('auth', $ruta->gatherMiddleware(), $nombre);
        }

        $ticket = $this->iniciar($this->asignado($this->registrar()));
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();
        $this->abrirPeriodo($this->elena)->assertSessionHasNoErrors();
        $this->travel(2)->minutes();
        $periodo = PeriodoIndisponibilidad::query()->sole();
        $this->cerrarPeriodo($this->elena, $periodo)->assertSessionHasNoErrors();
        $this->corregirPeriodo($this->elena, $periodo)->assertSessionHasNoErrors();
        $eventos = DB::table('eventos_auditoria')->whereIn('entidad_tipo', ['ticket', 'periodo_indisponibilidad'])->get();
        $this->assertSame(['indisponibilidad.abierta', 'indisponibilidad.cerrada', 'indisponibilidad.corregida'],
            $eventos->where('entidad_tipo', 'periodo_indisponibilidad')->sortBy('id')->pluck('accion')->values()->all());
        $bitacora = $eventos->toJson(JSON_UNESCAPED_UNICODE);
        foreach (['fuga en el sello', 'Mantenimiento programado', 'plan semanal', 'sello mecánico', '4 bar', 'token'] as $texto) {
            $this->assertStringNotContainsString($texto, $bitacora);
        }
        // Valores de los períodos limitados a identificadores y a la clasificación (lista permitida de RegistrarAuditoria).
        foreach ($eventos->where('entidad_tipo', 'periodo_indisponibilidad') as $evento) {
            $this->assertSame([], array_diff(array_keys(json_decode((string) $evento->valores, true) ?? []), ['activo_id', 'programada']));
        }
    }
}
