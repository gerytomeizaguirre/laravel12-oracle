<?php

namespace Tests\Feature\Dashboard;

use App\Actions\Mantenimiento\RegistrarMantenimientoCorrectivo;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use App\Enums\EstadoTarea;
use App\Enums\EstadoTicket;
use App\Models\Actividad;
use App\Models\CierreFinanciero;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Presupuesto;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\Tarea;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Dashboard\PanelOperativo;
use App\Queries\Presupuestos\ConciliacionEconomica;
use App\Queries\Presupuestos\DisponibilidadPresupuestaria;
use App\Queries\Presupuestos\GastosReales;
use App\Queries\Presupuestos\PagosRealizados;
use App\Support\Presupuestos\Dinero;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Presupuestos\ContextoConciliacion;
use Tests\TestCase;

/**
 * M11.1: verificación de integridad del panel con datos representativos en SQLite temporal. Las cifras se comparan con
 * las consultas originales de M5–M10, no con fórmulas nuevas. Importes distintivos para detectar fugas en el HTML.
 */
class IntegridadPanelM111Test extends TestCase
{
    use ContextoConciliacion, RefreshDatabase;

    private const IMPORTES = ['12345.67', '12,345.67', '4000.10', '4,000.10', '1000.25', '1,000.25', '5000.35', '5,000.35', '7654.33', '20000.00', '20,000.00', '2500.05', '1500.05'];

    private Operacion $ordenA;

    private Operacion $ordenProyecto;

    private Operacion $ordenB;

    private Operacion $ordenCorrectiva;

    private Proceso $procesoB;

    private Proyecto $proyecto;

    private Actividad $conTareas;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('privado');
        Storage::fake('public');
        $this->prepararPresupuestos();
        $this->escenario();
    }

    private function panel(User $actor, ?int $area = null, ?int $proceso = null): array
    {
        return app(PanelOperativo::class)->consultar($actor, $area, $proceso);
    }

    /** Gasto confirmado con dos comprobantes (flujo M10.3 real). */
    private function gastoConDosComprobantes(string $importe, int $compromisoId): Gasto
    {
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), [
            'concepto' => 'Materiales de montaje', 'fecha_incurrido' => Operacion::hoy(), 'importe' => $importe,
            'compromiso_presupuestario_id' => $compromisoId, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $gasto = Gasto::query()->latest('id')->firstOrFail();
        foreach (['factura', 'recibo'] as $tipo) {
            $this->post(route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $gasto]), [
                'token_envio' => (string) Str::uuid(), 'tipo' => $tipo,
                'archivo' => UploadedFile::fake()->createWithContent($tipo.'.pdf', '%PDF-1.4 '.$tipo.' '.Str::uuid()),
            ])->assertSessionHasNoErrors();
        }
        $this->actingAs($this->sofia)->post(route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'version' => $gasto->fresh()->version,
        ])->assertSessionHasNoErrors();
        $this->flushSession();

        return $gasto->fresh();
    }

    private function escenario(): void
    {
        // Orden A (área Mantenimiento, proceso ELEC): tres actividades; una con tres tareas, una completada, una cancelada.
        $this->ordenA = $this->operacion;
        $this->conTareas = $this->tarea;
        Tarea::factory()->count(3)->create(['actividad_id' => $this->conTareas->id]);
        $this->actividad(EstadoActividad::Completada, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);
        $this->actividad(EstadoActividad::Cancelada, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);

        // Reservas: un recurso con tres reservas (programada, en uso con devolución vencida y cancelada).
        $recurso = Recurso::factory()->en($this->area)->porCantidad(10)->create();
        Reserva::factory()->para($recurso, $this->ordenA)->create(['actividad_id' => $this->conTareas->id]);
        Reserva::factory()->para($recurso, $this->ordenA)->estado(EstadoReserva::EnUso)
            ->periodo(now()->subDays(2)->toDateTimeString(), now()->subDay()->toDateTimeString())->create(['actividad_id' => $this->conTareas->id]);
        Reserva::factory()->para($recurso, $this->ordenA)->estado(EstadoReserva::Cancelada)->create();

        // Ticket asignado a Pedro y derivado a una orden correctiva (flujo M7.3 real).
        $ticket = (new Ticket)->forceFill(['codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Falla del tablero', 'descripcion' => 'El tablero principal se detuvo sin aviso.',
            'proceso_id' => $this->procesoOrden->id, 'creado_por_id' => $this->pedro->id, 'estado' => EstadoTicket::Registrado, 'version' => 1]);
        $ticket->save();
        // Versión reducida: el ciclo anterior del ticket se retiró; la orden correctiva anterior se registra directamente.
        $ticket->forceFill(['prioridad' => 'alta', 'responsable_id' => $this->pedro->id, 'estado' => EstadoTicket::EnEvaluacion, 'version' => 3])->save();
        app(RegistrarMantenimientoCorrectivo::class)->ejecutar($this->laura, ['titulo' => $ticket->titulo,
            'falla_reportada' => $ticket->descripcion, 'fecha_reporte' => $ticket->created_at->timezone(Operacion::ZONA)->format('Y-m-d\TH:i'),
            'proceso_id' => $ticket->proceso_id, 'subarea_id' => $ticket->subarea_id, 'activo_id' => $ticket->activo_id, 'supervisor_id' => $this->laura->id,
            'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta', 'fecha_inicio' => Operacion::hoy(), 'fecha_limite' => Operacion::hoy()], null, $ticket->fresh());
        $this->ordenCorrectiva = OrdenCorrectiva::query()->sole()->operacion;

        // Proyecto con dos contratos y economía M10 completa en su orden central.
        $this->proyecto = $this->proyectoExterno();
        $this->ordenProyecto = $this->operacion;
        $contrato = $this->nuevoContrato($this->proyecto, '15000.00');
        $this->nuevoContrato($this->proyecto, '9000.00');
        $proveedor = $contrato->proveedores()->firstOrFail();
        $this->autorizado('20000');
        $compromiso = $this->compromisoActivo('12345.67', ['contrato_id' => $contrato->id]);
        $this->compromisoPropuesto('700');
        $cancelado = $this->compromisoPropuesto('600');
        $this->cerrarCompromiso($cancelado)->assertSessionHasNoErrors();
        $conPagos = $this->gastoConDosComprobantes('4000.10', $compromiso->id);
        $this->pagoRegistrado($conPagos, '2500.05', ['proveedor_id' => $proveedor->id]);
        $this->pagoRegistrado($conPagos, '1500.05', ['proveedor_id' => $proveedor->id]);
        $conBorrador = $this->gastoConfirmado('1000.25', $compromiso->id);
        $this->borradorPago($conBorrador, '500', ['proveedor_id' => $proveedor->id]);
        $anulado = $this->gastoConfirmado('300', $compromiso->id);
        $this->anularGasto($anulado, 'Factura duplicada por el proveedor')->assertSessionHasNoErrors();
        $this->flushSession();

        // Área B con su propio proceso y una orden de su supervisor.
        $this->procesoB = $this->proceso(['codigo' => 'LOGP', 'nombre' => 'Distribución', 'area_id' => $this->otraArea->id]);
        $this->procesoB->usuarios()->attach($this->otroSupervisor, ['activo' => true]);
        $this->ordenB = Operacion::factory()->en($this->otraArea, $this->otroSupervisor)->create(['proceso_id' => $this->procesoB->id, 'codigo' => 'OP-AREA-B-001']);
    }

    public function test_sin_doble_conteo_por_relaciones_multiples(): void
    {
        $d = $this->panel($this->admin);
        $this->assertSame(4, $d['operaciones']['total']);
        $this->assertSame(Operacion::query()->count(), $d['operaciones']['total']);
        $this->assertSame(1, $d['proyectos']['total'], 'El proyecto no se duplica por sus dos contratos.');
        $this->assertSame(1, $d['mantenimiento']['correctivos_abiertos']);
        $this->assertSame(1, $d['tickets']['abiertos']);
        $this->assertSame(Actividad::query()->count(), array_sum(array_column($d['actividades']['estados'], 'total')));
        $this->assertSame(1, $d['actividades']['estados']['completada']['total']);
        $this->assertSame(1, $d['actividades']['estados']['cancelada']['total']);
        $this->assertSame(1, $d['recursos']['total'], 'El recurso no se multiplica por sus reservas.');
        $this->assertSame([1, 1, 1], [$d['recursos']['reservadas'], $d['recursos']['en_uso'], $d['recursos']['devoluciones_pendientes']]);
        // Tareas pendientes de Pedro: las de sus actividades, sin multiplicar por reservas ni otras relaciones.
        $esperadas = Tarea::query()->where('estado', EstadoTarea::Pendiente->value)
            ->whereIn('actividad_id', Actividad::query()->where('responsable_id', $this->pedro->id)->select('id'))->count();
        $this->assertSame($esperadas, $this->panel($this->pedro)['actividades']['tareas_pendientes']);
        $this->assertGreaterThanOrEqual(3, $esperadas);
    }

    public function test_cifras_financieras_coinciden_con_las_consultas_de_m10(): void
    {
        $m = $this->panel($this->auditor)['finanzas']['monedas'];
        $this->assertSame(['XTS'], array_keys($m));
        $x = $m['XTS'];

        $estimado = $autorizado = $comprometido = $disponible = [];
        foreach (Presupuesto::query()->get() as $presupuesto) {
            $r = app(DisponibilidadPresupuestaria::class)->resumen($presupuesto);
            $estimado[] = $r['estimado'];
            $autorizado[] = $r['autorizado'] ?? '0';
            $comprometido[] = $r['comprometido'];
            $disponible[] = $r['disponible'] ?? '0';
        }
        $ordenes = Operacion::query()->pluck('id');
        $gastado = Dinero::sumar($ordenes->map(fn ($id) => app(GastosReales::class)->totalOrden($id)));
        $pagado = Dinero::sumar($ordenes->map(fn ($id) => app(PagosRealizados::class)->totalOrden($id)));
        $pendiente = Dinero::sumar($ordenes->map(fn ($id) => app(PagosRealizados::class)->pendienteOrden($id)));

        $this->assertSame([Dinero::sumar($estimado), Dinero::sumar($autorizado), Dinero::sumar($comprometido), $gastado, $pagado, $pendiente, Dinero::sumar($disponible)],
            [$x['estimado'], $x['autorizado'], $x['comprometido'], $x['gastado'], $x['pagado'], $x['pendiente'], $x['disponible']]);
        // Valores concretos: propuestos/cancelados no comprometen, el anulado no suma, dos pagos y dos comprobantes no multiplican, el borrador no paga.
        $this->assertSame(['20000.00', '12345.67', '5000.35', '4000.10', '1000.25', '7654.33', '-14999.65'],
            [$x['autorizado'], $x['comprometido'], $x['gastado'], $x['pagado'], $x['pendiente'], $x['disponible'], $x['desviacion']]);
        // Coincide con la conciliación M10.5 de la única orden con economía.
        $c = app(ConciliacionEconomica::class)->evaluar($this->ordenProyecto->fresh());
        $this->assertSame([$c['importes']['gastado'], $c['importes']['pagado'], $c['importes']['pendiente_pago'], $c['importes']['desviacion']],
            [$x['gastado'], $x['pagado'], $x['pendiente'], $x['desviacion']]);
    }

    public function test_aislamiento_por_rol_area_y_proceso(): void
    {
        $ruta = route('panel.indicadores');
        // Administrador: operaciones globales sin detalle económico. Auditor (B-01, D-02): con la asignación revocada no ve nada; con los
        // procesos asignados ve sus órdenes y finanzas, sin formularios de modificación.
        $this->actingAs($this->admin)->get($ruta)->assertOk()->assertDontSee('12345.67')->assertSee('OP-AREA-B-001');
        $this->procesoOrden->usuarios()->updateExistingPivot($this->auditor->id, ['activo' => false]);
        $this->assertSame(0, $this->panel($this->auditor)['operaciones']['total']);
        $this->actingAs($this->auditor)->get($ruta)->assertOk()->assertDontSee('12345.67')->assertDontSee('OP-AREA-B-001');
        $this->procesoOrden->usuarios()->updateExistingPivot($this->auditor->id, ['activo' => true]);
        $this->assertSame(3, $this->panel($this->auditor)['operaciones']['total']);
        $this->actingAs($this->auditor)->get($ruta)->assertOk()->assertSee('12345.67')->assertDontSee('OP-AREA-B-001');
        $this->procesoB->usuarios()->attach($this->auditor, ['activo' => true]);
        $auditor = $this->actingAs($this->auditor)->get($ruta)->assertOk()->assertSee('12345.67');
        $this->assertSame(4, $this->panel($this->auditor)['operaciones']['total']);
        $this->assertStringNotContainsString('conciliacion/evaluaciones', $auditor->getContent());
        $this->assertSame(1, substr_count($auditor->getContent(), 'method="POST"'), 'Solo el formulario de cerrar sesión del menú de la cuenta.');
        $this->assertSame(1, substr_count($auditor->getContent(), 'action="'.route('logout').'"'));

        // Supervisora A: su alcance, sin el área B.
        $a = $this->panel($this->laura);
        $this->assertSame(3, $a['operaciones']['total']);
        $this->actingAs($this->laura)->get($ruta)->assertOk()->assertSee('12345.67')->assertDontSee('OP-AREA-B-001');

        // Supervisor B: solo su orden, ninguna cifra ni código de A.
        $b = $this->panel($this->otroSupervisor);
        $this->assertSame([1, 0, 0, []], [$b['operaciones']['total'], $b['proyectos']['total'], $b['tickets']['abiertos'], $b['finanzas']['monedas']]);
        $html = $this->actingAs($this->otroSupervisor)->get($ruta)->assertOk()->assertSee('OP-AREA-B-001')->getContent();
        foreach ([...self::IMPORTES, $this->ordenA->codigo, $this->ordenProyecto->codigo, $this->ordenCorrectiva->codigo, $this->proyecto->codigo] as $ajeno) {
            $this->assertStringNotContainsString($ajeno, $html, "Supervisor B recibió {$ajeno}");
        }

        // Supervisora del área A sin ningún proceso asignado: las órdenes de A tienen proceso, así que no ve nada.
        $sinProceso = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach($sinProceso->id);
        $s = $this->panel($sinProceso);
        $this->assertSame([0, 0, 0, 0, []], [$s['operaciones']['total'], $s['proyectos']['total'], $s['tickets']['abiertos'], $s['mantenimiento']['correctivos_abiertos'], $s['finanzas']['monedas']]);
        $html = $this->actingAs($sinProceso)->get($ruta)->assertOk()->getContent();
        foreach (self::IMPORTES as $importe) {
            $this->assertStringNotContainsString($importe, $html);
        }

        // Operador: solo sus actividades y las órdenes vinculadas a ellas.
        $p = $this->panel($this->pedro);
        $this->assertSame(Operacion::query()->visiblePara($this->pedro)->count(), $p['operaciones']['total']);
        $this->assertSame(Actividad::query()->where('responsable_id', $this->pedro->id)->count(), array_sum(array_column($p['actividades']['estados'], 'total')));
        $this->assertNull($p['finanzas']);
        $this->assertSame(0, $p['proyectos']['total']);
    }

    public function test_operador_no_recibe_importes_ni_atributos_financieros_en_html_ni_json(): void
    {
        foreach ([fn () => $this->actingAs($this->pedro)->get(route('panel.indicadores')), fn () => $this->actingAs($this->pedro)->getJson(route('panel.indicadores'))] as $peticion) {
            $html = $peticion()->assertOk()->getContent();
            foreach ([...self::IMPORTES, 'Situación financiera', 'XTS', 'data-monto', 'Pendiente de pago', 'Comprometido', 'Gastado real',
                'Desviación', 'Solicitudes de cierre', 'cierre financiero', 'Contrato', 'contrato', 'proveedor', 'presupuesto'] as $prohibido) {
                $this->assertStringNotContainsString($prohibido, $html, "El operador recibió «{$prohibido}»");
            }
            $this->assertSame(0, preg_match('/\b\d{1,3}(,\d{3})*\.\d{2}\b/', strip_tags($html)), 'Ninguna cifra con formato monetario.');
        }
        // Un filtro manipulado con su propio proceso no amplía: sigue viendo solo lo suyo.
        $this->assertSame($this->panel($this->pedro)['operaciones']['total'], $this->panel($this->pedro, null, $this->procesoOrden->id)['operaciones']['total']);
        $this->actingAs($this->pedro)->get(route('panel.indicadores', ['proceso' => $this->procesoB->id]))->assertSessionHasErrors('filtros');
    }

    public function test_filtros_manipulados_no_amplian_el_alcance(): void
    {
        $ruta = fn (array $q) => route('panel.indicadores', $q);
        $this->actingAs($this->laura)->get($ruta(['area' => $this->otraArea->id]))->assertSessionHasErrors('filtros');
        $this->actingAs($this->laura)->get($ruta(['proceso' => $this->procesoB->id]))->assertSessionHasErrors('filtros');
        $this->actingAs($this->laura)->get($ruta(['area' => $this->area->id, 'proceso' => $this->procesoB->id]))->assertSessionHasErrors('filtros');
        $this->actingAs($this->otroSupervisor)->get($ruta(['area' => $this->area->id]))->assertSessionHasErrors('filtros');
        $this->actingAs($this->otroSupervisor)->get($ruta(['proceso' => $this->procesoOrden->id]))->assertSessionHasErrors('filtros');
        foreach ([['area' => ['1']], ['area' => 'x'], ['proceso' => '-1'], ['area' => '0']] as $q) {
            $this->actingAs($this->laura)->get($ruta($q))->assertSessionHasErrors();
        }
        // Coherencia: área + proceso contradictorios para el Administrador también se rechazan; filtros válidos restringen.
        $this->actingAs($this->admin)->get($ruta(['area' => $this->otraArea->id, 'proceso' => $this->procesoOrden->id]))->assertSessionHasErrors('filtros');
        $this->assertSame(1, $this->panel($this->admin, $this->otraArea->id)['operaciones']['total']);
        $this->assertSame(3, $this->panel($this->admin, null, $this->procesoOrden->id)['operaciones']['total']);
        $this->assertNull($this->panel($this->admin, $this->otraArea->id)['finanzas']);
    }

    public function test_cambio_de_permisos_del_supervisor_entre_dos_solicitudes(): void
    {
        $this->actingAs($this->laura)->get(route('panel.indicadores'))->assertOk()->assertSee($this->ordenA->codigo)->assertSee('12345.67');
        DB::table('proceso_usuario')->where('proceso_id', $this->procesoOrden->id)->where('user_id', $this->laura->id)->update(['activo' => false]);
        $html = $this->actingAs($this->laura)->get(route('panel.indicadores'))->assertOk()->getContent();
        $this->assertStringNotContainsString($this->ordenA->codigo, $html);
        $this->assertStringNotContainsString('12345.67', $html);
        $this->actingAs($this->laura)->get(route('panel.indicadores', ['proceso' => $this->procesoOrden->id]))->assertSessionHasErrors('filtros');
        // Al retirarla como supervisora del área tampoco conserva datos por la designación anterior.
        DB::table('proceso_usuario')->where('proceso_id', $this->procesoOrden->id)->where('user_id', $this->laura->id)->update(['activo' => true]);
        $this->area->supervisores()->detach($this->laura->id);
        $this->assertSame(Operacion::query()->visiblePara($this->laura->fresh())->count(), $this->panel($this->laura->fresh())['operaciones']['total']);
    }

    public function test_autorizaciones_tecnicas_pendientes_excluyen_las_presupuestarias(): void
    {
        $this->versionCon('15000', false);
        $this->assertSame(1, DB::table('solicitudes_autorizacion')->where('estado', 'pendiente')->where('tipo', 'presupuestaria')->count());
        $this->assertSame(0, $this->panel($this->admin)['pendientes']['autorizaciones_tecnicas']);
        $this->actingAs($this->laura)->post(route('operaciones.autorizaciones.store', $this->ordenA), ['tipo' => 'tecnica'])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->panel($this->admin)['pendientes']['autorizaciones_tecnicas']);
    }

    public function test_rendimiento_sin_n_mas_1_con_datos_representativos(): void
    {
        $contar = function (User $actor): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($actor)->get(route('panel.indicadores'))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $base = ['admin' => $contar($this->admin), 'laura' => $contar($this->laura), 'pedro' => $contar($this->pedro)];
        // Diez órdenes más con tres actividades y dos tareas cada una, en el alcance de Laura y Pedro.
        for ($i = 0; $i < 10; $i++) {
            $orden = Operacion::factory()->en($this->area, $this->laura)->create(['proceso_id' => $this->procesoOrden->id]);
            foreach (Actividad::factory()->count(3)->en($orden, $this->pedro)->create() as $actividad) {
                Tarea::factory()->count(2)->create(['actividad_id' => $actividad->id]);
            }
        }
        $despues = ['admin' => $contar($this->admin), 'laura' => $contar($this->laura), 'pedro' => $contar($this->pedro)];
        foreach ($base as $quien => $n) {
            $this->assertLessThan(60, $despues[$quien], $quien);
            $this->assertLessThanOrEqual($n + 2, $despues[$quien], "Crecimiento por filas en {$quien}: N+1");
        }
    }

    public function test_estados_terminales_y_cierres_pendientes_no_se_presentan_como_finalizados(): void
    {
        $vencida = now(Operacion::ZONA)->subDays(2)->toDateString();
        $inicio = now(Operacion::ZONA)->subDays(5)->toDateString();
        Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Cancelada)->create(['proceso_id' => $this->procesoOrden->id, 'fecha_inicio' => $inicio, 'fecha_limite' => $vencida]);
        $antes = $this->panel($this->admin);
        $this->assertSame(Operacion::query()->atrasadas()->count(), $antes['operaciones']['atrasadas']);

        // Orden concluida técnicamente y conciliada con solicitud de cierre pendiente: sigue en revisión, no finalizada.
        $this->operacion = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)
            ->create(['proceso_id' => $this->procesoOrden->id, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $this->tarea = $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);
        $this->ordenConciliable();
        $this->solicitarHttp()->assertSessionHasNoErrors();
        $d = $this->panel($this->admin);
        $this->assertSame(1, $this->panel($this->auditor)['finanzas']['solicitudes_pendientes']);
        $this->assertSame(0, $d['operaciones']['estados']['finalizada']['total']);
        $this->assertSame(1, $d['operaciones']['estados']['en_revision']['total']);
        $this->actingAs($this->auditor)->get(route('panel.indicadores'))->assertOk()
            ->assertSee('Solicitudes de cierre pendientes')->assertSee('El cierre financiero definitivo sigue pendiente de autorización institucional.')
            ->assertDontSee('Cierres confirmados');
        $this->retirarHttp(CierreFinanciero::query()->sole())->assertSessionHasNoErrors();
        $this->assertSame(0, $this->panel($this->auditor)['finanzas']['solicitudes_pendientes']);
        // Proyecto: cumplimiento por entregables conformes de M8, no avance físico ponderado.
        $avance = $d['proyectos']['avances'][$this->proyecto->id];
        $this->assertSame([0, null], [$avance['total'], $avance['porcentaje']]);
    }
}
