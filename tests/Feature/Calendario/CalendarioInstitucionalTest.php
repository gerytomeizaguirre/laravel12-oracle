<?php

namespace Tests\Feature\Calendario;

use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\Tarea;
use App\Models\User;
use App\Queries\Calendario\CalendarioInstitucional;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\TestCase;

/**
 * M11.2: calendario institucional de solo lectura. Alcance por rol antes de construir eventos, parámetros validados,
 * fechas civiles sin desplazamiento, reservas como intervalos [inicio, fin) y ausencia total de escrituras al consultar.
 */
class CalendarioInstitucionalTest extends TestCase
{
    use ContextoActividades, RefreshDatabase;

    private Actividad $propia;

    private Operacion $ajena;

    private Actividad $actividadAjena;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2026, 11, 27, 10, 0, 0, Operacion::ZONA));
        $this->prepararContexto();
        $this->propia = $this->actividad(EstadoActividad::Pendiente, ['codigo' => 'ACT-PROPIA', 'nombre' => 'Revisión de tableros',
            'fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);
        Tarea::factory()->create(['actividad_id' => $this->propia->id, 'titulo' => 'Medir temperatura', 'fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-08']);
        $this->ajena = Operacion::factory()->en($this->otraArea, $this->otroSupervisor)->estado(EstadoOperacion::EnEjecucion)
            ->create(['codigo' => 'OP-AJENA', 'nombre' => 'Orden logística reservada', 'fecha_inicio' => '2026-12-02', 'fecha_limite' => '2026-12-20']);
        $this->actividadAjena = Actividad::factory()->en($this->ajena, $this->otroOperador)
            ->create(['codigo' => 'ACT-AJENA', 'nombre' => 'Inventario confidencial', 'fecha_inicio' => '2026-12-03', 'fecha_limite' => '2026-12-04']);
    }

    private function eventos(User $actor, string $desde = '2026-11-30', string $hasta = '2027-01-03', array $tipos = [], ?int $area = null, ?string $estado = null): array
    {
        return app(CalendarioInstitucional::class)->consultar($actor, CarbonImmutable::parse($desde), CarbonImmutable::parse($hasta), $tipos, $area, null, $estado);
    }

    private function ids(array $eventos): array
    {
        return array_column($eventos, 'id');
    }

    public function test_requiere_sesion_activa(): void
    {
        $this->get(route('calendario'))->assertRedirect(route('login'));
        $inactivo = User::factory()->administrador()->inactivo()->create();
        $this->actingAs($inactivo)->get(route('calendario'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_administrador_ve_fechas_reales_con_identificadores_estables(): void
    {
        $ids = $this->ids($this->eventos($this->admin));
        $orden = $this->operacion->id;
        foreach (["operacion-{$orden}-inicio-2026-12-01", "operacion-{$orden}-limite-2026-12-31", "actividad-{$this->propia->id}-inicio-2026-12-05",
            "actividad-{$this->propia->id}-limite-2026-12-10", "actividad-{$this->actividadAjena->id}-limite-2026-12-04"] as $id) {
            $this->assertContains($id, $ids);
        }
        $tarea = Tarea::query()->where('titulo', 'Medir temperatura')->sole();
        $this->assertContains("tarea-{$tarea->id}-limite-2026-12-08", $ids);
        // La fecha de creación nunca es un evento: solo inicio y límite de cada orden.
        $this->assertCount(4, array_filter($ids, fn ($id) => str_starts_with($id, 'operacion-')));
        $this->assertSame($ids, $this->ids($this->eventos($this->admin)), 'Mismo orden e identificadores en consultas repetidas.');

        $this->actingAs($this->admin)->get(route('calendario', ['fecha' => '2026-12-15']))->assertOk()
            ->assertSee('Calendario institucional')->assertSee('Diciembre de 2026')->assertSee('ACT-PROPIA')->assertSee('OP-AJENA');
    }

    public function test_operador_solo_ve_su_trabajo_sin_fugas_en_html(): void
    {
        $ids = $this->ids($this->eventos($this->pedro));
        $this->assertContains("actividad-{$this->propia->id}-limite-2026-12-10", $ids);
        $this->assertNotContains("actividad-{$this->actividadAjena->id}-limite-2026-12-04", $ids);
        $this->assertEmpty(array_filter($ids, fn ($id) => str_starts_with($id, "operacion-{$this->ajena->id}-")));

        foreach (['mes', 'semana', 'agenda'] as $vista) {
            $this->actingAs($this->pedro)->get(route('calendario', ['vista' => $vista, 'fecha' => '2026-12-01', ...($vista === 'agenda' ? ['hasta' => '2026-12-31'] : [])]))
                ->assertOk()->assertDontSee('ACT-AJENA')->assertDontSee('Inventario confidencial')->assertDontSee('OP-AJENA')->assertDontSee('Orden logística reservada');
        }
    }

    public function test_supervisor_limitado_a_su_area_y_filtros_ajenos_rechazados(): void
    {
        $ids = $this->ids($this->eventos($this->laura));
        $this->assertContains("operacion-{$this->operacion->id}-inicio-2026-12-01", $ids);
        $this->assertNotContains("operacion-{$this->ajena->id}-inicio-2026-12-02", $ids);
        $this->assertNotContains("actividad-{$this->actividadAjena->id}-limite-2026-12-04", $ids);

        $this->actingAs($this->laura)->get(route('calendario', ['area' => $this->otraArea->id]))
            ->assertRedirect(route('calendario'))->assertSessionHasErrors('filtros');
        $this->actingAs($this->laura)->get(route('calendario', ['area' => 999999]))->assertSessionHasErrors('filtros');
        $this->actingAs($this->laura)->get(route('calendario', ['area' => $this->area->id, 'fecha' => '2026-12-01']))
            ->assertOk()->assertSee('ACT-PROPIA')->assertDontSee('OP-AJENA');
        // El filtro de área del administrador reduce, nunca amplía.
        $this->assertNotContains("operacion-{$this->ajena->id}-inicio-2026-12-02", $this->ids($this->eventos($this->admin, area: $this->area->id)));
    }

    /** B-01 (D-02): el Auditor ve solo fechas de procesos con asignación vigente, nunca de órdenes sin proceso; sin acciones. */
    public function test_auditor_consulta_solo_procesos_asignados_sin_acciones(): void
    {
        $this->assertSame([], $this->ids($this->eventos($this->auditor)));
        $this->actingAs($this->auditor)->get(route('calendario', ['fecha' => '2026-12-01']))->assertOk()
            ->assertDontSee('OP-AJENA')->assertDontSee('ACT-PROPIA');

        $proceso = new Proceso;
        $proceso->forceFill(['codigo' => 'LOG', 'nombre' => 'Logística', 'area_id' => $this->otraArea->id, 'activo' => true])->save();
        $this->ajena->forceFill(['proceso_id' => $proceso->id])->save();
        $proceso->usuarios()->attach($this->auditor, ['activo' => true]);

        $ids = $this->ids($this->eventos($this->auditor));
        $this->assertContains("actividad-{$this->actividadAjena->id}-limite-2026-12-04", $ids);
        $this->assertEmpty(array_filter($ids, fn ($id) => str_starts_with($id, "operacion-{$this->operacion->id}-")));
        $this->actingAs($this->auditor)->get(route('calendario', ['fecha' => '2026-12-01']))->assertOk()
            ->assertSee('OP-AJENA')->assertDontSee('ACT-PROPIA')->assertDontSee('Crear')->assertDontSee('Aprobar');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function parametrosInvalidos(): array
    {
        return [
            'vista inexistente' => [['vista' => 'anio']],
            'fecha imposible' => [['fecha' => '2026-02-30']],
            'formato ajeno' => [['fecha' => '30/12/2026']],
            'fuera de rango' => [['fecha' => '1999-12-31']],
            'agenda invertida' => [['vista' => 'agenda', 'fecha' => '2026-12-10', 'hasta' => '2026-12-01']],
            'agenda excesiva' => [['vista' => 'agenda', 'fecha' => '2026-01-01', 'hasta' => '2026-03-15']],
            'tipo inexistente' => [['tipos' => ['ticket']]],
            'tipos no lista' => [['tipos' => 'operacion']],
            'estado sin tipo único' => [['estado' => 'pendiente']],
            'estado ajeno al tipo' => [['tipos' => ['reserva'], 'estado' => 'finalizada']],
            'estado en tipo sin estados' => [['tipos' => ['contrato'], 'estado' => 'vigente']],
            'evento manipulado' => [['evento' => '<script>alert(1)</script>']],
            'área no numérica' => [['area' => 'abc']],
        ];
    }

    #[DataProvider('parametrosInvalidos')]
    public function test_parametros_manipulados_se_rechazan_sin_romper(array $parametros): void
    {
        $respuesta = $this->actingAs($this->laura)->get(route('calendario', $parametros));
        $respuesta->assertRedirect(route('calendario'));
        $this->assertTrue(session('errors')->hasAny(['filtros', 'estado']));
        $this->actingAs($this->laura)->get(route('calendario'))->assertOk()->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_rango_maximo_documentado_y_consulta_por_solapamiento(): void
    {
        $this->actingAs($this->admin)->get(route('calendario', ['vista' => 'agenda', 'fecha' => '2026-12-01', 'hasta' => '2027-01-31']))->assertOk(); // 62 días
        $this->actingAs($this->admin)->get(route('calendario', ['vista' => 'agenda', 'fecha' => '2026-12-01', 'hasta' => '2027-02-01']))->assertSessionHasErrors('filtros');
        $this->expectException(\InvalidArgumentException::class);
        $this->eventos($this->admin, '2026-01-01', '2026-12-31');
    }

    public function test_filtro_de_estado_y_tipo(): void
    {
        $completada = $this->actividad(EstadoActividad::Completada, ['codigo' => 'ACT-HECHA', 'fecha_inicio' => '2026-12-06', 'fecha_limite' => '2026-12-07']);
        $eventos = $this->eventos($this->admin, tipos: ['actividad'], estado: 'completada');
        $this->assertSame([$completada->id], array_values(array_unique(array_column($eventos, 'origen_id'))));
        $this->assertSame(['actividad'], array_values(array_unique(array_column($this->eventos($this->admin, tipos: ['actividad']), 'tipo'))));
        $this->actingAs($this->admin)->get(route('calendario', ['vista' => 'agenda', 'fecha' => '2026-12-01', 'hasta' => '2026-12-31', 'tipos' => ['actividad'], 'estado' => 'completada']))
            ->assertOk()->assertSee('ACT-HECHA')->assertDontSee('ACT-PROPIA')->assertDontSee('OP-AJENA');
    }

    public function test_reserva_que_cruza_medianoche_y_fin_exclusivo(): void
    {
        $recurso = Recurso::factory()->en($this->area)->porCantidad(5)->create(['nombre' => 'Cámara termográfica']);
        $zona = Operacion::ZONA;
        // 22:00 del domingo 6 → 02:00 del lunes 7 (hora local, guardada en UTC): cruza medianoche y el límite de la semana.
        $nocturna = Reserva::factory()->para($recurso, $this->operacion)->periodo(
            CarbonImmutable::parse('2026-12-06 22:00', $zona)->utc()->toDateTimeString(), CarbonImmutable::parse('2026-12-07 02:00', $zona)->utc()->toDateTimeString(),
        )->create(['actividad_id' => $this->propia->id]);
        // Termina exactamente a las 00:00 del 8: no ocupa el día 8.
        $hastaMedianoche = Reserva::factory()->para($recurso, $this->operacion)->periodo(
            CarbonImmutable::parse('2026-12-07 10:00', $zona)->utc()->toDateTimeString(), CarbonImmutable::parse('2026-12-08 00:00', $zona)->utc()->toDateTimeString(),
        )->create(['actividad_id' => $this->propia->id]);
        Reserva::factory()->para($recurso, $this->operacion)->estado(EstadoReserva::Cancelada)->periodo(
            CarbonImmutable::parse('2026-12-09 08:00', $zona)->utc()->toDateTimeString(), CarbonImmutable::parse('2026-12-09 09:00', $zona)->utc()->toDateTimeString(),
        )->create(['actividad_id' => $this->propia->id]);

        $reservas = collect($this->eventos($this->pedro, tipos: ['reserva']))->keyBy('origen_id');
        $this->assertSame(['2026-12-06', '2026-12-07', false, '2026-12-06 22:00', '2026-12-07 02:00'], [$reservas[$nocturna->id]['dia_inicio'],
            $reservas[$nocturna->id]['dia_fin'], $reservas[$nocturna->id]['todo_el_dia'], $reservas[$nocturna->id]['inicio'], $reservas[$nocturna->id]['fin']]);
        $this->assertSame(['2026-12-07', '2026-12-07'], [$reservas[$hastaMedianoche->id]['dia_inicio'], $reservas[$hastaMedianoche->id]['dia_fin']]);
        $this->assertSame('Cancelada', $reservas->firstWhere('estado', 'Cancelada')['estado'], 'El estado real se conserva.');

        $porDia = $this->actingAs($this->pedro)->get(route('calendario', ['vista' => 'semana', 'fecha' => '2026-12-07', 'tipos' => ['reserva']]))->assertOk()->viewData('porDia');
        $this->assertContains("reserva-{$nocturna->id}-periodo-2026-12-06", array_column($porDia['2026-12-07'] ?? [], 'id'));
        $this->assertArrayNotHasKey('2026-12-08', $porDia);
        // La misma reserva aparece también el domingo 6 en la semana anterior (intervalo recortado a cada rango).
        $anterior = $this->actingAs($this->pedro)->get(route('calendario', ['vista' => 'semana', 'fecha' => '2026-12-01', 'tipos' => ['reserva']]))->viewData('porDia');
        $this->assertContains("reserva-{$nocturna->id}-periodo-2026-12-06", array_column($anterior['2026-12-06'], 'id'));
        $this->assertArrayNotHasKey('2026-12-07', $anterior);
    }

    public function test_fechas_civiles_no_se_desplazan_con_la_zona_del_servidor_y_cambios_de_anio(): void
    {
        $frontera = Operacion::factory()->en($this->area, $this->laura)->create(['codigo' => 'OP-ANIO', 'fecha_inicio' => '2026-12-31', 'fecha_limite' => '2027-01-02']);
        $original = [config('app.timezone'), date_default_timezone_get()];
        try {
            foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago', 'UTC'] as $zona) {
                config(['app.timezone' => $zona]);
                date_default_timezone_set($zona);
                $ids = $this->ids($this->eventos($this->admin));
                $this->assertContains("operacion-{$frontera->id}-inicio-2026-12-31", $ids, $zona);
                $this->assertContains("operacion-{$frontera->id}-limite-2027-01-02", $ids, $zona);
            }
        } finally {
            config(['app.timezone' => $original[0]]);
            date_default_timezone_set($original[1]);
        }
        // La cuadrícula de diciembre termina el domingo 3 de enero; enero empieza el lunes 28 de diciembre.
        $diciembre = $this->actingAs($this->admin)->get(route('calendario', ['fecha' => '2026-12-01']))->viewData('porDia');
        $enero = $this->actingAs($this->admin)->get(route('calendario', ['fecha' => '2027-01-20']))->viewData('porDia');
        foreach ([$diciembre, $enero] as $dias) {
            $this->assertContains("operacion-{$frontera->id}-limite-2027-01-02", array_column($dias['2027-01-02'], 'id'));
            $this->assertContains("operacion-{$frontera->id}-inicio-2026-12-31", array_column($dias['2026-12-31'], 'id'));
        }
    }

    public function test_anio_bisiesto(): void
    {
        $bisiesta = Operacion::factory()->en($this->area, $this->laura)->create(['codigo' => 'OP-BIS', 'fecha_inicio' => '2028-02-28', 'fecha_limite' => '2028-02-29']);
        $febrero = $this->actingAs($this->admin)->get(route('calendario', ['fecha' => '2028-02-10']))->assertOk()->assertSee('Febrero de 2028')->viewData('porDia');
        $this->assertContains("operacion-{$bisiesta->id}-limite-2028-02-29", array_column($febrero['2028-02-29'], 'id'));
        $this->assertSame('2028-03-05', $this->actingAs($this->admin)->get(route('calendario', ['fecha' => '2028-02-29']))->viewData('hasta')->toDateString());
        $this->actingAs($this->admin)->get(route('calendario', ['fecha' => '2027-02-29']))->assertSessionHasErrors('filtros');
    }

    public function test_navegacion_conserva_vista_filtros_y_duracion(): void
    {
        $mes = $this->actingAs($this->laura)->get(route('calendario', ['fecha' => '2026-12-15', 'tipos' => ['actividad']]))->assertOk();
        $this->assertStringContainsString('fecha=2026-11-01', $mes->viewData('enlaces')['anterior']);
        $this->assertStringContainsString('fecha=2027-01-01', $mes->viewData('enlaces')['siguiente']);
        $this->assertStringContainsString('tipos%5B0%5D=actividad', $mes->viewData('enlaces')['siguiente']);
        $this->assertStringContainsString('fecha=2026-11-27', $mes->viewData('enlaces')['hoy']);

        $semana = $this->actingAs($this->laura)->get(route('calendario', ['vista' => 'semana', 'fecha' => '2026-12-31']))->assertOk();
        $this->assertSame(['2026-12-28', '2027-01-03'], [$semana->viewData('desde')->toDateString(), $semana->viewData('hasta')->toDateString()]);
        $this->assertStringContainsString('fecha=2027-01-07', $semana->viewData('enlaces')['siguiente']);

        $agenda = $this->actingAs($this->laura)->get(route('calendario', ['vista' => 'agenda', 'fecha' => '2026-12-01', 'hasta' => '2026-12-10']))->assertOk();
        $this->assertStringContainsString('fecha=2026-12-11', $agenda->viewData('enlaces')['siguiente']);
        $this->assertStringContainsString('hasta=2026-12-20', $agenda->viewData('enlaces')['siguiente']);
    }

    public function test_seleccion_de_evento_y_evento_ajeno_no_revelado(): void
    {
        $id = "actividad-{$this->propia->id}-limite-2026-12-10";
        $this->actingAs($this->pedro)->get(route('calendario', ['fecha' => '2026-12-10', 'evento' => $id]))->assertOk()
            ->assertSee('Revisión de tableros')->assertSee('Abrir ficha')->assertSee(route('actividades.show', $this->propia->id), false)->assertSee('Volver al calendario');
        $this->actingAs($this->pedro)->get(route('calendario', ['fecha' => '2026-12-04', 'evento' => "actividad-{$this->actividadAjena->id}-limite-2026-12-04"]))->assertOk()
            ->assertSee('Evento no disponible')->assertDontSee('Inventario confidencial')->assertDontSee('ACT-AJENA');
    }

    public function test_cambio_de_permisos_entre_solicitudes(): void
    {
        $this->actingAs($this->pedro)->get(route('calendario', ['fecha' => '2026-12-01']))->assertSee('ACT-PROPIA');
        DB::table('actividades')->where('id', $this->propia->id)->update(['responsable_id' => $this->otroOperador->id]);
        $this->actingAs($this->pedro->fresh())->get(route('calendario', ['fecha' => '2026-12-01']))->assertOk()->assertDontSee('ACT-PROPIA');
    }

    public function test_estado_vacio_no_equivale_a_ausencia_de_trabajo_y_consultar_no_escribe(): void
    {
        $antes = collect(['notifications', 'operaciones', 'actividades', 'reservas_recursos', 'ocurrencias_mantenimiento', 'eventos_auditoria'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()]);
        $this->actingAs($this->otroSupervisor)->get(route('calendario', ['vista' => 'agenda', 'fecha' => '2030-01-01']))->assertOk()
            ->assertSee('No hay eventos para el período seleccionado')->assertSee('puede haber trabajo fuera de tu alcance');
        foreach (['mes', 'semana', 'agenda'] as $vista) {
            $this->actingAs($this->admin)->get(route('calendario', ['vista' => $vista, 'fecha' => '2026-12-01']))->assertOk();
        }
        $this->assertSame($antes->all(), $antes->keys()->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all());
    }

    public function test_tickets_y_solicitudes_sin_vencimiento_real_no_aparecen(): void
    {
        $this->assertArrayNotHasKey('ticket', CalendarioInstitucional::CATEGORIAS);
        $tipos = array_unique(array_column($this->eventos($this->admin), 'tipo'));
        $this->assertEmpty(array_intersect($tipos, ['ticket', 'solicitud', 'cierre', 'gasto', 'pago']));
    }

    public function test_numero_de_consultas_no_depende_del_numero_de_eventos(): void
    {
        $medir = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->eventos($this->admin);
            $total = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $total;
        };
        $base = $medir();
        Actividad::factory()->count(15)->en($this->operacion, $this->pedro)->create(['fecha_inicio' => '2026-12-11', 'fecha_limite' => '2026-12-12']);
        Operacion::factory()->count(5)->en($this->area, $this->laura)->create(['fecha_inicio' => '2026-12-14', 'fecha_limite' => '2026-12-16']);
        $this->assertSame($base, $medir());
    }
}
