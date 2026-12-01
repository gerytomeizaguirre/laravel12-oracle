<?php

namespace Tests\Feature\Indicadores;

use App\Enums\EstadoOperacion;
use App\Enums\EstadoTicket;
use App\Enums\NivelAplicacion;
use App\Models\Activo;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Dashboard\CentroMando;
use App\Queries\Indicadores\IndicadoresOficiales;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\ResolverFiltrosReporte;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\Feature\Reportes\LecturaDocumentos;
use Tests\TestCase;

/**
 * B-16 (D-11 §2.1, §2.2): indicadores oficiales con una sola fórmula (IndicadoresOficiales) para el centro de mando y
 * los informes R1 (órdenes), R2 (tickets) y R3 (mantenimiento), con el mismo alcance (visiblePara) y filtros.
 */
class IndicadoresOficialesB16Test extends TestCase
{
    use ContextoCatalogo, LecturaDocumentos, RefreshDatabase;

    private const DESDE = '2027-03-01';

    private const HASTA = '2027-03-20';

    private Area $area;

    private Proceso $elec;

    private Proceso $hid;

    private Activo $tablero;

    private User $admin;

    private User $laura;

    private User $pedro;

    private User $ana;

    private User $ajeno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2027, 3, 20, 9, 0, 0, Operacion::ZONA));
        $this->area = Area::factory()->create();
        $otraArea = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $this->hid = $this->proceso(['codigo' => 'HID', 'nombre' => 'Hidráulica', 'area_id' => $otraArea->id]);
        $this->tablero = $this->activo($this->elec, $this->tipo([$this->elec]), ['codigo' => 'TAB-01', 'nombre' => 'Tablero principal']);
        $this->admin = User::factory()->administrador()->create();
        $this->laura = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->area->supervisores()->attach($this->laura->id);
        $this->pedro = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create();
        $this->ajeno = User::factory()->rol('supervisor')->create(['area_id' => $otraArea->id]);
        $otraArea->supervisores()->attach($this->ajeno->id);
        foreach ([$this->laura, $this->pedro] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }
        $this->hid->usuarios()->attach($this->ajeno, ['activo' => true]);
    }

    private function plan(): PlanMantenimiento
    {
        $inspeccion = $this->plantilla('INSP', ['periodicidad' => 'tiempo', 'tiempo_intervalo' => 1, 'tiempo_unidad' => 'meses']);
        $this->regla($inspeccion, NivelAplicacion::Proceso, $this->elec);
        $this->actingAs($this->laura)->post(route('planes.store'), [
            'codigo' => 'PM-TAB-01', 'nombre' => 'Inspección del tablero', 'activo' => '1',
            'proceso_id' => $this->elec->id, 'activo_id' => $this->tablero->id, 'catalogo_actividad_id' => $inspeccion->id,
            'responsable_id' => $this->laura->id, 'periodicidad' => 'tiempo', 'tiempo_intervalo' => '1', 'tiempo_unidad' => 'meses',
            'fecha_inicio' => '2027-04-04', 'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta', 'plazo_dias' => '2',
        ])->assertSessionHasNoErrors();

        return PlanMantenimiento::query()->where('codigo', 'PM-TAB-01')->sole();
    }

    private function orden(array $datos = []): Operacion
    {
        return Operacion::factory()->create($datos + ['area_id' => $this->area->id, 'supervisor_id' => $this->laura->id,
            'proceso_id' => $this->elec->id, 'fecha_inicio' => '2027-03-01', 'fecha_limite' => '2027-03-30']);
    }

    private function ocurrencia(PlanMantenimiento $plan, string $fecha, string $estado, ?Operacion $orden = null): void
    {
        DB::table('ocurrencias_mantenimiento')->insert(['plan_mantenimiento_id' => $plan->id, 'fecha_programada' => $fecha,
            'clave_hito' => "tiempo:{$fecha}", 'estado' => $estado, 'operacion_id' => $orden?->id, 'origen' => 'programador',
            'generada_at' => $orden ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Recepción decidida en el instante UTC indicado (la tabla impide modificarla después). */
    private function recepcion(Operacion $orden, string $estado, string $decididaUtc, int $numero = 1): void
    {
        DB::table('recepciones_orden')->insert(['operacion_id' => $orden->id, 'numero' => $numero, 'estado' => $estado,
            'huella' => str_repeat('a', 64), 'resumen' => '{}', 'solicitada_por_id' => $this->laura->id,
            'decidida_por_id' => $this->admin->id, 'decidida_at' => $decididaUtc, 'huella_decision' => str_repeat('b', 64),
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function centro(User $actor, ?int $area = null, ?int $proceso = null): array
    {
        return app(CentroMando::class)->consultar($actor, $area, $proceso, CarbonImmutable::parse(self::DESDE), CarbonImmutable::parse(self::HASTA));
    }

    /** @return array<string, mixed> totales del informe por etiqueta */
    private function totales(User $actor, string $clave, array $q): array
    {
        $reporte = app(CatalogoReportes::class)->obtener($clave);
        $filtros = app(ResolverFiltrosReporte::class)->resolver($reporte, $actor, $q);

        return collect($reporte->totales($actor, $filtros))->pluck('valor', 'etiqueta')->all();
    }

    public function test_porcentaje_exacto_acotado_y_sin_division_por_cero(): void
    {
        $this->assertNull(IndicadoresOficiales::porcentaje(0, 0));
        $this->assertNull(IndicadoresOficiales::porcentaje(3, 0));
        $this->assertSame(['0.00', '33.33', '66.67', '12.50', '100.00', '100.00', '0.00'], [
            IndicadoresOficiales::porcentaje(0, 4), IndicadoresOficiales::porcentaje(1, 3), IndicadoresOficiales::porcentaje(2, 3),
            IndicadoresOficiales::porcentaje(1, 8), IndicadoresOficiales::porcentaje(3, 3), IndicadoresOficiales::porcentaje(5, 3),
            IndicadoresOficiales::porcentaje(-1, 3),
        ]);
    }

    public function test_cumplimiento_preventivo_por_fecha_exigible_igual_en_centro_de_mando_informe_y_pdf(): void
    {
        $plan = $this->plan();
        $ordenes = [];
        foreach (['A', 'B', 'C', 'D', 'X'] as $clave) {
            $ordenes[$clave] = $this->orden(['fecha_limite' => '2027-03-06']);
        }
        $this->ocurrencia($plan, '2027-03-02', 'generada', $ordenes['A']);
        $this->ocurrencia($plan, '2027-03-03', 'generada', $ordenes['B']);
        $this->ocurrencia($plan, '2027-03-04', 'generada', $ordenes['C']);
        $this->ocurrencia($plan, '2027-03-05', 'generada', $ordenes['D']);
        $this->ocurrencia($plan, '2027-03-06', 'vencida');
        $this->ocurrencia($plan, '2027-03-07', 'omitida');
        $this->ocurrencia($plan, '2027-03-08', 'descartada');
        $this->ocurrencia($plan, '2027-02-27', 'generada', $ordenes['X']);
        // A: 6 mar 23:00 en Tegucigalpa (a tiempo). B: 7 mar 00:30 local (tarde). C: sin recepción. D: devuelta.
        $this->recepcion($ordenes['A'], 'conforme', '2027-03-07 05:00:00');
        $this->recepcion($ordenes['B'], 'conforme', '2027-03-07 06:30:00');
        $this->recepcion($ordenes['D'], 'devuelta', '2027-03-05 15:00:00');
        // X: a tiempo, pero su fecha exigible es de otro período.
        $this->recepcion($ordenes['X'], 'conforme', '2027-03-01 15:00:00');

        $esperado = ['exigibles' => 6, 'cumplidas_a_tiempo' => 1, 'cumplidas_tarde' => 1, 'vencidas' => 1, 'omitidas' => 1, 'descartadas' => 1, 'porcentaje' => '16.67'];
        $this->assertSame($esperado, $this->centro($this->laura)['oficiales']['preventivo']);
        $q = ['desde' => self::DESDE, 'hasta' => self::HASTA, 'tipo' => 'preventivo'];
        $informe = $this->totales($this->laura, 'mantenimiento', $q);
        $this->assertSame([6, 1, '16.67'], [$informe['Preventivo exigible (sin descartes del plan)'],
            $informe['Preventivo cumplido a tiempo (recepción conforme hasta la fecha límite)'], $informe['Cumplimiento preventivo']]);

        $this->actingAs($this->laura)->get(route('centro-mando', ['desde' => self::DESDE, 'hasta' => self::HASTA]))->assertOk()
            ->assertSeeInOrder(['data-cumplimiento-preventivo', '16.67 %', 'data-exigibles', '6', 'data-a-tiempo', '1'], false);
        $pdf = $this->textoPdf($this->actingAs($this->laura)->get(route('reportes.exportar', ['reporte' => 'mantenimiento', 'formato' => 'pdf'] + $q))->assertOk()->getContent());
        $this->assertStringContainsString('Cumplimiento preventivo', $pdf);
        $this->assertStringContainsString('16.67 %', $pdf);

        // Alcance: Auditor asignado ve lo mismo; sin asignación, otra área o filtro ajeno no obtienen cifras.
        $this->elec->usuarios()->attach($this->ana, ['activo' => true]);
        $this->assertSame('16.67', $this->centro($this->ana->fresh())['oficiales']['preventivo']['porcentaje']);
        $sinAsignacion = User::factory()->rol('auditor')->create();
        foreach ([$sinAsignacion, $this->ajeno] as $actor) {
            $this->assertSame(['exigibles' => 0, 'porcentaje' => null], array_intersect_key($this->centro($actor)['oficiales']['preventivo'], ['exigibles' => 0, 'porcentaje' => 0]));
            $this->assertNull($this->totales($actor, 'mantenimiento', $q)['Cumplimiento preventivo']);
        }
        $this->actingAs($this->ajeno)->get(route('centro-mando', ['proceso' => $this->elec->id, 'desde' => self::DESDE, 'hasta' => self::HASTA]))
            ->assertSessionHasErrors('filtros');
        $this->actingAs($sinAsignacion)->get(route('centro-mando', ['desde' => self::DESDE, 'hasta' => self::HASTA]))->assertOk()
            ->assertSee('Sin ocurrencias exigibles');
    }

    public function test_origen_trabajo_pendiente_y_cierre_tecnico_coinciden_con_el_informe_de_ordenes(): void
    {
        $plan = $this->plan();
        $preventiva = $this->orden(['fecha_limite' => '2027-03-25']);
        $this->ocurrencia($plan, '2027-03-10', 'generada', $preventiva);
        // Orden con ocurrencia y registro correctivo: cuenta una sola vez, como preventiva.
        (new OrdenCorrectiva)->forceFill(['operacion_id' => $preventiva->id, 'origen' => 'manual', 'falla_reportada' => 'Disparo del interruptor.',
            'fecha_reporte' => now()->utc(), 'reportado_por_id' => $this->laura->id])->save();
        $correctiva = $this->orden(['fecha_limite' => '2027-03-10']);
        (new OrdenCorrectiva)->forceFill(['operacion_id' => $correctiva->id, 'origen' => 'manual', 'falla_reportada' => 'Fuga en la línea.',
            'fecha_reporte' => now()->utc(), 'reportado_por_id' => $this->laura->id])->save();
        $general = $this->orden(['fecha_limite' => '2027-03-28']);
        $cancelada = Operacion::factory()->estado(EstadoOperacion::Cancelada)->create(['area_id' => $this->area->id, 'supervisor_id' => $this->laura->id,
            'proceso_id' => $this->elec->id, 'fecha_inicio' => '2027-03-01', 'fecha_limite' => '2027-03-02']);
        $anterior = Operacion::factory()->estado(EstadoOperacion::Finalizada)->create(['area_id' => $this->area->id, 'supervisor_id' => $this->laura->id,
            'proceso_id' => $this->elec->id, 'fecha_inicio' => '2027-02-01', 'fecha_limite' => '2027-02-20']);
        $anterior->forceFill(['created_at' => '2027-02-15 15:00:00'])->save();
        $this->orden(['area_id' => Area::query()->whereKeyNot($this->area->id)->value('id'), 'supervisor_id' => $this->ajeno->id, 'proceso_id' => $this->hid->id]);
        $this->recepcion($anterior, 'conforme', '2027-03-05 15:00:00');
        $this->recepcion($correctiva, 'devuelta', '2027-03-06 15:00:00');
        // 28 feb 23:00 en Tegucigalpa: fuera del período civil aunque en UTC ya sea 1 de marzo.
        $this->recepcion($preventiva, 'conforme', '2027-03-01 05:00:00');

        $centro = $this->centro($this->laura);
        $this->assertSame(['preventiva' => 1, 'correctiva' => 1, 'proyecto' => 0, 'general' => 2, 'total' => 4], $centro['oficiales']['origen']);
        $this->assertSame([3, 1, 2], [$centro['trabajo']['pendientes'], $centro['trabajo']['vencidas'], $centro['trabajo']['en_plazo']]);
        $this->assertSame(['cerradas_tecnicamente' => 1, 'tiempo_cierre' => null], $centro['oficiales']['cierre']);

        // Mismo resultado en el informe R1 por fecha de registro; las categorías suman el total.
        $periodo = $this->totales($this->laura, 'operaciones', ['fecha' => 'creacion', 'desde' => self::DESDE, 'hasta' => self::HASTA]);
        $this->assertSame([1, 1, 0, 2, 4], [$periodo['Origen: Mantenimiento preventivo'], $periodo['Origen: Mantenimiento correctivo'],
            $periodo['Origen: Proyecto'], $periodo['Origen: Ordinaria (general)'], $periodo['Total de órdenes']]);
        $todo = $this->totales($this->laura, 'operaciones', ['fecha' => 'creacion', 'desde' => '2027-01-01', 'hasta' => self::HASTA]);
        $this->assertSame([3, 1, 2], [$todo['Pendientes (no terminales)'], $todo['Atrasadas (no terminales con fecha límite vencida)'], $todo['Pendientes en plazo']]);
        $this->assertSame(5, $todo['Total de órdenes'], 'Finalizadas y canceladas cuentan en el total, nunca como pendientes.');

        $this->actingAs($this->laura)->get(route('centro-mando', ['desde' => self::DESDE, 'hasta' => self::HASTA]))->assertOk()
            ->assertSeeInOrder(['data-origen-preventiva', '1', 'data-origen-correctiva', '1', 'data-origen-proyecto', '0', 'data-origen-general', '2', 'data-origen-total', '4',
                'data-cierre-tecnico', '1'], false);
        // Fuera del alcance: nada de la otra área.
        $this->assertSame(1, $this->centro($this->ajeno)['oficiales']['origen']['total']);
        $this->assertSame(0, $this->centro($this->ajeno)['oficiales']['cierre']['cerradas_tecnicamente']);
        $this->assertSame(5, $this->centro($this->admin)['oficiales']['origen']['total'], 'El Administrador ve recuentos globales, sin facultades operativas.');
    }

    public function test_tickets_registrados_y_resueltos_verificados_con_alcance_y_coherencia_con_el_informe(): void
    {
        $ticket = function (Proceso $proceso, EstadoTicket $estado, string $creado, ?string $cerrado = null, ?User $responsable = null): Ticket {
            $t = (new Ticket)->forceFill(['codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(), 'tipo' => 'falla',
                'titulo' => 'Falla', 'descripcion' => 'Falla registrada.', 'proceso_id' => $proceso->id, 'creado_por_id' => $this->laura->id,
                'estado' => $estado, 'responsable_id' => $responsable?->id, 'version' => 1, 'created_at' => $creado, 'cerrado_at' => $cerrado]);
            $t->save();

            return $t;
        };
        $ticket($this->elec, EstadoTicket::Cerrado, '2027-03-05 15:00:00', '2027-03-10 15:00:00');
        $ticket($this->elec, EstadoTicket::Cerrado, '2027-02-20 15:00:00', '2027-03-02 15:00:00');
        $ticket($this->elec, EstadoTicket::PendienteVerificacion, '2027-03-06 15:00:00');
        $ticket($this->elec, EstadoTicket::EnAtencion, '2027-03-07 15:00:00', null, $this->pedro);
        $ticket($this->elec, EstadoTicket::Cerrado, '2027-02-01 15:00:00', '2027-02-05 15:00:00');
        // 1 mar 03:00 UTC = 28 feb 21:00 en Tegucigalpa: registrado fuera del período civil.
        $ticket($this->elec, EstadoTicket::PendienteClasificacion, '2027-03-01 03:00:00');
        $ticket($this->hid, EstadoTicket::PendienteClasificacion, '2027-03-08 15:00:00');

        $this->assertSame(['registrados' => 3, 'resueltos_verificados' => 2, 'abiertos' => 3, 'pendientes_verificacion' => 1],
            $this->centro($this->laura)['oficiales']['tickets']);
        $q = ['desde' => self::DESDE, 'hasta' => self::HASTA];
        $this->assertSame(3, $this->totales($this->laura, 'tickets', $q + ['fecha' => 'creacion'])['Total de tickets']);
        $this->assertSame(2, $this->totales($this->laura, 'tickets', $q + ['fecha' => 'cierre', 'estado' => 'cerrado'])['Total de tickets']);

        // Operador: solo los suyos. Auditor: solo su proceso asignado. Otra área: solo lo suyo.
        $indicadores = app(IndicadoresOficiales::class);
        $propios = $indicadores->tickets(Ticket::query()->visiblePara($this->pedro), CarbonImmutable::parse(self::DESDE), CarbonImmutable::parse(self::HASTA));
        $this->assertSame([1, 0], [$propios['registrados'], $propios['resueltos_verificados']]);
        $this->assertSame(1, $this->totales($this->pedro, 'tickets', $q + ['fecha' => 'creacion'])['Total de tickets']);
        $this->hid->usuarios()->attach($this->ana, ['activo' => true]);
        $this->assertSame(['registrados' => 1, 'resueltos_verificados' => 0, 'abiertos' => 1, 'pendientes_verificacion' => 0],
            $this->centro($this->ana->fresh())['oficiales']['tickets']);
        $this->assertSame(1, $this->centro($this->ajeno)['oficiales']['tickets']['registrados']);
        $this->actingAs($this->ana)->get(route('centro-mando', ['proceso' => $this->elec->id]))->assertSessionHasErrors('filtros');
        $this->actingAs($this->pedro)->get(route('centro-mando'))->assertForbidden();
        // Filtro de proceso propio: mismo resultado que el informe con el mismo filtro.
        $this->assertSame(3, $this->centro($this->laura, null, $this->elec->id)['oficiales']['tickets']['registrados']);
        $this->assertSame(3, $this->totales($this->laura, 'tickets', $q + ['fecha' => 'creacion', 'proceso' => $this->elec->id])['Total de tickets']);
        // Parámetro manipulado en el informe: proceso ajeno rechazado sin revelar cifras.
        $this->assertThrows(fn () => $this->totales($this->ajeno, 'tickets', $q + ['fecha' => 'creacion', 'proceso' => $this->elec->id]), ValidationException::class);
    }

    public function test_sin_registros_todo_es_cero_o_vacio_y_no_se_escribe_nada(): void
    {
        $antes = DB::table('eventos_auditoria')->count();
        $datos = $this->centro($this->laura)['oficiales'];
        $this->assertSame(['preventiva' => 0, 'correctiva' => 0, 'proyecto' => 0, 'general' => 0, 'total' => 0], $datos['origen']);
        $this->assertSame(['registrados' => 0, 'resueltos_verificados' => 0, 'abiertos' => 0, 'pendientes_verificacion' => 0], $datos['tickets']);
        $this->assertNull($datos['preventivo']['porcentaje']);
        $this->assertSame(0, $datos['cierre']['cerradas_tecnicamente']);
        $this->assertSame($antes, DB::table('eventos_auditoria')->count());
        $this->actingAs($this->laura)->get(route('centro-mando'))->assertOk()->assertSee('Sin ocurrencias exigibles')
            ->assertDontSee('MTBF')->assertDontSee('Tiempo medio');
    }
}
