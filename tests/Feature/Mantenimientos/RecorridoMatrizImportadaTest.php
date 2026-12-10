<?php

namespace Tests\Feature\Mantenimientos;

use App\Actions\Activos\ImportarMatrizActivos;
use App\Enums\DisparadorMantenimiento;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\TareaTrabajo;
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
 * Recorrido completo sobre la matriz real importada: cuatro planes de activos distintos con periodicidades distintas
 * (semanal cambiado a mensual, mensual, dos veces por semana y otra más larga), tareas asignadas a personal interno y
 * a empresas externas (por «Reasignar», por «Editar» y en tareas nuevas), ejecución con horas, montos de
 * contratación y otros gastos, revisión de calidad, cierre y siguiente ocurrencia. Después se comprueba que los costos,
 * los reportes (pantalla, XLSX y PDF), la matriz y Contabilidad muestran exactamente lo registrado.
 */
class RecorridoMatrizImportadaTest extends TestCase
{
    use ContextoInfraestructura, LecturaDocumentos, RefreshDatabase;

    private const PLANILLA = __DIR__.'/../../Fixtures/matriz-activos-criticos-ejemplo.xlsx';

    private User $admin;

    private User $supervisor;

    private User $ana;   // operadora, Q 50.00/h

    private User $beto;  // operador, Q 80.00/h

    private Proveedor $norte;

    private Proveedor $sur;

    private PresupuestoAnual $presupuesto;

    /** @var array<string, Mantenimiento> planes elegidos, por clave */
    private array $planes = [];

    /** Costos esperados (centavos) por plan y concepto, y horas por persona. */
    private array $esperado = [];

    private array $horas = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2026, 12, 9, 10, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create(['name' => 'Admin Recorrido']);
        $importar = app(ImportarMatrizActivos::class);
        $importar->importar($this->admin, $importar->leer(self::PLANILLA));

        $this->supervisor = $this->crearSupervisor(['name' => 'Sara Supervisora']);
        $infras = InfraestructuraCritica::query()->orderBy('id')->get();
        foreach ($infras as $infra) {
            $infra->supervisores()->attach($this->supervisor->id, ['asignado_por_id' => $this->admin->id]);
        }
        $this->ana = $this->crearOperador($infras->first(), ['name' => 'Ana Operadora'], ...$infras->slice(1)->all());
        $this->beto = $this->crearOperador($infras->first(), ['name' => 'Beto Operador'], ...$infras->slice(1)->all());
        $this->ana->forceFill(['tarifa_hora' => '50.00'])->save();
        $this->beto->forceFill(['tarifa_hora' => '80.00'])->save();
        $this->norte = $this->contratista('CTR-1', 'Servicios Norte S. A.');
        $this->sur = $this->contratista('CTR-2', 'Técnica del Sur S. de R. L.');

        // Presupuesto 2026: el Administrador lo crea y reparte Q 100,000 a cada infraestructura.
        $moneda = (new Moneda)->forceFill(['codigo' => 'GTQ', 'nombre' => 'Quetzal', 'activo' => true, 'creado_por_id' => $this->admin->id]);
        $moneda->save();
        $this->actingAs($this->admin)->post(route('presupuestos-anuales.store'), ['anio' => 2026, 'moneda_id' => $moneda->id, 'monto_total' => '1000000'])
            ->assertSessionHasNoErrors();
        $this->presupuesto = PresupuestoAnual::query()->sole();
        foreach ($infras as $infra) {
            $this->actingAs($this->admin)->post(route('finanzas.distribuir', $this->presupuesto), ['infraestructura_id' => $infra->id, 'monto' => '100000'])
                ->assertSessionHasNoErrors();
        }

        // Cuatro planes de activos distintos y periodicidades distintas (sin «pendiente» ni los que dependen de un medidor).
        $porTiempo = Mantenimiento::query()->with('activo')->where('disparador', DisparadorMantenimiento::Tiempo->value)
            ->where('periodicidad', '!=', 'pendiente')->orderBy('id')->get();
        $this->planes['semanal'] = $porTiempo->first(fn ($m) => $m->periodicidad->value === 'semanal');
        $this->planes['mensual'] = $porTiempo->first(fn ($m) => $m->periodicidad->value === 'mensual' && $m->activo_id !== $this->planes['semanal']->activo_id);
        $this->planes['dias'] = $porTiempo->first(fn ($m) => $m->periodicidad->value === 'dias_semana');
        $usados = collect($this->planes)->pluck('activo_id')->all();
        $this->planes['largo'] = $porTiempo->first(fn ($m) => in_array($m->periodicidad->value, ['bimestral', 'trimestral', 'cuatrimestral', 'semestral', 'anual'], true)
            && ! in_array($m->activo_id, $usados, true));
        foreach ($this->planes as $clave => $plan) {
            $this->assertNotNull($plan, "Falta un plan «{$clave}» en la matriz de referencia.");
            $this->esperado[$clave] = ['mano_obra' => 0, 'contratacion' => 0, 'otros' => 0];
        }
        $this->assertCount(4, array_unique(collect($this->planes)->pluck('activo_id')->all()), 'Cuatro activos distintos.');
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

    private function reasignarInterno(TareaTrabajo $t, User $operador): void
    {
        $this->como($this->supervisor)->patch(route('tareas-trabajo.responsable', $t), ['ejecutor' => 'propio', 'responsable_id' => $operador->id])->assertSessionHasNoErrors();
    }

    private function reasignarExterno(TareaTrabajo $t, Proveedor $empresa, ?string $monto = null): void
    {
        $this->como($this->supervisor)->patch(route('tareas-trabajo.responsable', $t), ['ejecutor' => 'contratista', 'contratista_id' => $empresa->id]
            + ($monto !== null ? ['costo_contratacion' => $monto] : []))->assertSessionHasNoErrors();
    }

    /** Avance completo: el operador con sus horas (mano de obra = horas × tarifa); la empresa, por el Supervisor, con su monto. */
    private function completar(string $plan, TareaTrabajo $t): void
    {
        $t->refresh();
        if ($t->ejecutor === 'contratista') {
            $monto = $t->costo_contratacion ?? '250.00';
            $this->como($this->supervisor)->patch(route('tareas-trabajo.avance', $t), ['estado' => 'completada', 'comentario' => 'Hecho por la empresa',
                'costo_contratacion' => $monto])->assertSessionHasNoErrors();
            $this->esperado[$plan]['contratacion'] += (int) round((float) $monto * 100);

            return;
        }
        $operador = User::query()->findOrFail($t->responsable_id);
        $horas = $operador->is($this->ana) ? '1.5' : '2.25';
        $this->como($operador)->patch(route('tareas-trabajo.avance', $t), ['estado' => 'completada', 'comentario' => 'Hecho', 'horas' => $horas])
            ->assertSessionHasNoErrors();
        $this->esperado[$plan]['mano_obra'] += (int) round((float) $horas * (float) $operador->tarifa_hora * 100);
        $this->horas[$operador->name] = ($this->horas[$operador->name] ?? 0) + (float) $horas;
    }

    private function cerrar(Mantenimiento $m): Mantenimiento
    {
        $this->como($this->supervisor)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_revision'])->assertSessionHasNoErrors();
        $this->como($this->supervisor)->post(route('mantenimientos.revision', $m), ['resultado' => 'conforme', 'lista' => ['tareas', 'evidencias', 'materiales', 'equipo'],
            'observaciones' => 'Conforme'])->assertSessionHasNoErrors();
        $this->assertSame('finalizado', $m->fresh()->estado->value);

        return Mantenimiento::query()->where('mantenimiento_origen_id', $m->id)->sole();
    }

    /** @return array<string, mixed> totales del reporte por etiqueta */
    private function totales(string $reporte, array $q = []): array
    {
        $r = $this->como($this->admin)->get(route('reportes.index', $q + ['reporte' => $reporte, 'desde' => '2026-12-01', 'hasta' => '2026-12-31']))->assertOk();

        return collect($r->viewData('totales'))->mapWithKeys(fn ($t) => [$t['etiqueta'] => $t['valor']])->all();
    }

    private static function q(int $centavos): string
    {
        return number_format($centavos / 100, 2, '.', '');
    }

    public function test_recorrido_completo_con_personal_interno_y_externo_gastos_y_reportes(): void
    {
        $tareas = fn (string $p) => $this->planes[$p]->tareas()->orderBy('id')->get()->values();

        // 1. Plan semanal: el Supervisor lo pasa a mensual antes de aprobarlo (la matriz deja de decir «Semanal»).
        $semanal = $this->planes['semanal'];
        $this->como($this->supervisor)->put(route('mantenimientos.update', $semanal), ['nombre' => $semanal->nombre, 'descripcion' => $semanal->descripcion,
            'periodicidad' => 'mensual', 'disparador' => 'tiempo', 'periodo_texto' => $semanal->periodo_texto,
            'fecha_programada' => $semanal->fecha_programada->format('Y-m-d')])->assertSessionHasNoErrors();
        $this->assertSame(['mensual', 'Mensual'], [$semanal->fresh()->periodicidad->value, $semanal->fresh()->periodoVisible()]);

        // 2. El Supervisor queda como encargado de los cuatro y los aprueba.
        foreach ($this->planes as $plan) {
            $this->como($this->supervisor)->patch(route('mantenimientos.responsable', $plan), ['responsable_id' => $this->supervisor->id])->assertSessionHasNoErrors();
            $this->como($this->supervisor)->patch(route('mantenimientos.estado', $plan), ['estado' => 'aprobado'])->assertSessionHasNoErrors();
        }

        // 3. Asignaciones: interno y externo mezclados, por «Reasignar», por «Editar» y con tareas nuevas.
        foreach ($tareas('semanal') as $i => $t) {
            $i % 2 === 0 ? $this->reasignarInterno($t, $this->ana) : $this->reasignarExterno($t, $this->norte, '100');
        }
        foreach ($tareas('mensual') as $i => $t) {
            $this->reasignarInterno($t, $i === 0 ? $this->ana : $this->beto);
        }
        $this->como($this->supervisor)->put(route('tareas-trabajo.operadores', $tareas('mensual')[0]), ['operadores' => [$this->beto->id]])->assertSessionHasNoErrors();
        foreach ($tareas('dias') as $t) {
            $this->reasignarExterno($t, $this->sur); // monto al recibir la factura
        }
        $largo = $tareas('largo');
        $primera = $largo[0];
        $this->como($this->supervisor)->put(route('tareas-trabajo.update', $primera), ['descripcion' => $primera->descripcion,
            'fecha_prevista' => $primera->fecha_prevista->format('Y-m-d'), 'ejecutor' => 'contratista', 'contratista_id' => $this->norte->id, 'costo_contratacion' => '1,500.75'])
            ->assertSessionHasNoErrors();
        foreach ($largo->slice(1) as $t) {
            $this->reasignarInterno($t, $this->beto);
        }
        // Un cambio de idea: la segunda tarea del plan mensual pasa a empresa externa y vuelve a personal interno.
        $vaiven = $tareas('mensual')[1];
        $this->reasignarExterno($vaiven, $this->sur, '999');
        $this->reasignarInterno($vaiven, $this->beto);
        $this->assertSame(['propio', null, null], [$vaiven->fresh()->ejecutor, $vaiven->fresh()->contratista_id, $vaiven->fresh()->costo_contratacion]);
        // Tareas nuevas en un plan importado: una interna y una externa.
        $this->como($this->supervisor)->post(route('mantenimientos.tareas.store', $this->planes['dias']), ['descripcion' => 'Limpieza adicional',
            'ejecutor' => 'propio', 'responsable_id' => $this->ana->id, 'fecha_prevista' => '2026-12-15'])->assertSessionHasNoErrors();
        $this->como($this->supervisor)->post(route('mantenimientos.tareas.store', $this->planes['dias']), ['descripcion' => 'Análisis de laboratorio',
            'ejecutor' => 'contratista', 'contratista_id' => $this->norte->id, 'costo_contratacion' => '420', 'fecha_prevista' => '2026-12-15'])->assertSessionHasNoErrors();
        $this->assertSame(0, TareaTrabajo::query()->whereIn('mantenimiento_id', collect($this->planes)->pluck('id'))
            ->where('ejecutor', 'propio')->whereNull('responsable_id')->count(), 'Toda tarea interna tiene operador.');

        // 4. Ejecución (lunes 14/12): operadores con horas, empresas con su monto; un gasto adicional en el plan mensual.
        $this->travelTo(CarbonImmutable::create(2026, 12, 14, 9, 0, 0, Zona::ZONA));
        $this->como($this->supervisor)->post(route('mantenimientos.movimientos.store', $this->planes['mensual']), ['tipo' => 'gasto',
            'descripcion' => 'Repuestos comprados en ferretería', 'fecha' => '2026-12-14', 'monto' => '1250.40'])->assertSessionHasNoErrors();
        $this->esperado['mensual']['otros'] += 125040;
        $siguientes = [];
        foreach ($this->planes as $clave => $plan) {
            foreach ($plan->tareas()->orderBy('id')->get() as $t) {
                $this->completar($clave, $t);
            }
            $this->assertSame('en_ejecucion', $plan->fresh()->estado->value, 'El primer avance lo pone en ejecución.');
            $siguientes[$clave] = $this->cerrar($plan);
        }

        // 5. Costos por plan: exactamente lo registrado.
        $costos = app(CostosOperacion::class);
        foreach ($this->planes as $clave => $plan) {
            $lineas = $costos->lineas($this->admin, new FiltrosCosto(mantenimientoId: $plan->id));
            foreach (['mano_obra', 'contratacion', 'otros'] as $concepto) {
                $this->assertSame($this->esperado[$clave][$concepto], (int) $lineas->where('concepto', $concepto)->sum('centavos'), "{$clave} · {$concepto}");
            }
        }
        $total = fn (string $c) => array_sum(array_column($this->esperado, $c));
        $operativo = $total('mano_obra') + $total('contratacion') + $total('otros');
        $this->assertGreaterThan(0, $total('mano_obra'));
        $this->assertGreaterThan(0, $total('contratacion'));

        // 6. Reporte de gastos: totales, filtros por ejecución, persona, empresa, infraestructura y activo; XLSX y PDF iguales.
        $g = $this->totales('gastos');
        $this->assertSame([self::q($total('mano_obra')), self::q($total('contratacion')), self::q($total('otros')), self::q($operativo)],
            [$g['Mano de obra interna'], $g['Contratación externa'], $g['Otros costos'], $g['Costo de operación']]);
        $this->assertSame(self::q($total('mano_obra')), $this->totales('gastos', ['ejecucion' => 'interna'])['Costo de operación']);
        $this->assertSame(self::q($total('contratacion')), $this->totales('gastos', ['ejecucion' => 'externa'])['Costo de operación']);
        $porEmpresa = fn (Proveedor $e) => (int) TareaTrabajo::query()->whereIn('mantenimiento_id', collect($this->planes)->pluck('id'))
            ->where('contratista_id', $e->id)->get()->sum(fn ($t) => (int) round((float) $t->costo_contratacion * 100));
        $this->assertSame(self::q($porEmpresa($this->norte)), $this->totales('gastos', ['empresa' => $this->norte->id])['Costo de operación']);
        $this->assertSame(self::q($porEmpresa($this->sur)), $this->totales('gastos', ['empresa' => $this->sur->id])['Costo de operación']);
        $this->assertSame(self::q((int) round($this->horas['Ana Operadora'] * 5000)), $this->totales('gastos', ['persona' => $this->ana->id])['Costo de operación']);
        foreach ($this->planes as $clave => $plan) {
            $esperadoPlan = array_sum($this->esperado[$clave]);
            $this->assertSame(self::q($esperadoPlan), $this->totales('gastos', ['activo' => $plan->activo_id])['Costo de operación'], "activo {$clave}");
        }
        $infraMensual = $this->planes['mensual']->activo->infraestructura_id;
        $enInfra = collect($this->planes)->filter(fn ($p) => $p->activo->infraestructura_id === $infraMensual)->keys()
            ->sum(fn ($k) => array_sum($this->esperado[$k]));
        $this->assertSame(self::q($enInfra), $this->totales('gastos', ['infraestructura' => $infraMensual])['Costo de operación']);
        $consulta = ['reporte' => 'gastos', 'desde' => '2026-12-01', 'hasta' => '2026-12-31'];
        $pantalla = $this->como($this->admin)->get(route('reportes.index', $consulta))->viewData('paginas');
        $xlsx = $this->datosXlsx($this->leerXlsx($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'xlsx'] + $consulta))->assertOk()->getContent()));
        $this->assertCount($pantalla->total(), $xlsx);
        $columnaTotal = array_search('Total', $this->encabezadosXlsx($this->leerXlsx($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'xlsx'] + $consulta))->getContent())), true);
        $this->assertSame($operativo, (int) round(array_sum(array_map(fn ($f) => (float) $f[$columnaTotal], $xlsx)) * 100));
        $pdf = $this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'pdf'] + $consulta))->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);

        // 7. Sueldos y tiempo: solo personal interno, con las horas de cada uno.
        $horasTotales = array_sum($this->horas);
        $s = $this->totales('sueldos');
        $this->assertSame([number_format($horasTotales, 3, '.', ''), self::q($total('mano_obra')), 2], [$s['Horas'], $s['Gasto en sueldos'], $s['Personas']]);
        $this->assertSame(number_format($this->horas['Beto Operador'], 3, '.', ''), $this->totales('sueldos', ['persona' => $this->beto->id])['Horas']);
        $this->assertSame(number_format($horasTotales, 3, '.', ''), $this->totales('tiempo')['Horas-persona']);

        // 8. Reporte de mantenimiento: los cuatro cerrados y ninguno a medias; el filtro de ejecución externa encuentra filas.
        $m = $this->totales('mantenimiento');
        $this->assertSame(4, $m['Mantenimiento · Cerrado']);
        $this->assertSame(0, $m['Mantenimiento · En ejecución'] + $m['Mantenimiento · En revisión']);
        $filasExternas = $this->como($this->admin)->get(route('reportes.index', ['reporte' => 'mantenimiento', 'desde' => '2026-12-01', 'hasta' => '2026-12-31',
            'ejecucion' => 'externa']))->viewData('paginas')->items();
        $this->assertNotEmpty($filasExternas);

        // 9. Siguiente ocurrencia: conserva quién ejecuta cada tarea y la empresa, sin el monto de la anterior; el plan
        //    semanal sigue como mensual.
        foreach ($this->planes as $clave => $plan) {
            $antes = $plan->tareas()->orderBy('id')->get()->map(fn ($t) => [$t->descripcion, $t->ejecutor, $t->contratista_id ? (int) $t->contratista_id : null,
                $t->ejecutor === 'propio' ? (int) $t->responsable_id : null])->all();
            $despues = $siguientes[$clave]->tareas()->orderBy('id')->get();
            $this->assertSame($antes, $despues->map(fn ($t) => [$t->descripcion, $t->ejecutor, $t->contratista_id ? (int) $t->contratista_id : null,
                $t->ejecutor === 'propio' ? (int) $t->responsable_id : null])->all(), "siguiente de {$clave}");
            $this->assertSame([null], $despues->pluck('costo_contratacion')->unique()->values()->all());
            $this->assertSame(['aprobado', $plan->fresh()->periodicidad->value], [$siguientes[$clave]->estado->value, $siguientes[$clave]->periodicidad->value], "periodicidad de {$clave}");
        }
        $this->assertSame('Mensual', $siguientes['semanal']->periodoVisible());
        $this->assertSame('2027-01-09', $siguientes['semanal']->fecha_programada->toDateString());

        // 10. Matriz: periodos actuales, quién ejecuta (operador o «Externo: empresa»), marcas de lo hecho y costo por fila.
        $matriz = (string) $this->como($this->admin)->get(route('matriz-mantenimiento.index', ['anio' => 2026]))->assertOk()->getContent();
        $this->assertStringContainsString('Externo: Servicios Norte', $matriz);
        $this->assertStringContainsString('Externo: Técnica del Sur', $matriz);
        $this->assertStringContainsString('Ana Operadora', $matriz);
        $this->assertStringContainsString('Beto Operador', $matriz);
        $this->assertStringContainsString('✓', $matriz);
        $hoja = $this->leerXlsx($this->como($this->admin)->get(route('matriz-mantenimiento.descargar', ['anio' => 2026]))->assertOk()->getContent());
        $filas = collect(reset($hoja)['filas']);
        $planta = $filas->filter(fn ($f) => ($f[1] ?? null) === $semanal->activo->nombre && ($f[2] ?? null) === $semanal->nombre);
        $this->assertSame('Mensual', $planta->first()[3]);
        $this->assertNull($filas->first(fn ($f) => ($f[1] ?? null) === $semanal->activo->nombre && ($f[3] ?? null) === 'Semanal' && ($f[2] ?? null) === $semanal->nombre));
        $this->assertStringStartsWith('%PDF', $this->como($this->admin)->get(route('matriz-mantenimiento.pdf', ['anio' => 2026]))->assertOk()->getContent());

        // 11. Contabilidad: el resumen de diciembre da el mismo costo de operación; el presupuesto refleja el gasto adicional.
        $resumen = $this->como($this->admin)->get(route('contabilidad.index', ['agrupacion' => 'mes', 'desde' => '2026-12-01', 'hasta' => '2026-12-31']))->assertOk();
        $this->assertStringContainsString(number_format($operativo / 100, 2), (string) $resumen->getContent());
        $cuenta = app(EstadoCuentaInfraestructura::class)->calcular($this->presupuesto->fresh(), $infraMensual);
        $this->assertSame(125040 + 150075, $cuenta['ejecutado'], 'El gasto adicional y la empresa externa de la tarea completada (Q 1,500.75).');
        // El Operador no ve importes en la ficha del mantenimiento ni accede al reporte de gastos.
        $this->como($this->ana)->get(route('mantenimientos.show', $this->planes['mensual']))->assertOk()->assertDontSee('1,250.40');
        $this->como($this->ana)->get(route('reportes.index', $consulta))->assertForbidden();
    }

    public function test_correcciones_no_conforme_cambio_a_externo_y_monto_corregido_en_reportes_por_dia_semana_y_mes(): void
    {
        $plan = $this->planes['mensual'];
        $this->como($this->supervisor)->patch(route('mantenimientos.responsable', $plan), ['responsable_id' => $this->supervisor->id])->assertSessionHasNoErrors();
        $this->como($this->supervisor)->patch(route('mantenimientos.estado', $plan), ['estado' => 'aprobado'])->assertSessionHasNoErrors();
        $t = $plan->tareas()->orderBy('id')->get()->values();
        $this->reasignarExterno($t[0], $this->norte);
        $this->reasignarInterno($t[1], $this->ana);
        foreach ($t->slice(2) as $x) {
            $this->reasignarInterno($x, $this->beto);
        }

        // Lunes 14/12: todo completado; la empresa cobra Q 300.
        $this->travelTo(CarbonImmutable::create(2026, 12, 14, 9, 0, 0, Zona::ZONA));
        $t[0]->forceFill(['costo_contratacion' => '300.00'])->save();
        foreach ($t as $x) {
            $this->completar('mensual', $x);
        }
        $this->como($this->supervisor)->patch(route('mantenimientos.estado', $plan), ['estado' => 'en_revision'])->assertSessionHasNoErrors();

        // Revisión no conforme: se reabre la tarea de Ana y vuelve a ejecución; no se envía a revisión con ella pendiente.
        $this->como($this->supervisor)->post(route('mantenimientos.revision', $plan), ['resultado' => 'no_conforme', 'observaciones' => 'Falta ajustar el equipo',
            'reabrir' => [$t[1]->id]])->assertSessionHasNoErrors();
        $this->assertSame(['en_ejecucion', 'reabierta'], [$plan->fresh()->estado->value, $t[1]->fresh()->estado->value]);
        $this->como($this->supervisor)->patch(route('mantenimientos.estado', $plan), ['estado' => 'en_revision'])->assertSessionHasErrors('estado');

        // La tarea reabierta pasa a una empresa externa (Q 700) y se completa el miércoles 16/12; las horas de Ana se conservan.
        $this->reasignarExterno($t[1], $this->sur, '700');
        $this->travelTo(CarbonImmutable::create(2026, 12, 16, 9, 0, 0, Zona::ZONA));
        $this->completar('mensual', $t[1]);
        // El monto de la primera empresa se corrige al recibir la factura: Q 300 -> Q 350 (la tarea sigue completada).
        $this->como($this->supervisor)->patch(route('tareas-trabajo.avance', $t[0]), ['estado' => 'completada', 'costo_contratacion' => '350'])->assertSessionHasNoErrors();
        $this->esperado['mensual']['contratacion'] += 5000;
        $this->assertSame(['completada', '350.00'], [$t[0]->fresh()->estado->value, $t[0]->fresh()->costo_contratacion]);
        $this->cerrar($plan);

        $e = $this->esperado['mensual'];
        $this->assertSame(35000 + 70000, $e['contratacion']);
        $lineas = app(CostosOperacion::class)->lineas($this->admin, new FiltrosCosto(mantenimientoId: $plan->id));
        $this->assertSame([$e['mano_obra'], $e['contratacion']], [(int) $lineas->where('concepto', 'mano_obra')->sum('centavos'), (int) $lineas->where('concepto', 'contratacion')->sum('centavos')]);
        $operativo = $e['mano_obra'] + $e['contratacion'];

        // Mes, semana y día dan el mismo total; un día concreto solo lo de ese día; noviembre nada.
        foreach (['mes', 'semana', 'dia'] as $agrupacion) {
            $this->assertSame(self::q($operativo), $this->totales('gastos', ['agrupacion' => $agrupacion])['Costo de operación'], $agrupacion);
        }
        $dia16 = $this->totales('gastos', ['desde' => '2026-12-16', 'hasta' => '2026-12-16']);
        $this->assertSame(['0.00', self::q(70000)], [$dia16['Mano de obra interna'], $dia16['Contratación externa']]);
        $dia14 = $this->totales('gastos', ['desde' => '2026-12-14', 'hasta' => '2026-12-14']);
        $this->assertSame([self::q($e['mano_obra']), self::q(35000)], [$dia14['Mano de obra interna'], $dia14['Contratación externa']]);
        $this->assertSame('0.00', $this->totales('gastos', ['desde' => '2026-11-01', 'hasta' => '2026-11-30'])['Costo de operación']);
        $this->assertSame(self::q(70000), $this->totales('gastos', ['empresa' => $this->sur->id])['Costo de operación']);
        $this->assertSame(self::q((int) round($this->horas['Ana Operadora'] * 5000)), $this->totales('sueldos', ['persona' => $this->ana->id])['Gasto en sueldos']);
        $filas = $this->como($this->admin)->get(route('reportes.index', ['reporte' => 'gastos', 'desde' => '2026-12-01', 'hasta' => '2026-12-31', 'agrupacion' => 'dia']))
            ->viewData('paginas')->items();
        $this->assertEqualsCanonicalizing(['14/12/2026', '16/12/2026'], array_values(array_unique(array_column($filas, 'periodo'))));
    }
}
