<?php

namespace Tests\Feature\Contabilidad;

use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\TareaTrabajo;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Contabilidad\Importe;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\Feature\Reportes\LecturaDocumentos;
use Tests\TestCase;

/**
 * Casos límite de costos, comprobados en todas las pantallas que muestran el mismo dato (lista y ficha del ticket,
 * reporte de tickets, Gastos, Sueldos, Contabilidad, ficha del mantenimiento, presupuesto y XLSX):
 * - la tarifa queda congelada en cada tramo aunque el Administrador la cambie después;
 * - una tarea pasa de empresa externa a personal interno y de vuelta a otra empresa;
 * - una tarea pendiente de empresa se elimina (su costo previsto desaparece) y se restaura (vuelve);
 * - una tarea interna con horas trabajadas se elimina: las horas ya trabajadas siguen contando;
 * - un correctivo con gasto y horas se cancela y el ticket se resuelve con otro;
 * - los botones de período y el alcance por rol no cambian el total.
 */
class CasosLimiteCostosTest extends TestCase
{
    use ContextoInfraestructura, LecturaDocumentos, RefreshDatabase;

    private const LISTA = ['tareas', 'evidencias', 'materiales', 'equipo'];

    private User $admin;

    private User $sara;

    private User $ajeno;

    private User $ana;

    private User $beto;

    private InfraestructuraCritica $dc;

    private Activo $ups;

    private Proveedor $norte;

    private Proveedor $sur;

    private PresupuestoAnual $presupuesto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA)); // lunes
        $this->admin = User::factory()->administrador()->create();
        $this->sara = $this->crearSupervisor(['name' => 'Sara Supervisora']);
        $this->ajeno = $this->crearSupervisor(['name' => 'Supervisor Ajeno']);
        $this->dc = $this->crearInfraestructura($this->sara, ['codigo' => 'DC-1', 'nombre' => 'Centro de datos']);
        $otra = $this->crearInfraestructura($this->ajeno, ['codigo' => 'OT-1', 'nombre' => 'Otra']);
        $this->crearActivo($otra, null, ['codigo' => 'OT-ACT', 'nombre' => 'Activo ajeno']);
        $this->ana = $this->crearOperador($this->dc, ['name' => 'Ana Operadora']);
        $this->beto = $this->crearOperador($this->dc, ['name' => 'Beto Operador']);
        $this->ana->forceFill(['tarifa_hora' => '50.00'])->save();
        $this->beto->forceFill(['tarifa_hora' => '80.00'])->save();
        $this->ups = $this->crearActivo($this->dc, null, ['codigo' => 'UPS-1', 'nombre' => 'UPS principal']);
        $this->norte = $this->contratista('CTR-1', 'Servicios Norte S. A.');
        $this->sur = $this->contratista('CTR-2', 'Técnica del Sur S. de R. L.');
        $moneda = (new Moneda)->forceFill(['codigo' => 'GTQ', 'nombre' => 'Quetzal', 'activo' => true, 'creado_por_id' => $this->admin->id]);
        $moneda->save();
        $this->actingAs($this->admin)->post(route('presupuestos-anuales.store'), ['anio' => 2026, 'moneda_id' => $moneda->id, 'monto_total' => '500000'])->assertSessionHasNoErrors();
        $this->presupuesto = PresupuestoAnual::query()->sole();
        $this->actingAs($this->admin)->post(route('finanzas.distribuir', $this->presupuesto), ['infraestructura_id' => $this->dc->id, 'monto' => '100000'])->assertSessionHasNoErrors();
    }

    private function contratista(string $codigo, string $nombre): Proveedor
    {
        $p = (new Proveedor)->forceFill(['codigo' => $codigo, 'clase' => Proveedor::CONTRATISTA, 'token_envio' => (string) Str::uuid(), 'razon_social' => $nombre,
            'razon_clave' => Str::lower($nombre), 'contacto_comercial' => 'Contacto', 'correo' => Str::lower($codigo).'@example.test', 'telefono' => '555',
            'activo' => true, 'creado_por_id' => $this->admin->id]);
        $p->save();

        return $p;
    }

    private function como(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u);
    }

    private function ticketConCorrectivo(string $titulo, string $fecha): array
    {
        $this->como($this->ana)->post(route('tickets.store'), ['activo_id' => $this->ups->id, 'tipo' => 'falla', 'titulo' => $titulo,
            'descripcion' => 'Descripción: '.$titulo.'.', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $ticket = Ticket::query()->latest('id')->firstOrFail();

        return [$ticket, $this->correctivo($ticket, $fecha)];
    }

    private function correctivo(Ticket $t, string $fecha): Mantenimiento
    {
        $this->como($this->sara)->post(route('tickets.correctivo', $t), ['fecha_programada' => $fecha, 'prioridad' => 'alta', 'responsable_id' => $this->sara->id])
            ->assertSessionHasNoErrors();

        return Mantenimiento::query()->findOrFail($t->fresh()->mantenimiento_id);
    }

    private function tarea(Mantenimiento $m, array $datos): TareaTrabajo
    {
        $this->como($this->sara)->post(route('mantenimientos.tareas.store', $m), $datos + ['fecha_prevista' => now(Zona::ZONA)->toDateString()])->assertSessionHasNoErrors();

        return TareaTrabajo::query()->latest('id')->firstOrFail();
    }

    private function avance(User $u, TareaTrabajo $t, array $datos): void
    {
        $this->como($u)->patch(route('tareas-trabajo.avance', $t), $datos + ['comentario' => 'Avance'])->assertSessionHasNoErrors();
    }

    private function centavos(array $filtro, ?string $concepto = null): int
    {
        $l = app(CostosOperacion::class)->lineas($this->admin, new FiltrosCosto(...$filtro))->whereIn('concepto', FiltrosCosto::OPERATIVOS);

        return (int) ($concepto ? $l->where('concepto', $concepto) : $l)->sum('centavos');
    }

    /** @return array<string, mixed> */
    private function totales(string $reporte, array $q = [], ?User $u = null): array
    {
        $r = $this->como($u ?? $this->admin)->get(route('reportes.index', $q + ['reporte' => $reporte, 'desde' => '2026-03-01', 'hasta' => '2026-03-31']))->assertOk();

        return collect($r->viewData('totales'))->mapWithKeys(fn ($t) => [$t['etiqueta'] => $t['valor']])->all();
    }

    private static function q(int $centavos): string
    {
        return number_format($centavos / 100, 2, '.', '');
    }

    /** Comprueba que el costo de un ticket es el mismo en la lista, la ficha, el reporte y Contabilidad. */
    private function mismoCostoEnTodasPartes(Ticket $ticket, int $esperado): void
    {
        $ticket->refresh();
        $this->assertSame($esperado, $this->centavos(['mantenimientoId' => $ticket->mantenimiento_id]), 'Contabilidad del correctivo');
        $this->assertSame($esperado, $this->como($this->admin)->get(route('tickets.index'))->assertOk()->viewData('costos')[$ticket->id], 'Lista de tickets');
        $this->assertSame($esperado, $this->como($this->sara)->get(route('tickets.show', $ticket))->assertOk()->viewData('costo'), 'Ficha del ticket');
        $fila = collect($this->como($this->admin)->get(route('reportes.index', ['reporte' => 'tickets', 'desde' => '2026-03-01', 'hasta' => '2026-03-31']))
            ->viewData('paginas')->items())->firstWhere('codigo', $ticket->codigo);
        $this->assertSame(self::q($esperado), $fila['costo'], 'Reporte de tickets');
        $this->como($this->admin)->get(route('mantenimientos.show', $ticket->mantenimiento_id))->assertOk()
            ->assertSee('Total '.Importe::formato($esperado), false);
    }

    public function test_tarifa_congelada_cambios_interno_externo_y_tareas_eliminadas(): void
    {
        [$ticket, $c] = $this->ticketConCorrectivo('El UPS se apaga', '2026-03-03');

        // Tarea A (Ana, Q 50/h): 2 h el martes; el Administrador sube su tarifa a Q 100; 1 h más el miércoles.
        $a = $this->tarea($c, ['descripcion' => 'Cambiar baterías', 'ejecutor' => 'propio', 'responsable_id' => $this->ana->id]);
        $this->travelTo(CarbonImmutable::create(2026, 3, 3, 9, 0, 0, Zona::ZONA));
        $this->avance($this->ana, $a, ['estado' => 'en_progreso', 'horas' => '2']);
        $this->ana->forceFill(['tarifa_hora' => '100.00'])->save();
        $this->travelTo(CarbonImmutable::create(2026, 3, 4, 9, 0, 0, Zona::ZONA));
        $this->avance($this->ana, $a, ['estado' => 'completada', 'horas' => '1']);
        $this->assertSame(20000, $this->centavos(['tareaId' => $a->id]), '2 h × 50 + 1 h × 100: la tarifa queda congelada en cada tramo.');

        // Tarea B: Servicios Norte (Q 1,000) → personal interno (sin costo de empresa) → Técnica del Sur (Q 600).
        $b = $this->tarea($c, ['descripcion' => 'Tarjeta de control', 'ejecutor' => 'contratista', 'contratista_id' => $this->norte->id, 'costo_contratacion' => '1000']);
        $this->assertSame(100000, $this->centavos(['tareaId' => $b->id]));
        $this->como($this->sara)->patch(route('tareas-trabajo.responsable', $b), ['ejecutor' => 'propio', 'responsable_id' => $this->ana->id])->assertSessionHasNoErrors();
        $b->refresh();
        $this->assertSame(['propio', null, null, $this->ana->id], [$b->ejecutor, $b->contratista_id, $b->costo_contratacion, (int) $b->responsable_id]);
        $this->assertSame(0, $this->centavos(['tareaId' => $b->id]), 'Interna y sin horas: no cuesta nada.');
        $this->assertSame('0.00', $this->totales('gastos', ['empresa' => $this->norte->id])['Costo de operación'], 'Norte ya no tiene costo.');
        $this->como($this->sara)->patch(route('tareas-trabajo.responsable', $b), ['ejecutor' => 'contratista', 'contratista_id' => $this->sur->id, 'costo_contratacion' => '600'])
            ->assertSessionHasNoErrors();
        $b->refresh();
        $this->assertSame(['contratista', $this->sur->id, null], [$b->ejecutor, (int) $b->contratista_id, $b->responsable_id]);
        $this->avance($this->sara, $b, ['estado' => 'completada', 'comentario' => 'Factura 77']);
        $this->assertSame(60000, $this->centavos(['tareaId' => $b->id]));

        // Tarea C: empresa pendiente (Q 300 previstos) que se elimina, se restaura y se vuelve a eliminar.
        $tc = $this->tarea($c, ['descripcion' => 'Revisión externa', 'ejecutor' => 'contratista', 'contratista_id' => $this->norte->id, 'costo_contratacion' => '300']);
        $this->assertSame(30000, $this->centavos(['tareaId' => $tc->id]));
        $this->como($this->sara)->delete(route('tareas-trabajo.destroy', $tc), ['motivo' => 'Ya no hace falta', 'confirmacion' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->centavos(['mantenimientoId' => $c->id, 'empresaId' => $this->norte->id]), 'Eliminada: su costo previsto desaparece.');
        $this->como($this->sara)->patch(route('tareas-trabajo.restore', $tc))->assertSessionHasNoErrors();
        $this->assertSame(30000, $this->centavos(['tareaId' => $tc->id]), 'Restaurada: vuelve su costo.');
        $this->como($this->sara)->delete(route('tareas-trabajo.destroy', $tc), ['motivo' => 'Definitivamente no', 'confirmacion' => '1'])->assertSessionHasNoErrors();
        // Una tarea completada no se puede eliminar (su costo no se pierde).
        $this->como($this->sara)->delete(route('tareas-trabajo.destroy', $b), ['motivo' => 'Intento', 'confirmacion' => '1'])->assertForbidden();

        // Tarea D: Beto trabaja 1 h (Q 80) y luego se elimina: las horas trabajadas siguen contando.
        $d = $this->tarea($c, ['descripcion' => 'Diagnóstico', 'ejecutor' => 'propio', 'responsable_id' => $this->beto->id, 'fecha_prevista' => '2026-03-04']);
        $this->avance($this->beto, $d, ['estado' => 'en_progreso', 'horas' => '1']);
        $this->como($this->sara)->delete(route('tareas-trabajo.destroy', $d), ['motivo' => 'Se duplicó con otra', 'confirmacion' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(8000, $this->centavos(['mantenimientoId' => $c->id, 'personaId' => $this->beto->id]));

        // Total: mano de obra 200 + 80, empresa 600 = Q 880, igual en todas las pantallas.
        $this->como($this->sara)->patch(route('mantenimientos.estado', $c), ['estado' => 'en_revision'])->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('mantenimientos.revision', $c), ['resultado' => 'conforme', 'lista' => self::LISTA])->assertSessionHasNoErrors();
        $this->assertSame('resuelto', $ticket->fresh()->estado->value);
        $this->mismoCostoEnTodasPartes($ticket, 88000);
        $g = $this->totales('gastos', ['activo' => $this->ups->id]);
        $this->assertSame(['280.00', '600.00', '0.00', '880.00'], [$g['Mano de obra interna'], $g['Contratación externa'], $g['Materiales'], $g['Costo de operación']]);
        $this->assertSame(['600.00', '0.00'], [$this->totales('gastos', ['empresa' => $this->sur->id])['Costo de operación'], $this->totales('gastos', ['empresa' => $this->norte->id])['Costo de operación']]);
        $s = $this->totales('sueldos', ['persona' => $this->ana->id]);
        $this->assertSame(['3.000', '200.00'], [$s['Horas'], $s['Gasto en sueldos']], 'Sueldos usa la tarifa congelada.');
        $this->assertSame('280.00', $this->totales('sueldos')['Gasto en sueldos']);
        $this->assertSame('880.00', $this->totales('tickets')['Costo de los correctivos']);
        $this->assertSame(88000, $this->como($this->admin)->get(route('contabilidad.index', ['desde' => '2026-03-01', 'hasta' => '2026-03-31']))->assertOk()->viewData('directoTotal'));
        $this->assertSame(60000, app(EstadoCuentaInfraestructura::class)->calcular($this->presupuesto->fresh(), $this->dc->id)['ejecutado'],
            'Solo descuenta del presupuesto la empresa externa que completó su tarea (Sur, Q 600); los sueldos no.');
    }

    public function test_correctivo_cancelado_con_gasto_y_horas_y_ticket_resuelto_con_otro(): void
    {
        [$ticket, $primero] = $this->ticketConCorrectivo('Alarma del UPS', '2026-03-03');
        $a = $this->tarea($primero, ['descripcion' => 'Diagnóstico', 'ejecutor' => 'propio', 'responsable_id' => $this->ana->id]);
        $this->travelTo(CarbonImmutable::create(2026, 3, 3, 9, 0, 0, Zona::ZONA));
        $this->avance($this->ana, $a, ['estado' => 'en_progreso', 'horas' => '1']);
        $this->como($this->sara)->post(route('mantenimientos.movimientos.store', $primero), ['tipo' => 'gasto', 'descripcion' => 'Repuesto equivocado',
            'fecha' => '2026-03-03', 'monto' => '200'])->assertSessionHasNoErrors();
        $this->como($this->sara)->patch(route('mantenimientos.estado', $primero), ['estado' => 'cancelado', 'comentario' => 'Se atenderá con el fabricante'])->assertSessionHasNoErrors();
        $this->assertSame(['cancelado', 'en_evaluacion', null], [$primero->fresh()->estado->value, $ticket->fresh()->estado->value, $ticket->fresh()->mantenimiento_id]);
        $this->assertSame(25000, $this->centavos(['mantenimientoId' => $primero->id]), 'Lo gastado en el correctivo cancelado se conserva: Q 50 de horas + Q 200.');
        $this->como($this->admin)->get(route('tickets.index'))->assertOk()->assertDontSee('data-costo-ticket>Q', false);

        $segundo = $this->correctivo($ticket, '2026-03-05');
        $b = $this->tarea($segundo, ['descripcion' => 'Fabricante', 'ejecutor' => 'contratista', 'contratista_id' => $this->norte->id, 'fecha_prevista' => '2026-03-05']);
        $this->avance($this->sara, $b, ['estado' => 'completada', 'comentario' => 'Factura 9', 'costo_contratacion' => '500']);
        $this->como($this->sara)->patch(route('mantenimientos.estado', $segundo), ['estado' => 'en_revision'])->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('mantenimientos.revision', $segundo), ['resultado' => 'conforme', 'lista' => self::LISTA])->assertSessionHasNoErrors();
        $this->assertSame('resuelto', $ticket->fresh()->estado->value);

        // El ticket muestra el correctivo vigente; Gastos, Contabilidad y presupuesto incluyen también lo gastado en el cancelado.
        $this->mismoCostoEnTodasPartes($ticket, 50000);
        $this->assertSame('500.00', $this->totales('tickets')['Costo de los correctivos']);
        $g = $this->totales('gastos', ['activo' => $this->ups->id]);
        $this->assertSame(['50.00', '500.00', '200.00', '750.00'], [$g['Mano de obra interna'], $g['Contratación externa'], $g['Otros costos'], $g['Costo de operación']]);
        $this->assertSame(75000, $this->como($this->admin)->get(route('contabilidad.index', ['desde' => '2026-03-01', 'hasta' => '2026-03-31']))->viewData('directoTotal'));
        $this->assertSame(70000, app(EstadoCuentaInfraestructura::class)->calcular($this->presupuesto->fresh(), $this->dc->id)['ejecutado'],
            'El gasto de Q 200 del cancelado y los Q 500 de la empresa externa del vigente.');
        $m = $this->totales('mantenimiento', ['tipo' => 'correctivo']);
        $this->assertSame([2, 1, 1], [$m['Total de registros'], $m['Mantenimiento · Cerrado'], $m['Mantenimiento · Cancelado']]);
    }

    public function test_periodos_alcance_y_descargas_dan_el_mismo_total(): void
    {
        [, $c] = $this->ticketConCorrectivo('Falla', '2026-03-03');
        $a = $this->tarea($c, ['descripcion' => 'Interna', 'ejecutor' => 'propio', 'responsable_id' => $this->ana->id]);
        $b = $this->tarea($c, ['descripcion' => 'Externa', 'ejecutor' => 'contratista', 'contratista_id' => $this->norte->id, 'costo_contratacion' => '400', 'fecha_prevista' => '2026-03-10']);
        $this->travelTo(CarbonImmutable::create(2026, 3, 3, 9, 0, 0, Zona::ZONA));
        $this->avance($this->ana, $a, ['estado' => 'completada', 'horas' => '2']); // Q 100 el 3/03
        $this->travelTo(CarbonImmutable::create(2026, 3, 10, 9, 0, 0, Zona::ZONA));
        $this->avance($this->sara, $b, ['estado' => 'completada']); // Q 400 el 10/03

        // Contabilidad: cualquier agrupación (día, semana, mes, año) da el mismo total en el mismo rango.
        foreach (['dia', 'semana', 'mes', 'anio'] as $agrupacion) {
            $r = $this->como($this->admin)->get(route('contabilidad.index', ['agrupacion' => $agrupacion, 'desde' => '2026-03-01', 'hasta' => '2026-03-31']))->assertOk();
            $this->assertSame(50000, $r->viewData('directoTotal'), "Agrupación {$agrupacion}");
        }
        // Rangos parciales suman el total.
        $semana1 = $this->como($this->admin)->get(route('contabilidad.index', ['desde' => '2026-03-01', 'hasta' => '2026-03-07']))->viewData('directoTotal');
        $resto = $this->como($this->admin)->get(route('contabilidad.index', ['desde' => '2026-03-08', 'hasta' => '2026-03-31']))->viewData('directoTotal');
        $this->assertSame([10000, 40000], [$semana1, $resto]);
        $this->assertSame('100.00', $this->totales('gastos', ['desde' => '2026-03-01', 'hasta' => '2026-03-07'])['Costo de operación']);

        // Alcance: la Supervisora ve lo mismo; el supervisor ajeno, nada; el operador no entra a Contabilidad.
        $this->assertSame(50000, $this->como($this->sara)->get(route('contabilidad.index', ['desde' => '2026-03-01', 'hasta' => '2026-03-31']))->viewData('directoTotal'));
        $this->assertSame(0, $this->como($this->ajeno)->get(route('contabilidad.index', ['desde' => '2026-03-01', 'hasta' => '2026-03-31']))->viewData('directoTotal'));
        $this->assertSame('0.00', $this->totales('gastos', [], $this->ajeno)['Costo de operación']);
        $this->como($this->ana)->get(route('contabilidad.index'))->assertForbidden();
        $this->como($this->ajeno)->get(route('tickets.index'))->assertOk()->assertDontSee('data-costo-ticket', false);

        // Descargas: el XLSX de Gastos y el de Contabilidad suman lo mismo que la pantalla.
        $hojas = $this->leerXlsx($this->como($this->admin)->get(route('reportes.exportar', ['reporte' => 'gastos', 'formato' => 'xlsx', 'desde' => '2026-03-01', 'hasta' => '2026-03-31']))->assertOk()->getContent());
        $col = array_search('Total', $this->encabezadosXlsx($hojas), true);
        $this->assertSame(50000, (int) round(array_sum(array_map(fn ($f) => (float) $f[$col], $this->datosXlsx($hojas))) * 100));
        $resumen = $this->como($this->admin)->get(route('contabilidad.descargar', ['vista' => 'resumen', 'desde' => '2026-03-01', 'hasta' => '2026-03-31']))->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $resumen->headers->get('Content-Type'));
        $pdf = $this->como($this->admin)->get(route('reportes.exportar', ['reporte' => 'gastos', 'formato' => 'pdf', 'desde' => '2026-03-01', 'hasta' => '2026-03-31']))->assertOk();
        $this->assertStringContainsString('500.00', $this->textoPdf($pdf->getContent()));
    }
}
