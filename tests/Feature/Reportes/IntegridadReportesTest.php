<?php

namespace Tests\Feature\Reportes;

use App\Actions\Mantenimiento\RegistrarMantenimientoCorrectivo;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use App\Enums\EstadoTicket;
use App\Models\Actividad;
use App\Models\CierreFinanciero;
use App\Models\EntregableProyecto;
use App\Models\Gasto;
use App\Models\HitoProyecto;
use App\Models\Moneda;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\Tarea;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Dashboard\IndicadoresEconomicos;
use App\Queries\Presupuestos\ConciliacionEconomica;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\DirectorioTemporal;
use App\Support\Reportes\ResolverFiltrosReporte;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Presupuestos\ContextoConciliacion;
use Tests\TestCase;

/**
 * M11.3: integridad de los reportes con datos representativos (flujos reales de M5–M10 en SQLite temporal). Las cifras se
 * comparan con las consultas originales (ConciliacionEconomica M10.5, IndicadoresEconomicos M11.1, scopes visiblePara) y la
 * vista previa, el PDF y el XLSX se comparan entre sí leyendo los archivos generados.
 */
class IntegridadReportesTest extends TestCase
{
    use ContextoConciliacion, LecturaDocumentos, RefreshDatabase;

    /** Importes distintivos del escenario (formato de pantalla/PDF y valor exacto). */
    private const IMPORTES = ['12,345.67', '12345.67', '4,000.10', '1,000.25', '5,000.35', '7,654.33', '20,000.00', '15,000.00', '9,000.00', '2,500.05', '1,500.05'];

    private Operacion $ordenA;

    private Operacion $ordenProyecto;

    private Operacion $ordenB;

    private Operacion $ordenCorrectiva;

    private Proceso $procesoB;

    private Proyecto $proyecto;

    private Actividad $conTareas;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('privado');
        Storage::fake('public');
        $this->prepararPresupuestos();
        $this->escenario();
    }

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
                'archivo' => UploadedFile::fake()->createWithContent($tipo.'-privado.pdf', '%PDF-1.4 '.$tipo.' '.Str::uuid()),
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
        $this->ordenA = $this->operacion;
        $this->conTareas = $this->tarea;
        Tarea::factory()->count(3)->create(['actividad_id' => $this->conTareas->id]);
        $this->actividad(EstadoActividad::Completada, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);
        $this->actividad(EstadoActividad::Cancelada, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);

        $this->ticket = (new Ticket)->forceFill(['codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Falla del tablero', 'descripcion' => 'Descripción reservada: el tablero principal se detuvo sin aviso.',
            'proceso_id' => $this->procesoOrden->id, 'creado_por_id' => $this->pedro->id, 'estado' => EstadoTicket::Registrado, 'version' => 1]);
        $this->ticket->save();
        // Versión reducida: el ciclo anterior del ticket se retiró; la orden correctiva anterior se registra directamente.
        $this->ticket->forceFill(['prioridad' => 'alta', 'responsable_id' => $this->pedro->id, 'estado' => EstadoTicket::EnEvaluacion, 'version' => 3])->save();
        app(RegistrarMantenimientoCorrectivo::class)->ejecutar($this->laura, ['titulo' => $this->ticket->titulo,
            'falla_reportada' => $this->ticket->descripcion, 'fecha_reporte' => $this->ticket->created_at->timezone(Operacion::ZONA)->format('Y-m-d\TH:i'),
            'proceso_id' => $this->ticket->proceso_id, 'subarea_id' => $this->ticket->subarea_id, 'activo_id' => $this->ticket->activo_id, 'supervisor_id' => $this->laura->id,
            'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta', 'fecha_inicio' => Operacion::hoy(), 'fecha_limite' => Operacion::hoy()], null, $this->ticket->fresh());
        $this->ordenCorrectiva = OrdenCorrectiva::query()->sole()->operacion;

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

        $this->procesoB = $this->proceso(['codigo' => 'LOGP', 'nombre' => 'Distribución', 'area_id' => $this->otraArea->id]);
        $this->procesoB->usuarios()->attach($this->otroSupervisor, ['activo' => true]);
        $this->ordenB = Operacion::factory()->en($this->otraArea, $this->otroSupervisor)->create(['proceso_id' => $this->procesoB->id, 'codigo' => 'OP-AREA-B-001']);
    }

    /** Período que contiene la fecha de registro de todas las órdenes del escenario. */
    private function hoy(array $q = []): array
    {
        return $q + ['fecha' => 'creacion', 'desde' => Operacion::hoy(), 'hasta' => Operacion::hoy()];
    }

    /** Ejecuta la definición del reporte (la misma que usan la vista previa y las exportaciones). */
    private function datos(string $clave, User $actor, array $q): array
    {
        $reporte = app(CatalogoReportes::class)->obtener($clave);
        $filtros = app(ResolverFiltrosReporte::class)->resolver($reporte, $actor, $q);

        return ['filas' => $reporte->filas($actor, $filtros, 0, 10000), 'totales' => collect($reporte->totales($actor, $filtros))->keyBy('etiqueta')->all(),
            'unidades' => $reporte->contar($actor, $filtros)];
    }

    private function descargar(User $actor, string $clave, string $formato, array $q): string
    {
        $respuesta = $this->actingAs($actor)->get(route('reportes.exportar', ['reporte' => $clave, 'formato' => $formato] + $q))->assertOk();

        return $respuesta->getContent();
    }

    public function test_economico_coincide_con_m105_y_m111_sin_doble_conteo_en_los_tres_formatos(): void
    {
        $d = $this->datos('economico', $this->laura, $this->hoy());
        $this->assertSame(1, $d['unidades'], 'Solo la orden con economía; ninguna fila de cero.');
        $fila = collect($d['filas'])->firstWhere('orden', $this->ordenProyecto->codigo);
        $this->assertSame(['XTS', '20000.00', '12345.67', '5000.35', '4000.10', '1000.25', '7654.33', '-14999.65', '-75.00'],
            [$fila['moneda'], $fila['autorizado'], $fila['comprometido'], $fila['gastado'], $fila['pagado'], $fila['pendiente'], $fila['disponible'], $fila['desviacion'], $fila['desviacion_pct']]);

        $c = app(ConciliacionEconomica::class)->evaluar($this->ordenProyecto->fresh());
        foreach (['autorizado' => 'autorizado', 'comprometido' => 'comprometido', 'gastado' => 'gastado', 'pagado' => 'pagado', 'pendiente' => 'pendiente_pago',
            'disponible' => 'disponible', 'desviacion' => 'desviacion', 'desviacion_pct' => 'desviacion_pct', 'estimado' => 'estimado'] as $columna => $m105) {
            $this->assertSame($c['importes'][$m105], $fila[$columna], "Coincide con M10.5: {$columna}");
        }
        $m111 = app(IndicadoresEconomicos::class)->consultar(Operacion::query()->finanzasVisiblesPara($this->laura))['XTS'];
        $this->assertSame($m111['gastado'], $d['totales']['Gastado confirmado · XTS']['valor']);
        $this->assertSame($m111['pagado'], $d['totales']['Pagado neto · XTS']['valor']);
        $this->assertSame($m111['desviacion'], $d['totales']['Desviación agregada (gastado - autorizado) · XTS']['valor']);

        // Vista previa, PDF y XLSX: mismos importes; ni los dos pagos ni los dos comprobantes multiplican el gasto.
        $this->actingAs($this->laura)->get(route('reportes.index', ['reporte' => 'economico'] + $this->hoy()))->assertOk()
            ->assertSee('5,000.35')->assertSee('-14,999.65')->assertSee('1,000.25')->assertDontSee('10,000.70')->assertDontSee('15,000.70');
        $texto = $this->textoPdf($this->descargar($this->laura, 'economico', 'pdf', $this->hoy()));
        foreach (['5,000.35', '4,000.10', '1,000.25', '7,654.33', '-14,999.65', 'pendiente de autorización'] as $esperado) {
            $this->assertStringContainsString($esperado, $texto);
        }
        $this->assertStringNotContainsString('10,000.70', $texto);
        $hojas = $this->leerXlsx($this->descargar($this->laura, 'economico', 'xlsx', $this->hoy()));
        $encabezados = $this->encabezadosXlsx($hojas);
        $datos = array_map(fn ($f) => array_combine(array_slice($encabezados, 0, count($f)), $f), $this->datosXlsx($hojas));
        $this->assertCount(1, $datos);
        $this->assertSame(['XTS', '5000.35', '4000.10', '1000.25', '-14999.65'], [$datos[0]['Moneda'], number_format($datos[0]['Gastado confirmado'], 2, '.', ''),
            number_format($datos[0]['Pagado neto'], 2, '.', ''), number_format($datos[0]['Pendiente de pago'], 2, '.', ''),
            number_format($datos[0]['Desviación (gastado - autorizado)'], 2, '.', '')]);
        $totales = collect($hojas['Totales']['filas'])->filter(fn ($f) => is_string($f[0] ?? null))->mapWithKeys(fn ($f) => [$f[0] => $f[1] ?? null]);
        $this->assertSame('5000.35', number_format($totales['Gastado confirmado · XTS'], 2, '.', ''));
        $this->assertSame('No disponible: sin facultad institucional (D-04/D-05)', $totales['Cierres financieros confirmados']);
        foreach ($hojas as $hoja) {
            $this->assertTrue($hoja['visible']);
        }
    }

    public function test_economico_aclara_en_los_tres_formatos_que_los_importes_son_acumulados(): void
    {
        $periodo = 'selecciona órdenes; importes acumulados a la fecha de generación, sin limitar movimientos al período';
        $nota = 'no limita compromisos, gastos ni pagos a ese período';
        $html = $this->actingAs($this->laura)->get(route('reportes.index', ['reporte' => 'economico'] + $this->hoy()))->assertOk()->getContent();
        $pdf = $this->textoPdf($this->descargar($this->laura, 'economico', 'pdf', $this->hoy()));
        $hojas = $this->leerXlsx($this->descargar($this->laura, 'economico', 'xlsx', $this->hoy()));
        $xlsx = implode("\n", array_map(fn ($f) => implode(' ', array_map(fn ($v) => self::valorTexto($v), $f)), [...$hojas['Datos']['filas'], ...$hojas['Totales']['filas']]));
        foreach (['vista previa' => $html, 'PDF' => preg_replace('/\s+/u', ' ', $pdf), 'XLSX' => $xlsx] as $formato => $contenido) {
            $this->assertStringContainsString($periodo, $contenido, "{$formato}: el período selecciona órdenes");
            $this->assertStringContainsString($nota, $contenido, "{$formato}: nota de importes acumulados");
        }
        $this->assertStringContainsString('Importes acumulados por orden y moneda', $html);
        // Los demás reportes no llevan la aclaración económica.
        $this->assertStringNotContainsString('importes acumulados', $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'operaciones'] + $this->hoy()))->getContent());
    }

    public function test_monedas_separadas_sin_conversion_ni_suma(): void
    {
        $this->catalogo('moneda', 'XXX', 'Otra moneda de prueba');
        $otra = Moneda::query()->where('codigo', 'XXX')->sole();
        // Registro heredado en otra moneda (las Actions lo impiden), como en ConciliacionM105Test.
        $base = Gasto::query()->where('estado', 'confirmado')->firstOrFail();
        DB::table('gastos')->insert(collect($base->getAttributes())->except(['id', 'codigo', 'token_envio', 'token_ultima_edicion', 'huella_ultima_edicion',
            'editado_por_id', 'confirmado_por_id', 'confirmado_at', 'corrige_gasto_id'])->merge([
                'moneda_id' => $otra->id, 'importe' => '250.00', 'estado' => 'borrador', 'version' => 1, 'token_envio' => (string) Str::uuid(),
                'created_at' => now(), 'updated_at' => now()])->all());
        DB::table('gastos')->where('moneda_id', $otra->id)->update(['estado' => 'confirmado']);

        $d = $this->datos('economico', $this->laura, $this->hoy());
        $this->assertSame(1, $d['unidades']);
        $porMoneda = collect($d['filas'])->keyBy('moneda');
        $this->assertSame(['XTS', 'XXX'], $porMoneda->keys()->sort()->values()->all());
        $this->assertSame('5000.35', $porMoneda['XTS']['gastado']);
        $this->assertNull($porMoneda['XTS']['desviacion'], 'Con importes en otra moneda la desviación no es comparable (regla M10.5).');
        $this->assertSame(['250.00', null, null], [$porMoneda['XXX']['gastado'], $porMoneda['XXX']['autorizado'], $porMoneda['XXX']['desviacion']]);
        $this->assertSame(app(ConciliacionEconomica::class)->evaluar($this->ordenProyecto->fresh())['otras_monedas']['XXX']['gastado'], $porMoneda['XXX']['gastado']);
        $this->assertSame(['5000.35', '250.00'], [$d['totales']['Gastado confirmado · XTS']['valor'], $d['totales']['Gastado confirmado · XXX']['valor']]);
        $this->assertNotContains('5250.35', array_column($d['totales'], 'valor'), 'Nunca se suman monedas distintas.');
        $texto = $this->textoPdf($this->descargar($this->laura, 'economico', 'pdf', $this->hoy()));
        $this->assertStringNotContainsString('5,250.35', $texto);
        $this->assertStringContainsString('250.00', $texto);
    }

    public function test_solicitud_de_cierre_no_aparece_como_cierre_ni_la_revision_como_finalizada(): void
    {
        $this->operacion = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)
            ->create(['proceso_id' => $this->procesoOrden->id, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $this->tarea = $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);
        $this->ordenConciliable();
        $this->solicitarHttp()->assertSessionHasNoErrors();
        $codigo = $this->operacion->codigo;

        $ops = collect($this->datos('operaciones', $this->admin, $this->hoy())['filas'])->keyBy('codigo');
        $this->assertSame('En revisión', $ops[$codigo]['estado']);
        $this->assertNull($ops[$codigo]['finalizada']);
        $eco = $this->datos('economico', $this->laura, $this->hoy());
        $fila = collect($eco['filas'])->firstWhere('orden', $codigo);
        $this->assertStringContainsString('pendiente de autorización (no confirmado)', $fila['cierre']);
        $this->assertSame(1, $eco['totales']['Solicitudes de cierre pendientes de autorización (no son cierres confirmados)']['valor']);
        $html = $this->actingAs($this->laura)->get(route('reportes.index', ['reporte' => 'economico'] + $this->hoy()))->assertOk()->getContent();
        $this->assertStringNotContainsString('financieramente cerrada', $html);
        $this->assertStringContainsString('El cierre financiero definitivo sigue pendiente de autorización institucional', $html);
        $this->retirarHttp(CierreFinanciero::query()->sole())->assertSessionHasNoErrors();
        $this->assertSame(0, $this->datos('economico', $this->laura, $this->hoy())['totales']['Solicitudes de cierre pendientes de autorización (no son cierres confirmados)']['valor']);
    }

    public function test_operaciones_actividades_y_tickets_sin_duplicados_y_con_estado_real(): void
    {
        $cancelada = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Cancelada)->create([
            'proceso_id' => $this->procesoOrden->id, 'fecha_inicio' => now(Operacion::ZONA)->subDays(9)->toDateString(), 'fecha_limite' => now(Operacion::ZONA)->subDays(2)->toDateString()]);
        $ops = $this->datos('operaciones', $this->admin, $this->hoy());
        $this->assertSame(Operacion::query()->count(), $ops['unidades']);
        $this->assertSame(Operacion::query()->count(), count($ops['filas']));
        $codigos = array_column($ops['filas'], 'codigo');
        $this->assertSame(count($codigos), count(array_unique($codigos)), 'Una orden con varias actividades aparece una vez.');
        $porCodigo = collect($ops['filas'])->keyBy('codigo');
        $this->assertSame(['Cancelada', 'No aplica'], [$porCodigo[$cancelada->codigo]['estado'], $porCodigo[$cancelada->codigo]['atraso']]);
        $this->assertSame('Mantenimiento correctivo', $porCodigo[$this->ordenCorrectiva->codigo]['tipo']);
        $this->assertSame('Proyecto', $porCodigo[$this->ordenProyecto->codigo]['tipo']);
        $this->assertSame(Operacion::query()->atrasadas()->count(), $ops['totales']['Atrasadas (no terminales con fecha límite vencida)']['valor']);
        $this->assertSame(1, $ops['totales']['Estado: Cancelada']['valor']);

        $q = ['fecha' => 'limite', 'desde' => '2026-01-01', 'hasta' => '2026-12-31'];
        $act = $this->datos('actividades', $this->admin, $q);
        $esperadas = Actividad::query()->whereBetween('fecha_limite', ['2026-01-01', '2026-12-31'])->count();
        $this->assertSame($esperadas, $act['unidades']);
        $this->assertSame($esperadas, count($act['filas']), 'Una fila por actividad: sus tareas no multiplican filas.');
        $porActividad = collect($act['filas'])->keyBy('codigo');
        $this->assertSame(Tarea::query()->where('actividad_id', $this->conTareas->id)->where('estado', 'pendiente')->count(), $porActividad[$this->conTareas->codigo]['pendientes']);
        $canceladaAct = Actividad::query()->where('estado', EstadoActividad::Cancelada->value)->firstOrFail();
        $this->assertSame(['Cancelada', null, null], [$porActividad[$canceladaAct->codigo]['estado'], $porActividad[$canceladaAct->codigo]['avance'], $porActividad[$canceladaAct->codigo]['completada']]);

        $tickets = $this->datos('tickets', $this->admin, $this->hoy());
        $this->assertSame(1, $tickets['unidades']);
        $this->assertSame([$this->ordenCorrectiva->codigo, 'Alta'], [$tickets['filas'][0]['orden'], $tickets['filas'][0]['prioridad']]);
        $this->assertSame(1, $tickets['totales']['Derivados a orden correctiva']['valor']);
        // Descripción reservada y SLA: nunca en vista previa, PDF ni XLSX.
        $html = $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'tickets'] + $this->hoy()))->assertOk()->getContent();
        $pdf = $this->textoPdf($this->descargar($this->admin, 'tickets', 'pdf', $this->hoy()));
        $xlsx = implode(' ', $this->zipXlsx($this->descargar($this->admin, 'tickets', 'xlsx', $this->hoy())));
        foreach ([$html, $pdf, $xlsx] as $contenido) {
            $this->assertStringNotContainsString('Descripción reservada', $contenido);
            $this->assertStringContainsString($this->ticket->codigo, $contenido);
        }
        $this->assertStringNotContainsString('Incumplimiento', $pdf);
        $this->assertStringContainsString('SLA aprobado (D-03)', $pdf);
    }

    public function test_proyecto_con_contratos_y_entregables_y_reserva_de_varios_dias(): void
    {
        $orden = $this->proyecto->operacion;
        $inicio = $orden->fecha_inicio->toDateString();
        $this->actingAs($this->laura)->post(route('proyectos.hitos.store', $this->proyecto), ['nombre' => 'Ingeniería', 'resultado_esperado' => 'Planos aprobables.',
            'descripcion' => '', 'fecha_inicio' => $inicio, 'fecha_fin' => $orden->fecha_limite->toDateString(), 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $hito = HitoProyecto::query()->latest('id')->firstOrFail();
        foreach (['Planos eléctricos', 'Memoria de cálculo'] as $nombre) {
            $this->actingAs($this->laura)->post(route('proyectos.entregables.store', [$this->proyecto, $hito]), ['nombre' => $nombre,
                'descripcion' => 'Documento completo.', 'criterio_aceptacion' => 'Sin observaciones abiertas.', 'fecha_comprometida' => $orden->fecha_limite->toDateString(),
                'tipo_ejecucion' => 'externa', 'actividad_id' => '', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        }
        $this->assertSame(2, EntregableProyecto::query()->count());
        $q = ['fecha' => 'limite', 'desde' => $orden->fecha_limite->toDateString(), 'hasta' => $orden->fecha_limite->toDateString()];
        $p = $this->datos('proyectos', $this->admin, $q);
        $this->assertSame(1, $p['unidades'], 'Dos contratos y dos entregables no duplican el proyecto.');
        $this->assertSame([2, 0, 2, '0.00'], [$p['filas'][0]['entregables'], $p['filas'][0]['conformes'], $p['filas'][0]['contratos'], $p['filas'][0]['cumplimiento']]);
        $xlsx = implode(' ', $this->zipXlsx($this->descargar($this->admin, 'proyectos', 'xlsx', $q)));
        $this->assertStringNotContainsString('15000', $xlsx, 'El reporte de proyectos no incluye valores de contratos.');
        $this->assertStringNotContainsString('9000', $xlsx);

        // Reserva de tres días: una sola fila aunque el período del reporte cubra los tres días; código con ceros iniciales.
        $recurso = Recurso::factory()->en($this->area)->porCantidad(4)->create();
        $recurso->forceFill(['codigo' => '000123'])->save();
        $zona = Operacion::ZONA;
        Reserva::factory()->para($recurso, $this->ordenA)->periodo(CarbonImmutable::parse('2027-02-01 08:00', $zona)->utc()->toDateTimeString(),
            CarbonImmutable::parse('2027-02-04 08:00', $zona)->utc()->toDateTimeString())->create(['actividad_id' => $this->conTareas->id, 'cantidad' => 2]);
        Reserva::factory()->para($recurso, $this->ordenA)->estado(EstadoReserva::Cancelada)
            ->periodo(CarbonImmutable::parse('2027-02-02 08:00', $zona)->utc()->toDateTimeString(), CarbonImmutable::parse('2027-02-02 10:00', $zona)->utc()->toDateTimeString())->create();
        $q = ['desde' => '2027-02-01', 'hasta' => '2027-02-28'];
        $r = $this->datos('reservas', $this->admin, $q);
        $this->assertSame(2, $r['unidades']);
        $larga = collect($r['filas'])->firstWhere('cantidad', 2);
        $this->assertSame(['000123', '2027-02-01 08:00', '2027-02-04 08:00', 'Reservada'], [$larga['recurso_codigo'], $larga['inicio'], $larga['fin'], $larga['estado']]);
        $this->assertSame(1, $r['totales']['Recursos distintos']['valor']);
        $this->assertSame(1, $this->datos('reservas', $this->admin, ['desde' => '2027-02-03', 'hasta' => '2027-02-03'])['unidades'], 'Solapa el día intermedio.');
        $this->assertSame(1, $this->datos('reservas', $this->admin, ['desde' => '2027-02-04', 'hasta' => '2027-02-04'])['unidades'], 'Termina a las 08:00 del día 4.');
        $this->assertSame(0, $this->datos('reservas', $this->admin, ['desde' => '2027-02-05', 'hasta' => '2027-02-05'])['unidades'], 'Fin no incluido: no ocupa el día 5.');
        $hojas = $this->leerXlsx($this->descargar($this->admin, 'reservas', 'xlsx', $q));
        $filas = $this->datosXlsx($hojas);
        $this->assertCount(2, $filas);
        $codigos = array_column($filas, 1);
        $this->assertContains('000123', $codigos, 'El código se conserva como texto con sus ceros iniciales.');
        $this->assertInstanceOf(\DateTimeInterface::class, $filas[0][7], 'El inicio es una fecha de Excel, no texto.');
        $this->assertSame('2027-02-01 08:00', $filas[0][7]->format('Y-m-d H:i'), 'Sin desplazamiento de zona horaria.');
    }

    public function test_alcance_por_rol_y_filtros_manipulados(): void
    {
        // Supervisor B: solo su orden; ningún código ni importe del área A en vista previa ni archivos.
        $b = $this->datos('operaciones', $this->otroSupervisor, $this->hoy());
        $this->assertSame([$this->ordenB->codigo], array_column($b['filas'], 'codigo'));
        $this->assertSame(0, $this->datos('economico', $this->otroSupervisor, $this->hoy())['unidades']);
        $contenidos = [
            $this->actingAs($this->otroSupervisor)->get(route('reportes.index', ['reporte' => 'operaciones'] + $this->hoy()))->assertOk()->getContent(),
            $this->textoPdf($this->descargar($this->otroSupervisor, 'operaciones', 'pdf', $this->hoy())),
            implode(' ', $this->zipXlsx($this->descargar($this->otroSupervisor, 'economico', 'xlsx', $this->hoy()))),
        ];
        foreach ($contenidos as $contenido) {
            foreach ([...self::IMPORTES, $this->ordenA->codigo, $this->ordenProyecto->codigo, $this->ordenCorrectiva->codigo] as $ajeno) {
                $this->assertStringNotContainsString($ajeno, $contenido, "Supervisor B recibió {$ajeno}");
            }
        }
        foreach (['area' => $this->area->id, 'proceso' => $this->procesoOrden->id, 'proyecto' => $this->proyecto->id] as $filtro => $id) {
            $reporte = $filtro === 'proyecto' ? 'economico' : 'operaciones';
            $this->actingAs($this->otroSupervisor)->get(route('reportes.index', ['reporte' => $reporte, $filtro => $id]))->assertSessionHasErrors('filtros');
            $this->actingAs($this->otroSupervisor)->get(route('reportes.exportar', ['reporte' => $reporte, 'formato' => 'xlsx', $filtro => $id]))->assertSessionHasErrors('filtros');
        }

        // Supervisora del área A sin procesos asignados: nada (las órdenes de A tienen proceso).
        $sinProceso = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach($sinProceso->id);
        foreach (['operaciones', 'actividades', 'tickets', 'proyectos', 'economico'] as $clave) {
            $q = $clave === 'actividades' ? ['desde' => '2026-01-01', 'hasta' => '2026-12-31'] : ($clave === 'proyectos' ? [] : $this->hoy());
            $this->assertSame(0, $this->datos($clave, $sinProceso, $q)['unidades'], $clave);
        }

        // Operador: sin reporte económico (catálogo, vista previa y ambas descargas) y sin importes en sus reportes.
        $this->actingAs($this->pedro)->get(route('reportes.index'))->assertOk()->assertDontSee('Situación económica')->assertSee('Órdenes de trabajo');
        $this->actingAs($this->pedro)->get(route('reportes.index', ['reporte' => 'economico']))->assertForbidden();
        $this->actingAs($this->pedro)->get(route('reportes.exportar', ['reporte' => 'economico', 'formato' => 'pdf']))->assertForbidden();
        $this->actingAs($this->pedro)->get(route('reportes.exportar', ['reporte' => 'economico', 'formato' => 'xlsx']))->assertForbidden();
        $propias = $this->datos('operaciones', $this->pedro, $this->hoy());
        $this->assertSame(Operacion::query()->visiblePara($this->pedro)->count(), $propias['unidades']);
        $xlsx = $this->zipXlsx($this->descargar($this->pedro, 'operaciones', 'xlsx', $this->hoy()));
        $pdf = $this->textoPdf($this->descargar($this->pedro, 'operaciones', 'pdf', $this->hoy()));
        foreach ([implode(' ', $xlsx), $pdf] as $contenido) {
            foreach ([...self::IMPORTES, 'XTS', 'Presupuesto', 'Gastado', 'Pagado', 'Comprometido', $this->ordenB->codigo] as $prohibido) {
                $this->assertStringNotContainsString($prohibido, $contenido, "El operador recibió «{$prohibido}»");
            }
        }
        $this->assertStringNotContainsString('state="hidden"', $xlsx['xl/workbook.xml'], 'Sin hojas ocultas.');
        $this->assertSame(2, substr_count($xlsx['xl/workbook.xml'], '<sheet '), 'Solo las hojas Datos y Totales.');
        $this->assertStringNotContainsString('hidden="1"', implode(' ', $xlsx), 'Sin columnas ni filas ocultas.');

        // Auditor: solo el proceso asignado (asignación del contexto común), incluida su economía, sin formularios de modificación.
        $this->assertSame(1, $this->datos('economico', $this->auditor, $this->hoy())['unidades']);
        $html = $this->actingAs($this->auditor)->get(route('reportes.index', ['reporte' => 'economico'] + $this->hoy()))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'method="POST"'), 'Solo el formulario de cerrar sesión del menú de la cuenta.');
        // B-01: el alcance informado coincide con el aplicado (procesos asignados, no todas las áreas).
        $this->assertStringContainsString('Auditor: consulta de los procesos asignados explícitamente', $html);
        $this->assertStringNotContainsString('todas las áreas y procesos', $html);
    }

    public function test_revocacion_entre_vista_previa_y_descarga(): void
    {
        $this->actingAs($this->laura)->get(route('reportes.index', ['reporte' => 'economico'] + $this->hoy()))->assertOk()->assertSee('5,000.35');
        DB::table('proceso_usuario')->where('proceso_id', $this->procesoOrden->id)->where('user_id', $this->laura->id)->update(['activo' => false]);
        $texto = $this->textoPdf($this->descargar($this->laura, 'economico', 'pdf', $this->hoy()));
        $this->assertStringNotContainsString('5,000.35', $texto);
        $this->assertStringContainsString('No hay registros para los filtros seleccionados', $texto);
        $this->actingAs($this->laura)->get(route('reportes.exportar', ['reporte' => 'economico', 'formato' => 'xlsx', 'proceso' => $this->procesoOrden->id] + $this->hoy()))
            ->assertSessionHasErrors('filtros');
        // Cuenta desactivada: sin acceso a ninguna ruta de reportes.
        $this->laura->forceFill(['activo' => false])->save();
        $this->actingAs($this->laura)->get(route('reportes.exportar', ['reporte' => 'operaciones', 'formato' => 'pdf']))->assertRedirect();
    }

    /**
     * E2.2B.3: el lector anterior truncaba flujos comprimidos cuyo último byte era CR. Se comprueban 360 documentos
     * reales con reloj fijo; el flujo CR se verifica aparte con un caso construido de forma determinista.
     */
    public function test_revocacion_extrae_el_texto_del_pdf_en_cualquier_minuto(): void
    {
        DB::table('proceso_usuario')->where('proceso_id', $this->procesoOrden->id)->where('user_id', $this->laura->id)->update(['activo' => false]);
        $inicio = CarbonImmutable::parse('2026-11-27 12:33:20', Operacion::ZONA);
        for ($minuto = 0; $minuto < 360; $minuto++) {
            $momento = $inicio->addMinutes($minuto);
            $this->travelTo($momento);
            $pdf = $this->descargar($this->laura, 'economico', 'pdf', ['fecha' => 'creacion', 'desde' => $momento->toDateString(), 'hasta' => $momento->toDateString()]);
            $hora = $momento->format('H:i');
            $texto = $this->textoPdf($pdf);
            $this->assertStringContainsString('No hay registros para los filtros seleccionados', $texto, "Minuto {$hora}");
            $this->assertStringContainsString($momento->format('d/m/Y H:i'), $texto, "Minuto {$hora}: la hora impresa es la del reloj fijo.");
            $this->assertStringNotContainsString('5,000.35', $texto, "Minuto {$hora}");
        }
        // La terminación en CR se prueba de forma determinista por separado: el contenido del reporte
        // puede cambiar y no garantiza ese byte en los 360 flujos comprimidos.
    }

    public function test_lector_pdf_no_confunde_un_cr_final_del_flujo_con_el_separador(): void
    {
        $contenido = null;
        for ($byte = 0; $byte < 256; $byte++) {
            $candidato = gzcompress('BT (FIN) Tj ET'.chr($byte));
            if (str_ends_with($candidato, "\r")) {
                $contenido = $candidato;
                break;
            }
        }
        $this->assertNotNull($contenido, 'Debe existir un flujo zlib válido cuyo último byte sea CR.');
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Length ".strlen($contenido)." /Filter /FlateDecode >>\nstream\n"
            .$contenido."\nendstream\nendobj\n%%EOF";

        $this->assertSame('FIN', $this->textoPdf($pdf));
    }

    public function test_vista_previa_pdf_y_xlsx_contienen_los_mismos_registros_y_totales(): void
    {
        foreach (['operaciones' => 'codigo', 'economico' => 'orden'] as $clave => $columna) {
            $actor = $clave === 'economico' ? $this->laura : $this->admin;
            $d = $this->datos($clave, $actor, $this->hoy());
            $codigos = array_column($d['filas'], $columna);
            $html = $this->actingAs($actor)->get(route('reportes.index', ['reporte' => $clave] + $this->hoy()))->assertOk()->getContent();
            preg_match('/data-total-registros="(\d+)"/', $html, $m);
            $this->assertSame((string) $d['unidades'], $m[1]);
            $pdf = $this->textoPdf($this->descargar($actor, $clave, 'pdf', $this->hoy()));
            $hojas = $this->leerXlsx($this->descargar($actor, $clave, 'xlsx', $this->hoy()));
            $this->assertSame($codigos, array_column($this->datosXlsx($hojas), 0), "{$clave}: mismas filas y orden en XLSX");
            foreach ($codigos as $codigo) {
                $this->assertStringContainsString($codigo, $html);
                $this->assertStringContainsString($codigo, $pdf);
            }
            $this->assertStringContainsString('Registros: '.count($codigos), $pdf);
            $totalesXlsx = collect($hojas['Totales']['filas'])->filter(fn ($f) => isset($d['totales'][$f[0] ?? '']))->mapWithKeys(fn ($f) => [$f[0] => $f[1] ?? null]);
            $this->assertSame(count($d['totales']), $totalesXlsx->count(), "{$clave}: mismos totales");
            foreach ($d['totales'] as $etiqueta => $total) {
                $esperado = $total['tipo'] === 'moneda' && $total['valor'] !== null ? (float) $total['valor'] : $total['valor'];
                $this->assertEquals($esperado, $totalesXlsx[$etiqueta], "{$clave}: {$etiqueta}");
            }
        }
    }

    public function test_generar_reportes_no_escribe_datos_de_negocio_y_audita_solo_metadatos(): void
    {
        $tablas = collect(DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'"))->pluck('name')
            ->reject(fn ($t) => in_array($t, ['eventos_auditoria', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'], true));
        $conteos = fn () => $tablas->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
        $antes = $conteos();
        $eventos = DB::table('eventos_auditoria')->count();
        $temporales = is_dir(DirectorioTemporal::base()) ? scandir(DirectorioTemporal::base()) : null;

        $this->actingAs($this->laura)->get(route('reportes.index', ['reporte' => 'economico'] + $this->hoy()))->assertOk();
        $this->assertSame($eventos, DB::table('eventos_auditoria')->count(), 'La vista previa no se audita.');
        $this->descargar($this->laura, 'economico', 'pdf', $this->hoy());
        $this->descargar($this->admin, 'operaciones', 'xlsx', $this->hoy());

        $this->assertSame($antes, $conteos(), 'Ninguna tabla de negocio cambia al generar reportes.');
        $registros = DB::table('eventos_auditoria')->where('accion', 'reporte.exportado')->orderBy('id')->get();
        $this->assertCount(2, $registros);
        $valores = json_decode($registros[0]->valores, true);
        $this->assertSame(['reporte' => 'economico', 'formato' => 'pdf', 'filas' => 1, 'resultado' => 'generada', 'alcance' => 'supervisor'], $valores);
        $this->assertSame([$this->laura->id, null, null, '[]'], [(int) $registros[0]->actor_id, $registros[0]->entidad_tipo, $registros[0]->entidad_id, $registros[0]->campos]);
        $this->assertStringNotContainsString('5000.35', (string) $registros[0]->valores);
        if ($temporales !== null) {
            $this->assertSame($temporales, scandir(DirectorioTemporal::base()), 'Sin archivos temporales residuales.');
        } else {
            $this->assertSame(['.', '..'], scandir(DirectorioTemporal::base()));
        }
    }

    public function test_rendimiento_sin_n_mas_1_en_vista_previa_y_exportacion(): void
    {
        $contar = function (callable $peticion): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $peticion();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $vista = fn () => $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'actividades', 'desde' => '2026-01-01', 'hasta' => '2026-12-31']))->assertOk();
        $exportar = fn () => $this->descargar($this->admin, 'actividades', 'xlsx', ['desde' => '2026-01-01', 'hasta' => '2026-12-31']);
        $antes = [$contar($vista), $contar($exportar)];
        for ($i = 0; $i < 10; $i++) {
            $orden = Operacion::factory()->en($this->area, $this->laura)->create(['proceso_id' => $this->procesoOrden->id]);
            foreach (Actividad::factory()->count(2)->en($orden, $this->pedro)->create(['fecha_inicio' => '2026-11-01', 'fecha_limite' => '2026-11-20']) as $actividad) {
                Tarea::factory()->count(2)->create(['actividad_id' => $actividad->id]);
            }
        }
        $despues = [$contar($vista), $contar($exportar)];
        $this->assertLessThanOrEqual($antes[0] + 2, $despues[0], 'Vista previa: el número de consultas no crece por fila.');
        $this->assertLessThanOrEqual($antes[1] + 2, $despues[1], 'Exportación: el número de consultas no crece por fila.');
    }

    /**
     * Fase 1 (H): cada opción de descarga visible para cada rol produce un archivo íntegro (no solo HTTP 200): el PDF
     * tiene cabecera, páginas y cierre, y su texto incluye el título; el XLSX es un ZIP válido que se abre, sin
     * fórmulas, con la hoja «Datos» y las columnas del reporte. Los reportes no disponibles responden 403.
     */
    public function test_fase1_todas_las_descargas_producen_archivos_integros_por_rol(): void
    {
        $catalogo = app(CatalogoReportes::class);
        $claves = ['operaciones', 'actividades', 'mantenimiento', 'tickets', 'proyectos', 'reservas', 'economico'];
        $generados = 0;
        foreach (['admin', 'laura', 'sofia', 'pedro', 'auditor'] as $nombre) {
            $actor = $this->{$nombre};
            $disponibles = $catalogo->disponiblesPara($actor);
            foreach ($claves as $clave) {
                if (! isset($disponibles[$clave])) {
                    $this->actingAs($actor)->get(route('reportes.exportar', ['reporte' => $clave, 'formato' => 'pdf'] + $this->hoy()))->assertForbidden();

                    continue;
                }
                $reporte = $disponibles[$clave];
                // Primer criterio de fecha del reporte, como el que ofrece la interfaz por defecto.
                $q = ['fecha' => array_key_first($reporte->fechas()), 'desde' => '2026-01-01', 'hasta' => '2026-12-31'];
                $pdf = $this->descargar($actor, $clave, 'pdf', $q);
                $this->assertStringStartsWith('%PDF-', $pdf, "{$nombre}/{$clave}: el PDF tiene cabecera.");
                $this->assertStringContainsString('%%EOF', substr($pdf, -64), "{$nombre}/{$clave}: el PDF está completo.");
                $this->assertGreaterThanOrEqual(1, $this->paginasPdf($pdf), "{$nombre}/{$clave}: el PDF tiene páginas.");
                $this->assertStringContainsString($reporte->titulo(), $this->textoPdf($pdf), "{$nombre}/{$clave}: el PDF muestra el título.");

                $xlsx = $this->descargar($actor, $clave, 'xlsx', $q);
                $partes = $this->zipXlsx($xlsx);
                $this->assertArrayHasKey('xl/workbook.xml', $partes, "{$nombre}/{$clave}: el XLSX tiene libro.");
                foreach ($partes as $xml) {
                    $this->assertStringNotContainsString('<f>', $xml, "{$nombre}/{$clave}: el XLSX no contiene fórmulas.");
                }
                $hojas = $this->leerXlsx($xlsx);
                $this->assertArrayHasKey('Datos', $hojas, "{$nombre}/{$clave}: el XLSX se abre con su hoja de datos.");
                $this->assertCount(count($reporte->columnas($actor)), $this->encabezadosXlsx($hojas), "{$nombre}/{$clave}: columnas completas.");
                $generados += 2;
            }
        }
        $this->assertGreaterThanOrEqual(10, $generados, 'El barrido generó archivos reales para varios roles.');
    }
}
