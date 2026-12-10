<?php

namespace Tests\Feature\Tickets;

use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\SolicitudMaterial;
use App\Models\TareaTrabajo;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\Feature\Reportes\LecturaDocumentos;
use Tests\TestCase;

/**
 * Recorrido completo de tickets con gastos y reportes:
 * - T1 (falla del UPS): correctivo con una tarea interna (horas y materiales) y otra de empresa externa, un gasto
 *   adicional, revisión no conforme que reabre la tarea interna y cierre conforme: el ticket queda resuelto.
 * - T2 (falla del aire acondicionado): correctivo solo con empresa externa, cerrado: resuelto.
 * - T3 (solicitud en la bomba de otra infraestructura): descartado con motivo, sin costo.
 * - T4 (alarma del UPS): el primer correctivo se cancela (vuelve a evaluación) y el segundo queda en ejecución.
 * Después se comprueba que costos, reporte de tickets, gastos de correctivos, sueldos, tiempo, mantenimiento,
 * presupuesto y fichas muestran exactamente lo registrado, con el alcance de cada rol.
 */
class RecorridoTicketsTest extends TestCase
{
    use ContextoInfraestructura, LecturaDocumentos, RefreshDatabase;

    private const LISTA = ['tareas', 'evidencias', 'materiales', 'equipo'];

    private User $admin;

    private User $sara;

    private User $ajeno;

    private User $ana;   // Q 50.00/h

    private User $beto;  // Q 80.00/h

    private InfraestructuraCritica $dc;

    private InfraestructuraCritica $planta;

    private Activo $ups;

    private Activo $aire;

    private Activo $bomba;

    private Proveedor $norte;

    private Proveedor $sur;

    private PresupuestoAnual $presupuesto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA)); // lunes
        $this->admin = User::factory()->administrador()->create(['name' => 'Admin Recorrido']);
        $this->sara = $this->crearSupervisor(['name' => 'Sara Supervisora']);
        $this->ajeno = $this->crearSupervisor(['name' => 'Supervisor Ajeno']);
        $this->dc = $this->crearInfraestructura($this->sara, ['codigo' => 'DC-1', 'nombre' => 'Centro de datos']);
        $this->planta = $this->crearInfraestructura($this->sara, ['codigo' => 'PL-1', 'nombre' => 'Planta de bombeo']);
        $otra = $this->crearInfraestructura($this->ajeno, ['codigo' => 'OT-1', 'nombre' => 'Otra infraestructura']);
        $this->ana = $this->crearOperador($this->dc, ['name' => 'Ana Operadora']);
        $this->beto = $this->crearOperador($this->dc, ['name' => 'Beto Operador'], $this->planta);
        $this->ana->forceFill(['tarifa_hora' => '50.00'])->save();
        $this->beto->forceFill(['tarifa_hora' => '80.00'])->save();
        $this->ups = $this->crearActivo($this->dc, null, ['codigo' => 'UPS-1', 'nombre' => 'UPS principal']);
        $this->aire = $this->crearActivo($this->dc, null, ['codigo' => 'AA-1', 'nombre' => 'Aire de precisión']);
        $this->bomba = $this->crearActivo($this->planta, null, ['codigo' => 'BOM-1', 'nombre' => 'Bomba principal']);
        $this->crearActivo($otra, null, ['codigo' => 'OT-ACT', 'nombre' => 'Activo ajeno']);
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

    private function registrar(User $actor, Activo $activo, string $tipo, string $titulo): Ticket
    {
        $this->como($actor)->post(route('tickets.store'), ['activo_id' => $activo->id, 'tipo' => $tipo, 'titulo' => $titulo,
            'descripcion' => 'Descripción del problema: '.$titulo.'.', 'token_envio' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();

        return Ticket::query()->latest('id')->firstOrFail();
    }

    private function correctivo(Ticket $t, string $fecha, string $prioridad): Mantenimiento
    {
        $this->como($this->sara)->post(route('tickets.correctivo', $t), ['fecha_programada' => $fecha, 'prioridad' => $prioridad, 'responsable_id' => $this->sara->id])
            ->assertRedirect()->assertSessionHasNoErrors();

        return Mantenimiento::query()->findOrFail($t->fresh()->mantenimiento_id);
    }

    private function tarea(Mantenimiento $m, array $datos): TareaTrabajo
    {
        $this->como($this->sara)->post(route('mantenimientos.tareas.store', $m), $datos + ['fecha_prevista' => '2026-03-03'])->assertSessionHasNoErrors();

        return TareaTrabajo::query()->latest('id')->firstOrFail();
    }

    private function cerrar(Mantenimiento $m): void
    {
        $this->como($this->sara)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_revision'])->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('mantenimientos.revision', $m), ['resultado' => 'conforme', 'lista' => self::LISTA])->assertSessionHasNoErrors();
    }

    /** @return array<string, mixed> */
    private function totales(string $reporte, array $q = [], ?User $u = null): array
    {
        $r = $this->como($u ?? $this->admin)->get(route('reportes.index', $q + ['reporte' => $reporte, 'desde' => '2026-03-01', 'hasta' => '2026-03-31']))->assertOk();

        return collect($r->viewData('totales'))->mapWithKeys(fn ($t) => [$t['etiqueta'] => $t['valor']])->all();
    }

    /** @return list<array<string, mixed>> */
    private function filas(string $reporte, array $q = [], ?User $u = null): array
    {
        return $this->como($u ?? $this->admin)->get(route('reportes.index', $q + ['reporte' => $reporte, 'desde' => '2026-03-01', 'hasta' => '2026-03-31']))
            ->assertOk()->viewData('paginas')->items();
    }

    public function test_recorrido_de_tickets_con_correctivos_gastos_y_reportes(): void
    {
        // Registro: los operadores reportan sobre activos de su alcance; no sobre uno ajeno.
        $t1 = $this->registrar($this->ana, $this->ups, 'falla', 'El UPS no sostiene la carga');
        $t2 = $this->registrar($this->beto, $this->aire, 'falla', 'El aire de precisión no enfría');
        $t3 = $this->registrar($this->beto, $this->bomba, 'solicitud', 'Pintar la caseta de la bomba');
        $t4 = $this->registrar($this->ana, $this->ups, 'falla', 'Alarma intermitente del UPS');
        $this->como($this->ana)->post(route('tickets.store'), ['activo_id' => Activo::query()->where('codigo', 'OT-ACT')->value('id'), 'tipo' => 'falla',
            'titulo' => 'Activo de otra infraestructura', 'descripcion' => 'No debería poder reportarlo.', 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('activo_id');
        $this->assertSame(['registrado'], Ticket::query()->pluck('estado')->map->value->unique()->values()->all());
        // Solo la Supervisora decide; el Administrador y el supervisor ajeno no.
        $this->como($this->admin)->patch(route('tickets.evaluar', $t1))->assertForbidden();
        $this->como($this->ajeno)->get(route('tickets.show', $t1))->assertForbidden();

        // ---- T1: correctivo alto con tarea interna (Ana: horas y cable) y tarea de Servicios Norte; gasto adicional.
        $this->como($this->sara)->patch(route('tickets.evaluar', $t1))->assertSessionHasNoErrors();
        $c1 = $this->correctivo($t1, '2026-03-03', 'alta');
        $this->assertSame(['con_mantenimiento', 'correctivo', 'aprobado', 'alta'], [$t1->fresh()->estado->value, $c1->tipo->value, $c1->estado->value, $c1->prioridad->value]);
        $baterias = $this->tarea($c1, ['descripcion' => 'Cambiar baterías', 'ejecutor' => 'propio', 'responsable_id' => $this->ana->id]);
        $tarjeta = $this->tarea($c1, ['descripcion' => 'Reemplazar tarjeta de control', 'ejecutor' => 'contratista', 'contratista_id' => $this->norte->id, 'costo_contratacion' => '4500']);
        $this->como($this->sara)->post(route('materiales.store'), ['codigo' => 'CAB-01', 'nombre' => 'Cable de batería', 'unidad' => 'metros',
            'infraestructura_id' => $this->dc->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $cable = Material::query()->sole();
        $this->como($this->sara)->post(route('materiales.entrada', $cable), ['cantidad' => '20', 'costo_unitario' => '20', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->travelTo(CarbonImmutable::create(2026, 3, 3, 9, 0, 0, Zona::ZONA));
        $this->como($this->ana)->patch(route('tareas-trabajo.avance', $baterias), ['estado' => 'en_progreso', 'comentario' => 'Pido cable',
            'materiales' => [['material_id' => $cable->id, 'cantidad' => '5']]])->assertSessionHasNoErrors();
        $this->assertSame('en_ejecucion', $c1->fresh()->estado->value, 'El primer avance lo pone en ejecución.');
        $solicitud = SolicitudMaterial::query()->sole();
        $linea = $solicitud->lineas()->sole();
        $this->como($this->sara)->patch(route('solicitudes-material.decidir', $solicitud), ['autorizadas' => [$linea->id => '5']])->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('solicitudes-material.entregar', $solicitud))->assertSessionHasNoErrors();
        $this->como($this->ana)->post(route('solicitudes-material.uso', $solicitud), ['consumidas' => [$linea->id => '4']])->assertSessionHasNoErrors();
        $this->como($this->ana)->patch(route('tareas-trabajo.avance', $baterias), ['estado' => 'completada', 'comentario' => 'Baterías cambiadas', 'horas' => '2'])->assertSessionHasNoErrors();
        $this->como($this->sara)->patch(route('tareas-trabajo.avance', $tarjeta), ['estado' => 'completada', 'comentario' => 'Factura 1001'])->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('mantenimientos.movimientos.store', $c1), ['tipo' => 'gasto', 'descripcion' => 'Fusibles de repuesto',
            'fecha' => '2026-03-03', 'monto' => '350'])->assertSessionHasNoErrors();
        // Revisión no conforme: se reabre la tarea de Ana; el ticket sigue con mantenimiento.
        $this->como($this->sara)->patch(route('mantenimientos.estado', $c1), ['estado' => 'en_revision'])->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('mantenimientos.revision', $c1), ['resultado' => 'no_conforme', 'observaciones' => 'Revisar el apriete de bornes',
            'reabrir' => [$baterias->id]])->assertSessionHasNoErrors();
        $this->assertSame(['en_ejecucion', 'con_mantenimiento'], [$c1->fresh()->estado->value, $t1->fresh()->estado->value]);
        $this->travelTo(CarbonImmutable::create(2026, 3, 4, 9, 0, 0, Zona::ZONA));
        $this->como($this->ana)->patch(route('tareas-trabajo.avance', $baterias), ['estado' => 'completada', 'comentario' => 'Bornes ajustados', 'horas' => '0.5'])->assertSessionHasNoErrors();
        $this->cerrar($c1);
        $this->assertSame(['finalizado', 'resuelto'], [$c1->fresh()->estado->value, $t1->fresh()->estado->value]);
        $this->assertNotNull($t1->fresh()->resuelto_at);
        $c1Costos = ['mano_obra' => 12500, 'contratacion' => 450000, 'materiales' => 8000, 'otros' => 35000]; // 2.5 h × 50; 4 m × 20

        // ---- T2: correctivo medio, solo empresa externa (Técnica del Sur, Q 1,200 con la factura); resuelto.
        $c2 = $this->correctivo($t2, '2026-03-04', 'media');
        $compresor = $this->tarea($c2, ['descripcion' => 'Cambiar compresor', 'ejecutor' => 'contratista', 'contratista_id' => $this->sur->id, 'fecha_prevista' => '2026-03-04']);
        $this->como($this->sara)->patch(route('tareas-trabajo.avance', $compresor), ['estado' => 'completada', 'comentario' => 'Factura 55', 'costo_contratacion' => '1,200'])->assertSessionHasNoErrors();
        $this->cerrar($c2);
        $this->assertSame('resuelto', $t2->fresh()->estado->value);

        // ---- T3: descartado con motivo (no genera costo ni correctivo).
        $this->como($this->sara)->patch(route('tickets.descartar', $t3), ['motivo' => 'x'])->assertSessionHasErrorsIn('descartar', 'motivo');
        $this->como($this->sara)->patch(route('tickets.descartar', $t3), ['motivo' => 'Se atenderá en el plan anual de pintura'])->assertSessionHasNoErrors();
        $this->assertSame(['descartado', null], [$t3->fresh()->estado->value, $t3->fresh()->mantenimiento_id]);
        $this->como($this->sara)->post(route('tickets.correctivo', $t3), ['fecha_programada' => '2026-03-05'])->assertSessionHasErrors('ticket');

        // ---- T4: el primer correctivo se cancela y el ticket vuelve a evaluación; el segundo queda en ejecución.
        $c4a = $this->correctivo($t4, '2026-03-05', 'baja');
        $this->como($this->sara)->patch(route('mantenimientos.estado', $c4a), ['estado' => 'cancelado', 'comentario' => 'Se programó en la fecha equivocada'])->assertSessionHasNoErrors();
        $this->assertSame(['en_evaluacion', null], [$t4->fresh()->estado->value, $t4->fresh()->mantenimiento_id]);
        $c4 = $this->correctivo($t4, '2026-03-06', 'media');
        $alarma = $this->tarea($c4, ['descripcion' => 'Diagnóstico de la alarma', 'ejecutor' => 'propio', 'responsable_id' => $this->beto->id, 'fecha_prevista' => '2026-03-06']);
        $this->travelTo(CarbonImmutable::create(2026, 3, 6, 9, 0, 0, Zona::ZONA));
        $this->como($this->beto)->patch(route('tareas-trabajo.avance', $alarma), ['estado' => 'en_progreso', 'comentario' => 'Revisando', 'horas' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(['con_mantenimiento', 'en_ejecucion'], [$t4->fresh()->estado->value, $c4->fresh()->estado->value]);

        // ---- Costos de cada correctivo: exactamente lo registrado (el cancelado, nada).
        $costos = app(CostosOperacion::class);
        $de = fn (Mantenimiento $m, string $c) => (int) $costos->lineas($this->admin, new FiltrosCosto(mantenimientoId: $m->id))->where('concepto', $c)->sum('centavos');
        foreach ($c1Costos as $concepto => $centavos) {
            $this->assertSame($centavos, $de($c1, $concepto), "C1 · {$concepto}");
        }
        $this->assertSame(120000, $de($c2, 'contratacion'));
        $this->assertSame(0, $costos->lineas($this->admin, new FiltrosCosto(mantenimientoId: $c4a->id))->count());
        $this->assertSame(8000, $de($c4, 'mano_obra'));
        $totalC1 = array_sum($c1Costos);
        $totalCorrectivos = $totalC1 + 120000 + 8000;
        $this->assertSame(633500, $totalCorrectivos);

        // ---- Reporte de tickets: estados, abiertos, con correctivo; filtros; fecha de cierre; XLSX y PDF.
        $t = $this->totales('tickets');
        $this->assertSame([4, 2, 1, 1, 0, 0, 1, 3], [$t['Total de tickets'], $t['Estado: Resuelto'], $t['Estado: Descartado'], $t['Estado: Con mantenimiento'],
            $t['Estado: Registrado'], $t['Estado: En evaluación'], $t['Abiertos (sin resolver ni descartar)'], $t['Con mantenimiento correctivo']]);
        $filas = collect($this->filas('tickets'))->keyBy('codigo');
        $this->assertSame([$c1->codigo, 'Resuelto', 'Alta'], [$filas[$t1->codigo]['orden'], $filas[$t1->codigo]['estado'], $filas[$t1->codigo]['prioridad']]);
        $this->assertSame([$c4->codigo, 'Con mantenimiento', 'Media'], [$filas[$t4->codigo]['orden'], $filas[$t4->codigo]['estado'], $filas[$t4->codigo]['prioridad']]);
        $this->assertSame([null, 'Descartado'], [$filas[$t3->codigo]['orden'], $filas[$t3->codigo]['estado']]);
        $this->assertSame([$t3->codigo], array_column($this->filas('tickets', ['tipo' => 'solicitud']), 'codigo'));
        $this->assertSame([$t3->codigo], array_column($this->filas('tickets', ['infraestructura' => $this->planta->id]), 'codigo'));
        $this->assertEqualsCanonicalizing([$t1->codigo, $t4->codigo], array_column($this->filas('tickets', ['activo' => $this->ups->id]), 'codigo'));
        $this->assertEqualsCanonicalizing([$t1->codigo, $t2->codigo], array_column($this->filas('tickets', ['estado' => 'resuelto']), 'codigo'));
        $this->assertEqualsCanonicalizing([$t1->codigo, $t2->codigo, $t3->codigo], array_column($this->filas('tickets', ['fecha' => 'cierre']), 'codigo'), 'Cerrados en marzo.');
        $consulta = ['reporte' => 'tickets', 'desde' => '2026-03-01', 'hasta' => '2026-03-31'];
        $this->assertCount(4, $this->datosXlsx($this->leerXlsx($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'xlsx'] + $consulta))->assertOk()->getContent())));
        $this->assertStringContainsString($t4->codigo, $this->textoPdf($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'pdf'] + $consulta))->assertOk()->getContent()));
        // Costo del correctivo por ticket (el vigente: en T4 no cuenta el cancelado) y su total; mismo dato en XLSX y PDF.
        $this->assertSame(['5055.00', '1200.00', null, '80.00'], [$filas[$t1->codigo]['costo'], $filas[$t2->codigo]['costo'], $filas[$t3->codigo]['costo'], $filas[$t4->codigo]['costo']]);
        $this->assertSame('6335.00', $t['Costo de los correctivos']);
        $this->assertSame('6255.00', $this->totales('tickets', ['estado' => 'resuelto'])['Costo de los correctivos']);
        $this->assertSame('5135.00', $this->totales('tickets', ['activo' => $this->ups->id])['Costo de los correctivos']);
        $this->assertSame('0.00', $this->totales('tickets', ['infraestructura' => $this->planta->id])['Costo de los correctivos']);
        $this->assertSame('6335.00', $this->totales('tickets', [], $this->sara)['Costo de los correctivos'], 'La Supervisora ve los importes de su alcance.');
        $hojasT = $this->leerXlsx($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'xlsx'] + $consulta))->assertOk()->getContent());
        $colCosto = array_search('Costo del correctivo', $this->encabezadosXlsx($hojasT), true);
        $this->assertNotFalse($colCosto);
        $this->assertEqualsWithDelta(6335.0, array_sum(array_map(fn ($f) => (float) $f[$colCosto], $this->datosXlsx($hojasT))), 0.001);
        $this->assertStringContainsString('Costo del correctivo', $this->textoPdf($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'pdf'] + $consulta))->assertOk()->getContent()));
        // El operador consulta sus tickets sin importes.
        $ana = $this->como($this->ana)->get(route('reportes.index', $consulta))->assertOk();
        $this->assertArrayNotHasKey('Costo de los correctivos', collect($ana->viewData('totales'))->keyBy('etiqueta')->all());
        $this->assertArrayNotHasKey('costo', $this->filas('tickets', [], $this->ana)[0]);
        $ana->assertDontSee('Costo de los correctivos')->assertDontSee('>Costo del correctivo<', false);
        // Alcance: el supervisor ajeno no ve ninguno; cada operador ve los de sus infraestructuras.
        $this->assertSame([], $this->filas('tickets', [], $this->ajeno));
        $this->assertNotContains($t3->codigo, array_column($this->filas('tickets', [], $this->ana), 'codigo'));

        // ---- Gastos de los correctivos: por tipo, activo, ejecución, empresa y día; XLSX igual.
        $g = $this->totales('gastos', ['tipo_mantenimiento' => 'correctivo']);
        $this->assertSame(['205.00', '5700.00', '80.00', '350.00', '6335.00'], [$g['Mano de obra interna'], $g['Contratación externa'], $g['Materiales'], $g['Otros costos'], $g['Costo de operación']]);
        $this->assertSame('6335.00', $this->totales('gastos')['Costo de operación'], 'Solo hay costos de correctivos.');
        $this->assertSame('0.00', $this->totales('gastos', ['tipo_mantenimiento' => 'preventivo'])['Costo de operación']);
        $this->assertSame(self::q($totalC1 + 8000), $this->totales('gastos', ['activo' => $this->ups->id])['Costo de operación'], 'UPS: correctivo de T1 + el de T4.');
        $this->assertSame('1200.00', $this->totales('gastos', ['activo' => $this->aire->id])['Costo de operación']);
        $this->assertSame('0.00', $this->totales('gastos', ['infraestructura' => $this->planta->id])['Costo de operación'], 'El ticket descartado no cuesta.');
        $this->assertSame('285.00', $this->totales('gastos', ['ejecucion' => 'interna'])['Costo de operación'], 'Mano de obra 205 + materiales 80.');
        $this->assertSame('5700.00', $this->totales('gastos', ['ejecucion' => 'externa'])['Costo de operación']);
        $this->assertSame('4500.00', $this->totales('gastos', ['empresa' => $this->norte->id])['Costo de operación']);
        $this->assertSame('1200.00', $this->totales('gastos', ['empresa' => $this->sur->id])['Costo de operación']);
        $dia3 = $this->totales('gastos', ['desde' => '2026-03-03', 'hasta' => '2026-03-03']);
        $this->assertSame(['100.00', '4500.00', '80.00', '350.00'], [$dia3['Mano de obra interna'], $dia3['Contratación externa'], $dia3['Materiales'], $dia3['Otros costos']]);
        $gConsulta = ['reporte' => 'gastos', 'desde' => '2026-03-01', 'hasta' => '2026-03-31', 'tipo_mantenimiento' => 'correctivo'];
        $hojas = $this->leerXlsx($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'xlsx'] + $gConsulta))->assertOk()->getContent());
        $columna = array_search('Total', $this->encabezadosXlsx($hojas), true);
        $this->assertSame($totalCorrectivos, (int) round(array_sum(array_map(fn ($f) => (float) $f[$columna], $this->datosXlsx($hojas))) * 100));

        // ---- Sueldos, tiempo y mantenimiento.
        $s = $this->totales('sueldos', ['tipo_mantenimiento' => 'correctivo']);
        $this->assertSame(['3.500', '205.00', 2], [$s['Horas'], $s['Gasto en sueldos'], $s['Personas']]);
        $this->assertSame(['2.500', '125.00'], [$this->totales('sueldos', ['persona' => $this->ana->id])['Horas'], $this->totales('sueldos', ['persona' => $this->ana->id])['Gasto en sueldos']]);
        $this->assertSame('3.500', $this->totales('tiempo')['Horas-persona']);
        $m = $this->totales('mantenimiento', ['tipo' => 'correctivo']);
        $this->assertSame([4, 2, 1, 1], [$m['Total de registros'], $m['Mantenimiento · Cerrado'], $m['Mantenimiento · Cancelado'], $m['Mantenimiento · En ejecución']]);

        // ---- Presupuesto y fichas.
        $this->assertSame(605000, app(EstadoCuentaInfraestructura::class)->calcular($this->presupuesto->fresh(), $this->dc->id)['ejecutado'],
            'El gasto de fusibles (Q 350) y las empresas externas de las tareas completadas (Q 5,700).');
        $this->como($this->sara)->get(route('tickets.show', $t1))->assertOk()->assertSee('Resuelto')->assertSee($c1->codigo);
        $this->como($this->ana)->get(route('tickets.show', $t4))->assertOk()->assertSee('Con mantenimiento')->assertSee($c4->codigo);
        $this->como($this->beto)->get(route('tickets.show', $t3))->assertOk()->assertSee('Se atenderá en el plan anual de pintura');
        $this->como($this->admin)->get(route('mantenimientos.show', $c1))->assertOk()->assertSee('data-costo-trabajo', false)->assertSee('4,500.00')->assertSee('350.00');
        $this->como($this->ana)->get(route('mantenimientos.show', $c1))->assertOk()->assertDontSee('4,500.00')->assertDontSee('data-costo-trabajo', false);
        $this->como($this->ana)->get(route('reportes.index', $gConsulta))->assertForbidden();

        // Lista y ficha de tickets: costo del correctivo vigente para quien ve importes; el operador no lo ve.
        $lista = $this->como($this->admin)->get(route('tickets.index'))->assertOk()->assertSee('Costo');
        $costosLista = $lista->viewData('costos');
        $this->assertSame([$t1->id => 505500, $t2->id => 120000, $t4->id => 8000], $costosLista->sortKeys()->all(), 'T3 (descartado) sin costo.');
        $lista->assertSee('Q 5,055.00')->assertSee('Q 1,200.00')->assertSee('Q 80.00');
        $this->assertSame(505500, $this->como($this->sara)->get(route('tickets.index'))->assertOk()->viewData('costos')[$t1->id]);
        $this->como($this->sara)->get(route('tickets.show', $t1))->assertOk()->assertSee('Costo del correctivo')->assertSee('Q 5,055.00');
        $this->como($this->admin)->get(route('tickets.show', $t4))->assertOk()->assertSee('Q 80.00');
        $this->como($this->sara)->get(route('tickets.show', $t3))->assertOk()->assertDontSee('Costo del correctivo');
        $listaAna = $this->como($this->ana)->get(route('tickets.index'))->assertOk()->assertDontSee('data-costo-ticket', false)->assertDontSee('Q 5,055.00');
        $this->assertFalse($listaAna->viewData('verCostos'));
        $this->como($this->ana)->get(route('tickets.show', $t1))->assertOk()->assertDontSee('Costo del correctivo')->assertDontSee('Q 5,055.00');
    }

    private static function q(int $centavos): string
    {
        return number_format($centavos / 100, 2, '.', '');
    }
}
